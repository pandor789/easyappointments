<?php defined('BASEPATH') or exit('No direct script access allowed');

require_once APPPATH . 'libraries/Mirotalk_booking.php';

/** Recovery data only for locally owned bookings cancelled from the connected CalDAV source. */
final class Cancellation_history
{
    /** Called under the shared lock, in the same transaction as the journal and local deletion. */
    public static function record(array $provider, array $local, string $origin): void
    {
        $app = get_instance();
        $db = $app->db;
        $id = (int)$local['id'];
        $customer = $app->customers_model->find((int)$local['id_users_customer']);
        $future = $local['start_datetime'] > (new DateTimeImmutable('now',new DateTimeZone($provider['timezone'])))->format('Y-m-d H:i:s');
        $mail = match (true) {
            !$future => 'past',
            !filter_var($customer['email'] ?? '', FILTER_VALIDATE_EMAIL) => 'no_address',
            !filter_var(setting('customer_notifications'), FILTER_VALIDATE_BOOLEAN) => 'disabled',
            default => 'waiting',
        };
        $snapshot = array_intersect_key($local,array_flip(['start_datetime','end_datetime','id_services',
            'notes','location','color','status','owavi_organisation']));
        $snapshot['timezone'] = $provider['timezone'];
        $snapshot['video'] = !empty($local['meeting_link']);
        if (!$db->insert('cancellation_history', [
            'appointment_id'=>$id,'provider_id'=>$provider['id'],'customer_id'=>$customer['id'],
            'source_key'=>Caldav_journal::source($provider['settings']),'origin'=>$origin,
            'snapshot'=>json_encode($snapshot,JSON_THROW_ON_ERROR),'mail'=>$mail,'cancelled_at'=>gmdate('Y-m-d H:i:s'),
        ])) throw new RuntimeException('Cannot save cancellation history.');
        if ($mail === 'waiting') {
            // Pin the original recipient. A later address edit must never redirect an old cancellation.
            Appointment_notification_outbox::withIntent('delete',true,'',fn()=>
                Appointment_notification_outbox::enqueue($local,'delete',true,'Annulation depuis le calendrier synchronisé.'),
                hash('sha256',$customer['email']));
        } else {
            // An unprocessed confirmation must never be delivered after a silent cancellation.
            $db->where('appointment_id',$id)->where('kind','save')->update('appointment_notification_outbox',
                ['snapshot'=>null,'reason'=>null,'state'=>'superseded','verified_at'=>null,'updated_at'=>gmdate('Y-m-d H:i:s')]);
        }
    }

    /** Erase the local recovery copy, its delivery queue and evidence. Never contact an external service. */
    public static function purge(array $row): void
    {
        $db = get_instance()->db;
        $id = (int)$row['appointment_id'];
        if ($db->where('id',$id)->count_all_results('appointments')) throw new RuntimeException('ID still active.');
        $key = ['appointment_id'=>$id,'provider_id'=>$row['provider_id'],'source_key'=>$row['source_key']];
        $db->delete('move_history',['appointment_id'=>$id]);
        $db->delete('mail_attempts',['appointment_id'=>$id]);
        $db->delete('appointment_notification_outbox',['appointment_id'=>$id]);
        $db->where_in('reason',['remote_cancel_confirmed','deleted_resource_reappeared'])->delete('caldav_journal',$key);
        if (!$db->delete('cancellation_history',$key) || $db->affected_rows()!==1) throw new RuntimeException('History changed.');
    }

    /** Bind a restore to the exact archived row and its current customer, never an id from an editable form. */
    public static function revision(array $row): string
    {
        $db = get_instance()->db;
        $customer = $db->select('id,id_roles,email,first_name,last_name')->get_where('users',['id'=>$row['customer_id']])->row_array();
        return hash('sha256',json_encode([$row,$customer],JSON_THROW_ON_ERROR));
    }

    /** Called by an authorized admin inside an ordinary write transaction, not atomicRemote(). */
    public static function restore(array $row, string $when, string $notes): int
    {
        $app = get_instance();
        $db = $app->db;
        if (!$row['snapshot'] || $row['restored_id'] || !$row['customer_id']) throw new RuntimeException('No recovery copy.');
        $data = json_decode($row['snapshot'],true,16,JSON_THROW_ON_ERROR);
        $provider = $app->providers_model->find((int)$row['provider_id']);
        $service = $app->services_model->find((int)$data['id_services']);
        $customer = $app->customers_model->find((int)$row['customer_id']);
        if (empty($provider['settings']['caldav_sync']) || !empty($provider['settings']['google_sync']) ||
            Caldav_journal::source($provider['settings']) !== $row['source_key'] ||
            $provider['timezone'] !== $data['timezone'] || !in_array((int)$service['id'],$provider['services'],true)) {
            throw new DomainException('source');
        }
        $old = Caldav_journal::row($provider,(int)$row['appointment_id']);
        if (!$old || $old['state']!=='deleted' || $old['reason']!=='remote_cancel_confirmed') throw new DomainException('source');
        $app->load->library('caldav_sync');
        $remote = $app->caldav_sync->get_event_revision($provider,$old['uid']);
        if ($remote && ($remote['event']['status']!=='CANCELLED' || $remote['recurring'])) throw new DomainException('source');
        $zone = new DateTimeZone($provider['timezone']);
        $start = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',$when,$zone);
        if (!$start || $start->format('Y-m-d\TH:i') !== $when || $start <= new DateTimeImmutable('now',$zone) ||
            strlen($notes)>65535 || (int)$service['duration']<1) throw new DomainException('slot');
        $end = $start->add(new DateInterval('PT'.(int)$service['duration'].'M'));
        $booking = array_intersect_key($data,array_flip(['id_services','color','location','owavi_organisation']));
        $booking += ['id_users_provider'=>$provider['id'],'id_users_customer'=>$customer['id'],'is_unavailability'=>0,
            'start_datetime'=>$start->format('Y-m-d H:i:s'),'end_datetime'=>$end->format('Y-m-d H:i:s'),'notes'=>$notes];
        $booking['status'] = json_decode((string)setting('appointment_status_options','[]'),true)[0] ?? $data['status'] ?? '';
        if ($data['video']) {
            if (Mirotalk_booking::mode((int)$service['id'])==='onsite') throw new DomainException('source');
            $booking['meeting_link'] = Mirotalk_booking::room(setting('owavi_mirotalk_base',Mirotalk_booking::DEFAULT_URL));
        }
        $app->load->library('availability');
        $hours = $app->availability->get_available_hours($start->format('Y-m-d'),$service,$provider);
        if (!in_array($start->format('H:i'),$hours,true) || Caldav_journal::blocksBooking($provider,$booking)) {
            throw new DomainException('slot');
        }
        // Consume once. A queued cancellation must not arrive after a new confirmation.
        $db->where('appointment_id',$row['appointment_id'])->where('kind','delete')->where_in('state',['waiting','verified'])
            ->update('appointment_notification_outbox',['state'=>'superseded','reason'=>null,'snapshot'=>null,'verified_at'=>null]);
        $id = Appointment_notification_outbox::withIntent('save',false,'',fn()=>$app->appointments_model->save($booking));
        if (!$db->where('appointment_id',$row['appointment_id'])->where('restored_id IS NULL',null,false)
            ->update('cancellation_history',['restored_id'=>$id,'snapshot'=>null]) || $db->affected_rows()!==1) {
            throw new RuntimeException('Already restored.');
        }
        return $id;
    }
}
