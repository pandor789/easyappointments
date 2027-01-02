<?php defined('BASEPATH') or exit('No direct script access allowed');

require_once APPPATH . 'libraries/Move_history.php';
require_once __DIR__.'/Appointment_delivery.php';
require_once __DIR__.'/Appointment_reminder.php';

/**
 * Latest appointment notification wins. Persisted in the same transaction as
 * the booking and its DAV intent; email is sent only after two verified reads.
 */
class Appointment_notification_outbox
{
    private static ?array $intent = null;
    public const DELAY_SECONDS = 30;

    public static function withIntent(string $kind, bool $manage, string $reason, callable $fn, ?string $recipientHash = null): mixed
    {
        $previous = self::$intent;
        self::$intent = compact('kind', 'manage', 'reason', 'recipientHash');
        try {
            return $fn();
        } finally {
            self::$intent = $previous;
        }
    }

    private static function db(): object
    {
        return get_instance()->db;
    }

    public static function capture(?array $before, ?array $after): void
    {
        if (!self::$intent) {
            return;
        }
        $intent = self::$intent;
        $record = $intent['kind'] === 'delete' ? $before : $after;
        if ($record && !$record['is_unavailability']) {
            self::enqueue($record, $intent['kind'], $intent['manage'], $intent['reason'], $before);
        }
    }

    public static function localCancellation(array $booking, string $recipientHash): void
    {
        if (!empty($booking['is_unavailability']) || !$recipientHash) throw new RuntimeException('Invalid cancellation.');
        self::withIntent('delete',true,'',fn()=>self::persist($booking,'delete',true,'',true),$recipientHash);
    }

    public static function enqueue(array $appointment, string $kind, bool $manage = true, string $reason = '', ?array $before = null): void
    {
        self::persist($appointment,$kind,$manage,$reason,false,$before);
    }

    private static function persist(array $appointment, string $kind, bool $manage, string $reason, bool $localOnly, ?array $before = null): void
    {
        // Imported events and local restrictions never generate customer/provider mail.
        if (!empty($appointment['is_unavailability'])) return;
        $db = self::db();
        if (!$db->table_exists('appointment_notification_outbox')) {
            throw new RuntimeException('Run the appointment notification outbox migration.');
        }
        Caldav_journal::lock();
        try {
            $id = (int) $appointment['id'];
            $key = ['appointment_id' => $id];
            $previous = $db->get_where('appointment_notification_outbox', $key)->row_array();
            $revision = Caldav_journal::localHash($appointment);
            if ($previous && $previous['revision'] === $revision && $previous['kind'] === $kind) {
                return;
            }
            $settings = $db->get_where('user_settings', ['id_users' => $appointment['id_users_provider']])->row_array();
            $source = !$localOnly && empty($appointment['owavi_local_restore']) && filter_var($settings['caldav_sync'] ?? false, FILTER_VALIDATE_BOOLEAN) ?
                Caldav_journal::source($settings) : null;
            if (!$localOnly && !$source && filter_var($settings['google_sync'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                return; // Legacy Google-only notification behavior is unchanged.
            }
            // Do not store credentials or customer contact details. Cancellation needs a minimal appointment snapshot.
            $snapshot = $kind === 'delete' ? array_intersect_key($appointment, array_flip([
                'id', 'start_datetime', 'end_datetime', 'hash', 'id_services', 'id_users_provider',
                'id_users_customer', 'id_caldav_calendar', 'notes', 'location', 'meeting_link',
                'status', 'is_unavailability', 'owavi_local_restore',
            ])) : null;
            if ($snapshot && !empty(self::$intent['recipientHash'])) {
                $snapshot['bulk_recipient'] = self::$intent['recipientHash'];
            }
            if ($localOnly) {
                $snapshot['local_only_cancelled'] = true;
                $snapshot['id_caldav_calendar'] = null;
            }
            if (!empty($previous['move_id']) && in_array($previous['state'],['waiting','verified'],true)) {
                Move_history::state((int)$previous['move_id'],'superseded');
            }
            $values = [
                'slot_memory'=>$kind==='save' ? Appointment_reminder::memory($appointment,$before,$previous?:null) : null,
                'reminder_at'=>null, 'reminder_key'=>null,
                'reminded_for'=>$kind==='save' ? ($previous['reminded_for']??null) : null,
                'move_id'=>null,
                'provider_id' => $appointment['id_users_provider'], 'source_key' => $source, 'revision' => $revision,
                'kind' => $kind, 'manage_mode' => (int) $manage,
                'snapshot' => $snapshot ? json_encode($snapshot, JSON_THROW_ON_ERROR) : null,
                'reason' => $kind === 'delete' ? $reason : null,
                'state' => 'waiting', 'verified_at' => null, 'updated_at' => gmdate('Y-m-d H:i:s'),
            ];
            if (!($previous ? $db->update('appointment_notification_outbox', $values, $key) :
                $db->insert('appointment_notification_outbox', $key + $values))) {
                throw new RuntimeException('Could not persist appointment notification.');
            }
        } finally {
            Caldav_journal::unlock();
        }
    }

    public static function companySettings(): array
    {
        $company_color = setting('company_color');
        return [
            'company_name' => setting('company_name'), 'company_link' => setting('company_link'),
            'company_email' => setting('company_email'),
            'company_color' => !empty($company_color) && $company_color != DEFAULT_COMPANY_COLOR ? $company_color : null,
            'date_format' => setting('date_format'), 'time_format' => setting('time_format'),
        ];
    }

    private static function update(int $id, array $fields, int $now): void
    {
        if (!self::db()->update('appointment_notification_outbox',
            $fields + ['updated_at' => gmdate('Y-m-d H:i:s', $now)], ['appointment_id' => $id])) {
            throw new RuntimeException('Could not persist notification delivery state.');
        }
    }

    public static function verified(array $job, array $appointment, array $provider): bool
    {
        $CI = get_instance();
        $id = (int) $job['appointment_id'];
        // Do not mark a cancellation as sent if a recipient was removed, changed or opted out after preview.
        if ($job['kind'] === 'delete' && isset($appointment['bulk_recipient'])) {
            $customer = $CI->customers_model->find((int) $appointment['id_users_customer']);
            if (!filter_var(setting('customer_notifications'), FILTER_VALIDATE_BOOLEAN) ||
                !filter_var($customer['email'] ?? '', FILTER_VALIDATE_EMAIL) ||
                !hash_equals($appointment['bulk_recipient'],hash('sha256',$customer['email']))) return false;
        }
        // Provider transfers also require confirmation of the previous mirror deletion.
        $journal = self::db()->get_where('caldav_journal', ['appointment_id' => $id])->result_array();
        foreach ($journal as $row) {
            if (in_array($row['state'], ['pending', 'conflict'], true)) {
                return false;
            }
        }
        // Explicit local cancellation is complete when the local booking is gone. Check both reads.
        if ($job['kind']==='delete' && ($appointment['local_only_cancelled']??false) === true) {
            foreach ($journal as $entry) {
                if ($entry['state']!=='held' || $entry['action']!==null || $entry['reason']!=='local_only_cancelled') return false;
            }
            return !$job['source_key'] && isset($appointment['bulk_recipient']) &&
                (int)$appointment['id']===$id && (int)$appointment['id_users_provider']===(int)$provider['id'] &&
                (int)$customer['id_roles']===(int)$CI->customers_model->get_customer_role_id();
        }
        // This worker does not claim verification of the legacy Google integration.
        if (filter_var($provider['settings']['google_sync'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return false;
        }
        // A newer Outlook busy interval or stale coverage must postpone a confirmation.
        if ($job['kind'] === 'save' && Outlook_calendar_store::blocksBooking($provider, $appointment)) {
            return false;
        }
        if (!$job['source_key']) {
            return !empty($appointment['owavi_local_restore']) || empty($provider['settings']['caldav_sync']);
        }
        if (empty($provider['settings']['caldav_sync']) ||
            Caldav_journal::source($provider['settings']) !== $job['source_key']) {
            return false;
        }
        $state = Caldav_journal::row($provider, $id);
        if (!$state || $state['ownership'] !== 'owned') {
            return false;
        }
        $CI->load->library('caldav_sync');
        $remote = $CI->caldav_sync->get_event_revision($provider, $state['uid']);
        if ($job['kind'] === 'delete') {
            if (($state['reason'] ?? '') === 'remote_cancel_confirmed') {
                $customer = $CI->customers_model->find((int) $appointment['id_users_customer']);
                // If notification settings or email change after cancellation, retain the job for review/retry.
                if (!filter_var(setting('customer_notifications'), FILTER_VALIDATE_BOOLEAN) ||
                    !filter_var($customer['email'] ?? '', FILTER_VALIDATE_EMAIL)) return false;
            }
            return $state['state'] === 'deleted' && ($remote === null ||
                (($state['reason'] ?? '') === 'remote_cancel_confirmed' &&
                    ($remote['event']['status'] ?? '') === 'CANCELLED' &&
                    ($remote['event']['id'] ?? '') === $state['uid'] && empty($remote['recurring'])));
        }
        return $state['state'] === 'clean' && $state['local_hash'] === $job['revision'] &&
            $remote && $remote['etag'] === $state['remote_etag'] &&
            $remote['event']['status'] !== 'CANCELLED' &&
            $remote['event']['start_datetime'] === $appointment['start_datetime'] &&
            $remote['event']['end_datetime'] === $appointment['end_datetime'] &&
            !Caldav_journal::remoteOverlap($provider, $appointment, $state['uid']);
    }

    /**
     * CLI worker. Test clock/sender arguments are for in-process integration
     * tests only, not request parameters. A crashed SMTP claim is uncertain,
     * not blindly replayed (SMTP cannot ensure exactly-once delivery).
     */
    public static function process(?int $now = null, ?callable $sender = null): void
    {
        $now ??= time();
        $CI = get_instance();
        $CI->load->model('providers_model');
        $CI->load->model('services_model');
        $CI->load->model('customers_model');
        $CI->load->library('notifications');
        if (!self::db()->table_exists('appointment_notification_outbox')) {
            return;
        }
        Caldav_journal::lock();
        try {
            $db = self::db();
            // The common advisory lock means no previous sender remains active.
            $db->where('state', 'sending')->update('appointment_notification_outbox',
                ['state' => 'uncertain', 'updated_at' => gmdate('Y-m-d H:i:s', $now)]);
            $jobs = $db->where_in('state', ['waiting', 'verified'])->order_by('updated_at', 'ASC')
                ->limit(20)->get('appointment_notification_outbox')->result_array();
            foreach ($jobs as $job) {
                $id = (int) $job['appointment_id'];
                $live = $db->get_where('appointments', ['id' => $id])->row_array();
                if (($job['kind'] === 'delete' && $live) ||
                    ($job['kind'] === 'save' && (!$live || Caldav_journal::localHash($live) !== $job['revision']))) {
                    Move_history::state((int)($job['move_id']??0),'superseded');
                    self::update($id, ['state' => 'superseded', 'snapshot' => null, 'reason' => null], $now);
                    continue;
                }
                $appointment = $job['kind'] === 'delete' ? json_decode($job['snapshot'], true, 512, JSON_THROW_ON_ERROR) : $live;
                try {
                    $provider = $CI->providers_model->find((int) $job['provider_id']);
                    if (!self::verified($job, $appointment, $provider)) {
                        self::update($id, ['state' => 'waiting', 'verified_at' => null], $now);
                        continue;
                    }
                    if (!$job['verified_at']) {
                        self::update($id, ['state' => 'verified', 'verified_at' => gmdate('Y-m-d H:i:s', $now)], $now);
                        continue;
                    }
                    if ($now - strtotime($job['verified_at'] . ' UTC') < self::DELAY_SECONDS) {
                        continue;
                    }
                    $service = $CI->services_model->find((int) $appointment['id_services']);
                    $customer = $CI->customers_model->find((int) $appointment['id_users_customer']);
                    $settings = self::companySettings();
                    if ($job['kind']==='save') $settings['previous_slots']=Appointment_reminder::previous($job,$appointment);
                    $claims = Appointment_delivery::claims($job,$customer,$provider);
                } catch (Throwable $e) {
                    self::update($id, ['state' => 'waiting', 'verified_at' => null], $now);
                    log_message('error', 'Appointment notification verification failed for ' . $id . ': ' . get_class($e));
                    continue;
                }
                // Persist claim before external side effect. Never send a stale snapshot.
                $moveId = (int)($job['move_id']??0);
                if ($moveId && !isset($claims['customer'])) {
                    $recipient = Move_history::recipientState((int)$appointment['id_users_customer']);
                    Move_history::state($moveId,$recipient==='waiting'?'sending':$recipient);
                }
                self::update($id, ['state' => 'sending'], $now);
                try {
                    $sent = $sender ? $sender($job, $appointment) :
                        ($job['kind'] === 'delete' ?
                            $CI->notifications->send_appointment_deleted_now($appointment, $service, $provider, $customer, $settings, $job['reason'] ?? '') :
                            $CI->notifications->send_appointment_saved_now($appointment, $service, $provider, $customer, $settings, (bool) $job['manage_mode'], $moveId,null,$claims));
                    if (array_diff($claims,['accepted'])) $sent=false;
                    self::update($id, $sent ? ['state' => 'sent', 'snapshot' => null, 'reason' => null] :
                        ['state' => 'uncertain'], $now);
                } catch (Throwable $e) {
                    self::update($id, ['state' => 'uncertain'], $now);
                    log_message('error', 'Appointment notification delivery uncertain for ' . $id . ': ' . get_class($e));
                }
            }
        } finally {
            Caldav_journal::unlock();
        }
    }
}
