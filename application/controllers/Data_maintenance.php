<?php defined('BASEPATH') or exit('No direct script access allowed');

require_once APPPATH . 'libraries/Caldav_journal.php';
require_once APPPATH . 'libraries/Appointment_notification_outbox.php';

/** Explicit administrative action. No external calendar or unavailability deletion. */
final class Data_maintenance extends EA_Controller
{
    private const LIMIT = 100;

    public function __construct()
    {
        parent::__construct();
        if (!session('user_id') || session('role_slug') !== DB_SLUG_ADMIN ||
            cannot('edit', PRIV_SYSTEM_SETTINGS) || cannot('delete', PRIV_APPOINTMENTS) ||
            cannot('delete', PRIV_CUSTOMERS)) {
            show_error('Forbidden', 403);
        }
        $this->load->model('providers_model');
        $this->load->model('appointments_model');
        $this->load->model('customers_model');
        $this->load->library('accounts');
    }

    public function index(): void
    {
        method('get');
        $providers = array_map(fn($p) => ['id' => (int) $p['id'], 'name' => trim($p['first_name'] . ' ' . $p['last_name'])],
            $this->providers_model->get());
        html_vars(['page_title' => 'Data maintenance', 'active_menu' => PRIV_SYSTEM_SETTINGS,
            'user_display_name' => $this->accounts->get_user_display_name(session('user_id')), 'maintenance_providers' => $providers]);
        $this->load->view('pages/data_maintenance');
    }

    private function provider(int $id): array
    {
        if ($id <= 0 || !can_manage_provider($id)) throw new InvalidArgumentException('Invalid provider.');
        $p = $this->providers_model->find($id);
        if ((int) $p['id_roles'] !== $this->providers_model->get_provider_role_id()) throw new InvalidArgumentException('Invalid provider.');
        return $p;
    }

    private function plan(string $kind, int $id): array
    {
        $items = [];
        $blocked = 0;
        $future = 0;
        $prior = 0;
        $reason = null;
        if ($kind === 'calendar') {
            $p = $this->provider($id);
            $rows = $this->appointments_model->get(['id_users_provider' => $id], null, null, 'id ASC');
            $enabled = filter_var($p['settings']['caldav_sync'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $google = filter_var($p['settings']['google_sync'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $now = new DateTimeImmutable('now', new DateTimeZone($p['timezone']));
            foreach ($rows as $row) {
                $journal = $this->db->get_where('caldav_journal', ['appointment_id' => $row['id']])->result_array();
                $current = $enabled ? Caldav_journal::row($p, (int) $row['id']) : null;
                // Unknown/held/source-changed/legacy mappings never become writable just because of bulk mode.
                $safe = !$google && empty($row['id_google_calendar']) &&
                    (empty($row['id_caldav_calendar']) && !$journal ||
                        $current && $current['ownership'] === 'owned' && ($current['record_kind'] ?? '') === 'appointment' &&
                        in_array($current['state'], ['clean', 'conflict'], true) &&
                        $current['uid'] === $row['id_caldav_calendar']);
                foreach ($journal as $entry) {
                    if ((!$current || (int) $entry['id'] !== (int) $current['id']) && $entry['state'] !== 'deleted') $safe = false;
                    if ($entry['state'] === 'held' || $entry['ownership'] !== 'owned') $safe = false;
                }
                if (!$safe) { ++$blocked; continue; }
                $isFuture = new DateTimeImmutable($row['start_datetime'], $now->getTimezone()) > $now;
                if ($isFuture) ++$future; else ++$prior;
                if (count($items) < self::LIMIT) $items[] = [
                    'id' => (int) $row['id'], 'revision' => Caldav_journal::localHash($row),
                    'future' => $isFuture, 'journal' => $journal,
                ];
            }
            if ($google) $reason = 'google_legacy';
            $phrase = 'CANCEL ' . $id;
        } elseif ($kind === 'customers') {
            // No FK cascades, and cancellation emails must have finished before deleting identities.
            $customers = $this->customers_model->get(null, null, null, 'id ASC');
            $active = $this->db->where('is_unavailability', false)->count_all_results('appointments');
            $unresolved = $this->db->where_not_in('state', ['sent', 'superseded'])
                ->count_all_results('appointment_notification_outbox');
            if ($active) $reason = 'appointments_remaining';
            elseif ($unresolved) $reason = 'notifications_remaining';
            elseif (setting('disable_booking') !== '1') $reason = 'disable_booking_first';
            if ($reason) $blocked = count($customers);
            else foreach ($customers as $customer) {
                if (count($items) >= self::LIMIT) break;
                $items[] = ['id' => (int) $customer['id'], 'revision' => hash('sha256', json_encode($customer, JSON_THROW_ON_ERROR))];
            }
            $prior = $reason ? 0 : count($customers);
            $phrase = 'ERASE CUSTOMERS';
        } else throw new InvalidArgumentException('Invalid maintenance action.');
        // Fingerprint exact candidate batch + counts, source revisions, and current safety gates.
        $fingerprint = hash('sha256', json_encode([$kind, $id, $items, $blocked, $future, $prior, $reason], JSON_THROW_ON_ERROR));
        return compact('items', 'blocked', 'future', 'prior', 'reason', 'phrase', 'fingerprint');
    }

    private function publicPlan(array $plan): array
    {
        $plan['batch'] = count($plan['items']);
        unset($plan['items']);
        return $plan;
    }

    public function preview(): void
    {
        try {
            method('post');
            $this->output->set_header('Cache-Control: no-store');
            $kind = (string) request('kind');
            $id = (int) request('provider_id', 0);
            json_response(['success' => true, 'plan' => $this->publicPlan($this->plan($kind, $id))]);
        } catch (Throwable $e) { json_exception($e); }
    }

    public function execute(): void
    {
        try {
            method('post');
            $kind = (string) request('kind');
            $id = (int) request('provider_id', 0);
            Caldav_journal::lock();
            try {
                $plan = $this->plan($kind, $id);
                if ($plan['reason'] || !$plan['items'] || request('confirmation') !== $plan['phrase'] ||
                    !hash_equals($plan['fingerprint'], (string) request('fingerprint'))) {
                    throw new RuntimeException('Preview changed or confirmation is invalid. No action performed.');
                }
                $done = 0;
                foreach ($plan['items'] as $item) {
                    if ($kind === 'calendar') {
                        // Model hook persists owned tombstone and (future only) notification atomically.
                        if ($item['future']) Appointment_notification_outbox::withIntent('delete', true, '',
                            fn() => $this->appointments_model->delete($item['id']));
                        else $this->appointments_model->delete($item['id']);
                    } else {
                        // Booking is disabled; the shared lock excludes appointment and notification writes.
                        $customer = $this->customers_model->find($item['id']);
                        if (!$this->db->trans_begin()) throw new RuntimeException('Could not begin customer transaction.');
                        try {
                            if ($this->db->get_where('appointments', ['id_users_customer' => $item['id']])->num_rows()) {
                                throw new RuntimeException('Customer still has appointments.');
                            }
                            $this->db->where('id_users', $item['id'])->update('consents', ['ip' => '0.0.0.0']);
                            if (!empty($customer['email'])) {
                                $this->db->where('email', $customer['email'])->where('id_users IS NULL', null, false)
                                    ->update('consents', ['ip' => '0.0.0.0']);
                            }
                            $this->customers_model->delete($item['id']);
                            if (!$this->db->trans_status() || !$this->db->trans_commit()) throw new RuntimeException('Customer erasure failed.');
                        } catch (Throwable $e) { $this->db->trans_rollback(); throw $e; }
                    }
                    ++$done;
                }
                json_response(['success' => true, 'processed' => $done, 'plan' => $this->publicPlan($this->plan($kind, $id))]);
            } finally { Caldav_journal::unlock(); }
        } catch (Throwable $e) { json_exception($e); }
    }

    /** Admin only, POST + application CSRF, never accept a file or secret in a URL. */
    public function archive(): void
    {
        method('post');
        $this->output->set_header('Cache-Control: no-store');
        require_once APPPATH . 'libraries/Owavi_archive.php';
        $action = $this->input->post('action');
        try {
            if (!in_array($action, ['export','preview','restore'], true)) throw new InvalidArgumentException();
            $archive = new Owavi_archive();
            Caldav_journal::lock();
            try {
                if (!$this->db->trans_begin()) throw new RuntimeException();
                try {
                    $result = $action === 'export' ? $archive->snapshot() : $archive->restore(
                        (string) $this->input->post('payload'), $action === 'restore',
                        (string) $this->input->post('confirmation'), (string) $this->input->post('fingerprint'));
                    if (!$this->db->trans_status() || !$this->db->trans_commit()) throw new RuntimeException();
                } catch (Throwable $e) { $this->db->trans_rollback(); throw $e; }
            } finally { Caldav_journal::unlock(); }
            json_response(['success'=>true] + $result);
        } catch (Throwable $e) {
            json_response(['success'=>false, 'error'=> $e instanceof LengthException ? 'size' : 'invalid_or_changed'], 422);
        }
    }
}
