<?php defined('BASEPATH') or exit('No direct script access allowed');

/** Bind one admin confirmation to ALL rows of one provider, including rows after the first page. */
final class Agenda_cleanup
{
    private const LIMIT = 100;
    private const TICKET = 'rdv_calendar_clear_preview';

    private static function digest(array $data): string
    {
        return hash('sha256',json_encode($data,JSON_THROW_ON_ERROR));
    }

    /** Caller holds the calendar advisory lock for writes. Only eligible IDs enter the batch. */
    public static function plan(array $provider): array
    {
        $app = get_instance();
        $db = $app->db;
        $id = (int) $provider['id'];
        $zone = new DateTimeZone($provider['timezone']);
        $now = new DateTimeImmutable('now',$zone);
        $settings = $provider['settings'];
        $dav = filter_var($settings['caldav_sync'] ?? false,FILTER_VALIDATE_BOOLEAN);
        $source = $dav ? Caldav_journal::source($settings) : null;
        $google = filter_var($settings['google_sync'] ?? false,FILTER_VALIDATE_BOOLEAN);
        $emailOn = filter_var(setting('customer_notifications'),FILTER_VALIDATE_BOOLEAN);
        $role = $app->customers_model->get_customer_role_id();
        $rows = $db->select('a.*, c.email AS recipient, c.id_roles AS customer_role')
            ->from('appointments a')->join('users c','c.id = a.id_users_customer','left')
            ->where('a.is_unavailability',0)->where('a.id_users_provider',$id)
            ->order_by('a.id','ASC')->get()->result_array();
        $history = [];
        foreach ($db->select('j.*')->from('caldav_journal j')
            ->join('appointments a','a.id = j.appointment_id')
            ->where('a.is_unavailability',0)->where('a.id_users_provider',$id)
            ->order_by('j.id','ASC')->get()->result_array() as $j) {
            $history[$j['appointment_id']][] = $j;
        }
        $items = $all = $remaining = [];
        $prior = $future = $blocked = $missing = 0;
        $name = trim($provider['first_name'].' '.$provider['last_name']);
        $context = [session('user_id'),$id,$name,$provider['timezone'],$source,$google,$emailOn];
        foreach ($rows as $a) {
            $aid = (int) $a['id'];
            $journal = $history[$aid] ?? [];
            $safe = !$google && empty($a['id_google_calendar']) && (int) $a['customer_role'] === $role;
            $owned = false;
            foreach ($journal as $entry) {
                if ($entry['ownership'] !== 'owned' || $entry['state'] === 'held') $safe = false;
                if ($source && (int) $entry['provider_id'] === $id && $entry['source_key'] === $source) {
                    $owned = $entry['record_kind'] === 'appointment' &&
                        in_array($entry['state'],['clean','conflict'],true) &&
                        $entry['uid'] === $a['id_caldav_calendar'];
                } elseif ($entry['state'] !== 'deleted') {
                    $safe = false;
                }
            }
            if ((!empty($a['id_caldav_calendar']) || $journal) && !$owned) $safe = false;
            $later = new DateTimeImmutable($a['start_datetime'],$zone) > $now;
            $all[$aid] = self::digest([$a,$journal,$safe,$later]);
            if (!$safe) {
                ++$blocked;
            } elseif ($later) {
                ++$future;
                if (!filter_var($a['recipient'],FILTER_VALIDATE_EMAIL)) ++$missing;
            } else {
                ++$prior;
            }
            if (!$safe || count($items) >= self::LIMIT) {
                $remaining[$aid] = $all[$aid];
                continue;
            }
            $items[] = ['id'=>$aid,'future'=>$later,'recipient'=>hash('sha256',(string) $a['recipient'])];
        }
        $reason = $google ? 'google_legacy' : ($future && !$emailOn ? 'mail_disabled' : ($missing ? 'missing_email' : null));
        $phrase = 'VIDER ' . $id;
        $fingerprint = self::digest([$context,$all]);
        $next = self::digest([$context,$remaining]);
        return compact('items','fingerprint','next','name','blocked','future','prior','missing','reason','phrase','dav');
    }

    public static function issue(array $plan): void
    {
        session([self::TICKET=>['fingerprint'=>$plan['fingerprint'], 'expires'=>time()+600]]);
    }

    /** A transaction per batch includes local deletes, DAV tombstones and future notification intents. */
    public static function apply(array $provider, array $plan): array
    {
        $ticket = session(self::TICKET);
        if (!is_array($ticket) || $ticket['expires'] < time() || !hash_equals($ticket['fingerprint'],$plan['fingerprint'])) {
            throw new RuntimeException('Request a new preview before clearing appointments.');
        }
        $app = get_instance();
        $db = $app->db;
        if (!$db->trans_begin()) throw new RuntimeException('Cannot start calendar transaction.');
        try {
            $queued = 0;
            foreach ($plan['items'] as $item) {
                $appointmentId = $item['id'];
                if ($item['future']) {
                    Appointment_notification_outbox::withIntent('delete', true, '',
                        fn() => $app->appointments_model->delete($appointmentId), $item['recipient']);
                    $job = $db->get_where('appointment_notification_outbox',
                        ['appointment_id'=>$appointmentId,'kind'=>'delete','state'=>'waiting'])->row_array();
                    if (!$job) throw new RuntimeException('Missing cancellation notification.');
                    ++$queued;
                } else {
                    $app->appointments_model->delete($appointmentId);
                }
            }
            $next = self::plan($provider);
            if (!hash_equals($plan['next'],$next['fingerprint']) || !$db->trans_status() || !$db->trans_commit()) {
                throw new RuntimeException('Agenda changed during processing.');
            }
        } catch (Throwable $e) {
            $db->trans_rollback();
            throw $e;
        }
        self::issue($next);
        return [$next,$queued];
    }
}
