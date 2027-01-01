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
    public static function plan(array $provider, bool $includeMissing = false, string $mode = 'standard'): array
    {
        if (!in_array($mode, ['standard', 'protected', 'all'], true)) {
            throw new InvalidArgumentException('Choose a valid calendar scope.');
        }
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
        $rows = $db->select('a.*, c.email AS recipient, c.id_roles AS customer_role, c.first_name AS client_first, c.last_name AS client_last')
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
        // Also detect a second local appointment or a detached journal entry pointing at this copy.
        $claims = [];
        foreach ($db->select('id,id_caldav_calendar')->where('id_users_provider',$id)
            ->where('id_caldav_calendar IS NOT NULL',null,false)->get('appointments')->result_array() as $claim) {
            $claims[$claim['id_caldav_calendar']][$claim['id']] = true;
        }
        if ($source) {
            foreach ($db->select('uid,appointment_id')->where('source_key',$source)
                ->where('uid IS NOT NULL',null,false)->get('caldav_journal')->result_array() as $claim) {
                $claims[$claim['uid']][$claim['appointment_id']] = true;
            }
        }
        $items = $all = $remaining = $details = [];
        $prior = $future = $blocked = $missing = $mirrors = $protected = $chosenProtected = 0;
        $name = trim($provider['first_name'].' '.$provider['last_name']);
        $zoneName = $provider['timezone'];
        $context = [session('user_id'),$id,$name,$zoneName,$source,$google,$emailOn,$includeMissing,$mode];
        foreach ($rows as $a) {
            $aid = (int) $a['id'];
            $journal = $history[$aid] ?? [];
            $problem = self::protection($a,$journal,$google,$source,(int)$role);
            if ($problem === null || $problem === 'relink') {
                $uid = $a['id_caldav_calendar'] ?: ($journal[0]['uid'] ?? null);
                if ($uid && count($claims[$uid] ?? []) > 1) $problem = 'duplicate';
            }
            $later = new DateTimeImmutable($a['start_datetime'],$zone) > $now;
            $eligible = match ($mode) {
                'all' => true,
                'protected' => $problem !== null,
                default => $problem === null,
            };
            $customerOK = (int)$a['customer_role']===(int)$role;
            $invalid = $later && (!$customerOK || !filter_var($a['recipient'],FILTER_VALIDATE_EMAIL));
            $selected = $eligible && (!$invalid || $includeMissing);
            if ($problem) {
                ++$protected;
                if ($selected) ++$chosenProtected;
                else ++$blocked;
            }
            $all[$aid] = self::digest([$a,$journal,$problem,$later,$selected]);
            $mail = 'past';
            if (!$eligible) {
                $mail = $problem ? 'protected' : 'excluded';
            } elseif ($later) {
                ++$future;
                $mail = $emailOn ? 'notify' : 'disabled';
                if ($invalid) {
                    ++$missing;
                    $mail = (!$customerOK || trim((string)$a['recipient']) === '') ? 'absent' : 'invalid';
                }
            } else {
                ++$prior;
            }
            $mirror = !$problem && $selected && !empty($a['id_caldav_calendar']);
            if ($mirror) ++$mirrors;
            $details[] = ['id'=>$aid,'start'=>$a['start_datetime'],'end'=>$a['end_datetime'],
                'client'=>(int)$a['customer_role']===(int)$role ? trim($a['client_first'].' '.$a['client_last']) : '',
                'mail'=>$mail,'problem'=>$problem,'selected'=>$selected,'mirror'=>$mirror];
            if (!$selected || count($items) >= self::LIMIT) {
                $remaining[$aid] = $all[$aid];
                continue;
            }
            $items[] = ['id'=>$aid,'localOnly'=>$mode!=='standard' && !$mirror,'future'=>$later,'silent'=>$invalid,'recipient'=>hash('sha256',(string)$a['recipient'])];
        }
        $notify = $future - $missing;
        $selectedCount = $prior + $notify + ($includeMissing ? $missing : 0);
        $reason = $mode==='standard' && $google ? 'google_legacy' : ($notify && !$emailOn ? 'mail_disabled' :
            (!$selectedCount && $missing ? 'missing_email' : null));
        $phrase = match ($mode) {
            'all' => 'VIDER TOUT ',
            'protected' => 'SUPPRIMER PROTEGES ',
            default => 'VIDER ',
        } . $id . ($includeMissing ? ' SANS EMAIL' : '');
        $fingerprint = self::digest([$context,$all]);
        $next = self::digest([$context,$remaining]);
        return compact('mode','protected','chosenProtected','items','fingerprint','next','name','blocked','future','prior','missing','reason','phrase','dav',
            'includeMissing','selectedCount','notify','details','mirrors','zoneName');
    }

    /** Only a current, independently owned and acknowledged calendar copy may be removed. */
    private static function protection(array $a, array $journal, bool $google, ?string $source, int $role): ?string
    {
        if ($google || !empty($a['id_google_calendar'])) return 'google';
        if ((int)$a['customer_role'] !== $role) return 'customer';
        $uid = $a['id_caldav_calendar'];
        if (!$journal) return empty($uid) ? null : 'unknown';
        if (!$source) return 'offline';
        if (!empty($a['owavi_local_restore'])) return 'archive';
        $match = null;
        foreach ($journal as $entry) {
            if ($entry['ownership'] !== 'owned' || $entry['record_kind'] !== 'appointment') return 'unverified';
            if ((int)$entry['provider_id'] !== (int)$a['id_users_provider'] || $entry['source_key'] !== $source) {
                if ($entry['state'] !== 'deleted') return 'other_source';
                continue;
            }
            $match = $entry;
        }
        if (!$match) return 'other_source';
        if ($match['state'] === 'pending') return 'pending';
        if ($match['state'] === 'conflict') return 'conflict';
        if (!in_array($match['state'],['clean','held'],true) || !empty($match['action']) ||
            !$match['remote_etag'] || !$match['uid'] || str_contains($match['uid'],'-RECURRENCE-') ||
            in_array($match['reason'],['calendar_source_changed','detached_mapping_unverified'],true)) return 'unverified';
        if ($uid && $uid !== $match['uid']) return 'mismatch';
        if (!$match['local_hash'] || !hash_equals($match['local_hash'],Caldav_journal::localHash($a))) return 'modified';
        if (!$uid || $match['state']==='held') return count($journal) === 1 ? 'relink' : 'unverified';
        return null;
    }

    /** Recheck a single previously owned mapping. Read from DAV, change only its local linkage. */
    public static function relink(array $provider, array $plan, int $aid, string $confirmation): void
    {
        self::validateTicket($plan);
        $row = array_column($plan['details'],null,'id')[$aid] ?? [];
        if (($row['problem']??null) !== 'relink' || $confirmation !== 'RELIER '.$aid) {
            throw new RuntimeException('Invalid repair request.');
        }
        $app = get_instance();
        $db = $app->db;
        $state = Caldav_journal::row($provider,$aid);
        $app->load->library('caldav_sync');
        $remote = $app->caldav_sync->get_event_revision($provider,$state['uid']);
        if (!$remote || $remote['recurring'] || $remote['etag'] !== $state['remote_etag'] ||
            $remote['event']['id'] !== $state['uid'] || $remote['event']['status'] === 'CANCELLED' ||
            $remote['event']['start_datetime'] !== $row['start'] || $remote['event']['end_datetime'] !== $row['end']) {
            throw new RuntimeException('Remote revision cannot be verified.');
        }
        if (!$db->trans_begin()) throw new RuntimeException('Repair unavailable.');
        try {
            $local = $db->get_where('appointments',['id'=>$aid,'id_users_provider'=>$provider['id'],'is_unavailability'=>0])->row_array();
            if (!$local || self::plan($provider,$plan['includeMissing'])['fingerprint'] !== $plan['fingerprint'] ||
                $db->where('id !=',$aid)->where('id_caldav_calendar',$state['uid'])->count_all_results('appointments') ||
                $db->where('appointment_id !=',$aid)->where('source_key',$state['source_key'])->where('uid',$state['uid'])
                    ->count_all_results('caldav_journal')) throw new RuntimeException('Repair would be ambiguous.');
            if (!$local['id_caldav_calendar']) {
                $local = Caldav_journal::restoreDetachedMapping($provider,$local,$state);
                if (!$local) throw new RuntimeException('Cannot relink.');
            }
            Caldav_journal::ack($provider,$local,$remote['etag'],'owned');
            if (!$db->trans_status() || !$db->trans_commit()) throw new RuntimeException('Cannot confirm repair.');
            session([self::TICKET=>null]);
        } catch (Throwable $e) {
            $db->trans_rollback();
            throw $e;
        }
    }

    public static function issue(array $plan): void
    {
        session([self::TICKET=>['fingerprint'=>$plan['fingerprint'], 'expires'=>time()+600]]);
    }

    private static function validateTicket(array $plan): void
    {
        $ticket = session(self::TICKET);
        if (!is_array($ticket) || $ticket['expires'] < time() || !hash_equals($ticket['fingerprint'],$plan['fingerprint'])) {
            throw new RuntimeException('Request a new preview before clearing appointments.');
        }
    }

    /** Already under the agenda lock and in the current batch transaction. No calendar transport. */
    private static function removeLocal(array $provider, array $item): void
    {
        $app = get_instance();
        $db = $app->db;
        $id = $item['id'];
        $key = ['id'=>$id, 'id_users_provider'=>(int)$provider['id'], 'is_unavailability'=>0];
        $booking = $db->get_where('appointments',$key)->row_array();
        if (!$booking) throw new RuntimeException('Local appointment no longer available.');
        // Stop queued writes on every historical source for this exact appointment, including old transfers.
        if (!$db->where('appointment_id',$id)->update('caldav_journal',[
            'state'=>'held','action'=>null,'retry_at'=>null,'reason'=>'local_only_cancelled',
            'updated_at'=>gmdate('Y-m-d H:i:s')])) {
            throw new RuntimeException('Cannot retire calendar operations.');
        }
        if ($item['future'] && !$item['silent']) {
            Appointment_notification_outbox::localCancellation($booking,$item['recipient']);
        } else {
            if (!$db->where('appointment_id',$id)->where('kind','save')->where_in('state',['waiting','verified'])
                ->update('appointment_notification_outbox',['state'=>'superseded','verified_at'=>null,
                    'snapshot'=>null,'updated_at'=>gmdate('Y-m-d H:i:s')])) {
                throw new RuntimeException('Cannot retire obsolete confirmation.');
            }
        }
        if (!$db->delete('appointments',$key) || $db->affected_rows()!==1) {
            throw new RuntimeException('Local cancellation failed.');
        }
        if (!$db->insert('mail_attempts',['appointment_id'=>$id,'kind'=>'local_delete','audience'=>'admin',
                'staff_id'=>(int)session('user_id'),'state'=>'local_only','created_at'=>gmdate('Y-m-d H:i:s')])) {
            throw new RuntimeException('Cannot record local cancellation.');
        }
    }

    public static function apply(array $provider, array $plan): array
    {
        self::validateTicket($plan);
        $app = get_instance();
        $db = $app->db;
        if (!$db->trans_begin()) throw new RuntimeException('Cannot start calendar transaction.');
        try {
            $queued = $silent = 0;
            foreach ($plan['items'] as $item) {
                $appointmentId = $item['id'];
                $localOnly = $item['localOnly'];
                if ($localOnly) self::removeLocal($provider,$item);
                if ($item['future'] && !$item['silent']) {
                    if (!$localOnly) Appointment_notification_outbox::withIntent('delete', true, '',
                        fn() => $app->appointments_model->delete($appointmentId), $item['recipient']);
                    $job = $db->get_where('appointment_notification_outbox',
                        ['appointment_id'=>$appointmentId,'kind'=>'delete','state'=>'waiting'])->row_array();
                    if (!$job) throw new RuntimeException('Missing cancellation notification.');
                    ++$queued;
                } else {
                    if (!$localOnly) $app->appointments_model->delete($appointmentId);
                    if ($item['silent']) {
                        // Only the specifically confirmed missing/invalid recipients. No staff mail either.
                        if (!$plan['includeMissing'] || !$db->insert('mail_attempts', [
                            'appointment_id'=>$appointmentId,'kind'=>'delete','audience'=>'customer',
                            'staff_id'=>null,'state'=>'waived','created_at'=>gmdate('Y-m-d H:i:s')])) {
                            throw new RuntimeException('Cannot record notification exception.');
                        }
                        ++$silent;
                    }
                }
                if (!$localOnly && $plan['dav'] && !$db->where('appointment_id',$appointmentId)
                    ->where('provider_id',(int)$provider['id'])->where('source_key',Caldav_journal::source($provider['settings']))
                    ->where('action','delete')->where('state','pending')->where('ownership','owned')
                    ->update('caldav_journal',['action'=>'bulk_delete'])) {
                    throw new RuntimeException('Calendar intent could not be scoped.');
                }
            }
            $next = self::plan($provider,$plan['includeMissing'],$plan['mode']);
            if (!hash_equals($plan['next'],$next['fingerprint']) || !$db->trans_status() || !$db->trans_commit()) {
                throw new RuntimeException('Agenda changed during processing.');
            }
        } catch (Throwable $e) {
            $db->trans_rollback();
            throw $e;
        }
        self::issue($next);
        return [$next,$queued,$silent];
    }
}
