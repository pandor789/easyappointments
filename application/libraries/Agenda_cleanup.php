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
    public static function plan(array $provider, bool $includeMissing = false, string $mode = 'standard', int $customerId = 0): array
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
        if ($customerId) $db->where('a.id_users_customer',$customerId);
        $rows = $db->select('a.*, c.email AS recipient, c.id_roles AS customer_role, c.first_name AS client_first, c.last_name AS client_last')
            ->from('appointments a')->join('users c','c.id = a.id_users_customer','left')
            ->where('a.is_unavailability',0)->where('a.id_users_provider',$id)
            ->order_by('a.id','ASC')->get()->result_array();
        $namespace = Caldav_journal::instanceId();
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
        $context = [session('user_id'),$id,$name,$zoneName,$source,$google,$emailOn,$includeMissing,$mode,$namespace,$customerId];
        foreach ($rows as $a) {
            $aid = (int) $a['id'];
            $journal = $history[$aid] ?? [];
            $identity = null;
            $problem = self::protection($a,$journal,$google,$source,(int)$role);
            if ($problem === null || $problem === 'relink') {
                $uid = $a['id_caldav_calendar'] ?: ($journal[0]['uid'] ?? null);
                if ($uid) {
                    $identity = Caldav_journal::identityKind($uid,$aid,$namespace);
                    if (!$identity || ($identity==='instance' &&
                        $uid !== Caldav_journal::composeUid($namespace,$aid,$a['create_datetime']??''))) {
                        $problem = 'unverified';
                    }
                    if (count($claims[$uid] ?? []) > 1) $problem = 'duplicate';
                }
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
                'mail'=>$mail,'problem'=>$problem,'selected'=>$selected,'mirror'=>$mirror,'identity'=>$mirror?$identity:null];
            if (!$selected || count($items) >= self::LIMIT) {
                $remaining[$aid] = $all[$aid];
                continue;
            }
            $items[] = ['id'=>$aid,'localOnly'=>!$mirror,'future'=>$later,'silent'=>$invalid,'recipient'=>hash('sha256',(string)$a['recipient'])];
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
        return compact('customerId','mode','protected','chosenProtected','items','fingerprint','next','name','blocked','future','prior','missing','reason','phrase','dav',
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
    private static function removeLocal(array $provider, array $item, bool $discardMail): void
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
        if (!$discardMail && $item['future'] && !$item['silent']) {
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
        $result = self::applyBatch($provider,$plan);
        self::issue($result[0]);
        return $result;
    }

    private static function applyBatch(array $provider, array $plan, bool $discardMail = false): array
    {
        $app = get_instance();
        $db = $app->db;
        if (!$db->trans_begin()) throw new RuntimeException('Cannot start calendar transaction.');
        try {
            $queued = $silent = 0;
            foreach ($plan['items'] as $item) {
                $appointmentId = $item['id'];
                $localOnly = $item['localOnly'];
                if ($localOnly) self::removeLocal($provider,$item,$discardMail);
                if (!$discardMail && $item['future'] && !$item['silent']) {
                    if (!$localOnly) Appointment_notification_outbox::withIntent('delete', true, '',
                        fn() => $app->appointments_model->delete($appointmentId), $item['recipient']);
                    $job = $db->get_where('appointment_notification_outbox',
                        ['appointment_id'=>$appointmentId,'kind'=>'delete','state'=>'waiting'])->row_array();
                    if (!$job) throw new RuntimeException('Missing cancellation notification.');
                    ++$queued;
                } else {
                    if (!$localOnly) $app->appointments_model->delete($appointmentId);
                    if (!$discardMail && $item['silent']) {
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
            $next = self::plan($provider,$plan['includeMissing'],$plan['mode'],$plan['customerId']);
            if (!hash_equals($plan['next'],$next['fingerprint']) || !$db->trans_status() || !$db->trans_commit()) {
                throw new RuntimeException('Agenda changed during processing.');
            }
        } catch (Throwable $e) {
            $db->trans_rollback();
            throw $e;
        }
        return [$next,$queued,$silent];
    }

    private const ALL_TICKET = 'rdv_every_provider_preview';

    /** Called under the same advisory lock as sync and the mail worker. No customer data leaves the server. */
    private static function allProviders(int $customerId = 0): array
    {
        $app = get_instance();
        $plans = $summary = $scopes = [];
        $count = $prior = $missing = $notify = $mirrors = $legacy = $preserved = 0;
        $mailOff = false;
        if ($customerId) $app->db->where('id_users_customer',$customerId);
        $ids = $app->db->distinct()->select('id_users_provider')->where('is_unavailability',0)
            ->order_by('id_users_provider','ASC')->get('appointments')->result_array();
        foreach ($ids as $owner) {
            $id = (int)$owner['id_users_provider'];
            if (!$id || !can_manage_provider($id)) throw new RuntimeException('Calendar outside administrator scope.');
            $provider = $app->providers_model->find($id);
            if ((int)$provider['id_roles'] !== (int)$app->providers_model->get_provider_role_id()) {
                throw new RuntimeException('Invalid provider.');
            }
            $plan = self::plan($provider,true,'all',$customerId);
            $old = 0;
            $review = [];
            foreach ($plan['details'] as $detail) {
                if ($detail['identity']==='legacy') ++$old;
                $review[] = array_intersect_key($detail,array_flip(['id','start','mail','identity','problem']));
            }
            $count += $plan['selectedCount'];
            $prior += $plan['prior'];
            $notify += $plan['notify'];
            $missing += $plan['missing'];
            $mirrors += $plan['mirrors'];
            $legacy += $old;
            $preserved += $plan['chosenProtected'];
            if ($plan['reason']) $mailOff = true;
            $summary[] = ['id'=>$id,'name'=>$plan['name'],'zone'=>$plan['zoneName'],'count'=>$plan['selectedCount'],
                'mirrors'=>$plan['mirrors'],'notify'=>$plan['notify'],'missing'=>$plan['missing'],'rows'=>$review];
            $scopes[$id] = $plan['fingerprint'];
            unset($plan['details']);
            $plans[] = [$provider,$plan];
        }
        $fingerprint=self::digest(['all-rdv-v1',session('user_id'),$scopes]);
        $phrase=$count && !$mailOff ? 'VIDER LES RDV' : null;
        $preview=compact('summary','count','prior','notify','missing','mirrors','legacy','preserved','mailOff','fingerprint','phrase');
        return [$preview,$plans];
    }

    /** Single user confirmation, one local transaction, no DAV/SMTP calls. Fail closed if any scope changed. */
    public static function clearAll(bool $execute, string $fingerprint, string $confirmation, bool $waive): array
    {
        Caldav_journal::lock();
        try {
            if (!$execute) {
                [$preview]=self::allProviders();
                session([self::ALL_TICKET=>['fingerprint'=>$preview['fingerprint'],'expires'=>time()+600]]);
                return $preview;
            }
            $ticket=session(self::ALL_TICKET);
            if (!is_array($ticket) || $ticket['expires']<time() || !hash_equals($ticket['fingerprint'],$fingerprint)) {
                throw new RuntimeException('Refresh preview.');
            }
            $db=get_instance()->db;
            if (!$db->trans_begin()) throw new RuntimeException('Transaction unavailable.');
            try {
                [$preview,$plans]=self::allProviders();
                if (!$preview['phrase'] || $confirmation!==$preview['phrase'] || !hash_equals($preview['fingerprint'],$fingerprint) ||
                    ($preview['missing'] && !$waive)) throw new RuntimeException('Confirmation required.');
                $processed=$queued=$silent=0;
                foreach ($plans as [$provider,$plan]) {
                    while ($plan['items']) {
                        $processed+=count($plan['items']);
                        [$plan,$messages,$exceptions]=self::applyBatch($provider,$plan);
                        $queued+=$messages;
                        $silent+=$exceptions;
                    }
                }
                if ($processed!==$preview['count'] || $queued!==$preview['notify'] || $silent!==$preview['missing'] ||
                    $db->where('is_unavailability',0)->count_all_results('appointments') ||
                    !$db->trans_status() || !$db->trans_commit()) throw new RuntimeException('Incomplete cancellation.');
            } catch (Throwable $e) {
                $db->trans_rollback();
                throw $e;
            }
            session([self::ALL_TICKET=>null,self::TICKET=>null]);
            return compact('processed','queued','silent')+['mirrors'=>$preview['mirrors']];
        } finally { Caldav_journal::unlock(); }
    }

    private const RESET_TICKET = 'rdv_data_reset_preview';

    /** Nothing identifying a customer or a message is exposed by this preview. */
    private static function resetPlan(int $role, ?int $scope): array
    {
        $db = get_instance()->db;
        $customerId = $scope ?? 0;
        [$agenda, $plans] = self::allProviders($customerId);
        if ($customerId) $db->where('id',$customerId);
        $customers = $db->where('id_roles',$role)->order_by('id')->get('users')->result_array();
        if ($customerId && count($customers)!==1) throw new DomainException('Customer unavailable.');
        $jobs = $db->order_by('appointment_id')->get('appointment_notification_outbox')->result_array();
        if ($customerId) $db->where('customer_id',$customerId);
        $history = $db->order_by('appointment_id')->get('cancellation_history')->result_array();
        if ($customerId) {
            $active = $db->select('id')->where('id_users_customer',$customerId)->where('is_unavailability',0)
                ->get('appointments')->result_array();
            $owned = array_flip(array_merge(array_column($active,'id'),array_column($history,'appointment_id')));
            $jobs = array_filter($jobs,static function($job) use ($owned,$customerId) {
                if (isset($owned[$job['appointment_id']])) return true;
                $data = json_decode($job['snapshot'] ?? '',true);
                return $job['kind']==='delete' && (int)($data['id_users_customer']??0)===$customerId;
            });
        }
        if ($customerId) $db->where('customer_id',$customerId);
        $moveCount = (int)$db->count_all_results('move_history');
        $pending = $uncertain = 0;
        $mail = [];
        foreach ($jobs as $job) {
            // Polling timestamps alone are not a change to the previewed set.
            unset($job['updated_at'], $job['verified_at']);
            if (!in_array($job['state'],['sent','superseded'],true)) ++$pending;
            if (in_array($job['state'],['sending','uncertain'],true)) ++$uncertain;
            $mail[] = self::digest($job);
        }
        $preview = [
            'customers'=>count($customers), 'count'=>$agenda['count'], 'prior'=>$agenda['prior'],
            'future'=>$agenda['count']-$agenda['prior'], 'pending'=>$pending, 'uncertain'=>$uncertain,
            'mirrors'=>$agenda['mirrors'], 'legacy'=>$agenda['legacy'], 'preserved'=>$agenda['preserved'],
            'queue'=>count($jobs), 'history'=>count($history)+$moveCount,
            'phrase'=>($customers || $agenda['count'] || $jobs || $history) ?
                (config('language') === 'french' ? 'TOUT EFFACER' : 'ERASE ALL') : null,
        ];
        if ($scope !== null) {
            $preview['phrase'] = $customers ? 'erase-'.($customerId ?: 'all') : null;
            $preview['label'] = $customerId ? trim($customers[0]['first_name'].' '.$customers[0]['last_name']) : '';
            $preview['eligible'] = $agenda['mailOff'] ? 0 : $agenda['notify'];
        }
        $fingerprint = self::digest(['reset-v2',$scope,session('user_id'),$role,$customers,$agenda['fingerprint'],$mail,$preview,$history]);
        return [$preview,$fingerprint,$plans,array_column($customers,'id'),array_column($jobs,'appointment_id'),$history];
    }

    /** Explicit all-provider reset. No SMTP or DAV transport in the transaction. */
    public static function resetData(bool $execute, string $token, string $confirmation, ?int $scope = null, bool $notify = false): array
    {
        $app = get_instance();
        $db = $app->db;
        $role = (int)$app->customers_model->get_customer_role_id();
        $deliveries = [];
        if (!$role) throw new RuntimeException('Invalid customer role.');
        Caldav_journal::lock();
        try {
            if (!$execute) {
                [$preview,$fingerprint] = self::resetPlan($role,$scope);
                $ticket = bin2hex(random_bytes(24));
                session([self::RESET_TICKET=>['token'=>$ticket,'fingerprint'=>$fingerprint,'expires'=>time()+600]]);
                return $preview + ['ticket'=>$ticket];
            }
            $ticket = session(self::RESET_TICKET);
            if (!is_array($ticket) || $ticket['expires'] < time() || !hash_equals($ticket['token'],$token)) {
                throw new RuntimeException('Preview required.');
            }
            if (!$db->trans_begin()) throw new RuntimeException('Transaction unavailable.');
            try {
                // Customer edits can occur outside the shared sync/notification lock. Lock before the first snapshot read.
                $db->query('SELECT id FROM '.$db->dbprefix('users').' WHERE id_roles = ? ORDER BY id FOR UPDATE',[$role]);
                $db->query('SELECT id FROM '.$db->dbprefix('appointments').' ORDER BY id FOR UPDATE');
                $db->query('SELECT appointment_id FROM '.$db->dbprefix('appointment_notification_outbox').' FOR UPDATE');
                [$preview,$fingerprint,$plans,$ids,$jobIds,$history] = self::resetPlan($role,$scope);
                if (!$preview['phrase'] || $confirmation !== $preview['phrase'] ||
                    !hash_equals($ticket['fingerprint'],$fingerprint)) throw new RuntimeException('Refresh preview.');

                // Keep contact data only in process memory until commit. Never leave a job relying on a deleted user.
                $send = $notify && !empty($preview['eligible']);
                if ($send) $app->load->model('services_model');
                $processed = 0;
                foreach ($plans as [$provider,$plan]) {
                    while ($plan['items']) {
                        if ($send) foreach ($plan['items'] as $item) {
                            if (!$item['future'] || $item['silent']) continue;
                            try {
                                $booking = $app->appointments_model->find($item['id']);
                                $customer = $app->customers_model->find((int)$booking['id_users_customer']);
                                if (!hash_equals($item['recipient'],hash('sha256',$customer['email']))) continue;
                                $deliveries[] = [$booking,$app->services_model->find((int)$booking['id_services']),$provider,$customer];
                            } catch (Throwable $e) { /* Count missing data as unconfirmed, without vetoing deletion. */ }
                        }
                        $processed += count($plan['items']);
                        [$plan] = self::applyBatch($provider,$plan,true);
                    }
                }
                if ($scope) $db->where('id_users_customer',$scope);
                if ($processed !== $preview['count'] || $db->where('is_unavailability',0)->count_all_results('appointments')) {
                    throw new RuntimeException('Incomplete appointment reset.');
                }
                // Include orphaned notifications and their snapshots even when the agendas were already empty.
                foreach (array_chunk($jobIds,self::LIMIT) as $chunk) {
                    if (!$db->where_in('appointment_id',$chunk)->delete('appointment_notification_outbox') ||
                        $db->affected_rows() !== count($chunk)) throw new RuntimeException('Queue changed.');
                }
                require_once APPPATH . 'libraries/Cancellation_history.php';
                foreach ($history as $row) Cancellation_history::purge($row);
                foreach (array_chunk($ids,self::LIMIT) as $chunk) {
                    if ($db->where_in('id_users_customer',$chunk)->count_all_results('appointments')) {
                        throw new RuntimeException('Unexpected customer dependency.');
                    }
                    // Use the role-scoped customer model, including its consent anonymisation.
                    foreach ($chunk as $id) $app->customers_model->delete((int)$id);
                }
                if ($scope) $db->where('id',$scope);
                if ($db->where('id_roles',$role)->count_all_results('users') ||
                    (!$scope && $db->count_all('appointment_notification_outbox')) ||
                    !$db->insert('mail_attempts',['kind'=>'reset','audience'=>'admin','staff_id'=>(int)session('user_id'),
                        'state'=>'discarded','created_at'=>gmdate('Y-m-d H:i:s')]) ||
                    !$db->trans_status() || !$db->trans_commit()) throw new RuntimeException('Incomplete data reset.');
            } catch (Throwable $e) {
                $db->trans_rollback();
                throw $e;
            }
            session([self::RESET_TICKET=>null,self::ALL_TICKET=>null,self::TICKET=>null]);
            unset($preview['phrase']);
        } finally { Caldav_journal::unlock(); }
        if ($scope !== null) {
            $accepted = 0;
            foreach ($deliveries as $delivery) {
                try {
                    $app->load->library('notifications');
                    if ($app->notifications->notifyCancellation(...$delivery)) ++$accepted;
                } catch (Throwable $e) { /* The local transaction has already committed. */ }
            }
            $preview['accepted'] = $accepted;
            $preview['unconfirmed'] = $send ? $preview['eligible'] - $accepted : 0;
        }
        return $preview;
    }
}
