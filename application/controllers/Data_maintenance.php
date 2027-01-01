<?php defined('BASEPATH') or exit('No direct script access allowed');

require_once APPPATH . 'libraries/Caldav_journal.php';
require_once APPPATH . 'libraries/Agenda_cleanup.php';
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
        $this->output->set_header('Cache-Control: no-store, private');
        html_vars(['page_title' => config('language') === 'french' ? 'Gestion des données' : 'Data maintenance',
            'active_menu' => PRIV_SYSTEM_SETTINGS,
            'user_display_name' => $this->accounts->get_user_display_name(session('user_id')),
            'maintenance_providers' => $this->agendaCounts()]);
        $this->load->view('pages/data_maintenance');
    }

    /** Count the rows that actually block erasure, even for an inactive provider. */
    private function agendaCounts(): array
    {
        if (cannot('view', PRIV_APPOINTMENTS)) return [];
        $counts = $this->db->select('id_users_provider, COUNT(*) AS quantity', false)
            ->where('is_unavailability',0)->group_by('id_users_provider')
            ->get('appointments')->result_array();
        $byId = array_column($counts, 'quantity', 'id_users_provider');
        $rows = [];
        foreach ($this->providers_model->get(null, null, null, 'last_name ASC') as $provider) {
            $id = (int) $provider['id'];
            if (!can_manage_provider($id)) continue;
            $rows[] = ['id'=>$id, 'name'=>trim($provider['first_name'].' '.$provider['last_name']),
                'count'=>(int)($byId[$id] ?? 0)];
        }
        return $rows;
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
            if (cannot('view', PRIV_APPOINTMENTS)) throw new RuntimeException('Forbidden');
            $mode = $this->input->post('clear_mode') ?? 'standard';
            if (!is_string($mode)) throw new InvalidArgumentException('Invalid scope.');
            return Agenda_cleanup::plan($this->provider($id),$this->input->post('include_missing') === '1',$mode);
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
            $phrase = config('language') === 'french' ? 'EFFACER LES FICHES' : 'ERASE CUSTOMERS';
        } else throw new InvalidArgumentException('Invalid maintenance action.');
        // Fingerprint exact candidate batch + counts, source revisions, and current safety gates.
        $fingerprint = hash('sha256', json_encode([$kind, $id, $items, $blocked, $future, $prior, $reason], JSON_THROW_ON_ERROR));
        return compact('items', 'blocked', 'future', 'prior', 'reason', 'phrase', 'fingerprint') +
            ['appointments'=>(int)$active, 'notifications'=>(int)$unresolved,
                'providers'=>$active ? $this->agendaCounts() : []];
    }

    private function publicPlan(array $plan): array
    {
        $plan['batch'] = count($plan['items']);
        unset($plan['items'],$plan['next']);
        if (isset($plan['appointments']) && ($plan['reason'] || !$plan['batch'])) {
            // A disabled control must never invite an irreversible action.
            $plan['phrase'] = null;
        }
        return $plan;
    }

    /** Global scope cannot be selected by posting a provider ID of zero to a provider action. */
    public function clear_reservations(): void
    {
        $this->output->set_header('Cache-Control: no-store, private');
        if ($this->input->method()!=='post') { json_response(['success'=>false],405); return; }
        if (cannot('view', PRIV_APPOINTMENTS)) { json_response(['success'=>false],403); return; }
        $action=$this->input->post('action');
        if (!in_array($action,['preview','execute'],true) || $this->input->post('provider_id')!==null) {
            json_response(['success'=>false],400);
            return;
        }
        try {
            $result=Agenda_cleanup::clearAll($action==='execute',(string)$this->input->post('fingerprint'),
                (string)$this->input->post('confirmation'),$this->input->post('ack_missing')==='1');
            json_response(['success'=>true,'result'=>$result]);
        } catch (Throwable $e) { json_response(['success'=>false],409); }
    }

    /** Separate capability from ordinary cancellation. Never infer this scope from a failed check. */
    public function erase_customers(): void
    {
        $this->output->set_header('Cache-Control: no-store, private');
        if ($this->input->method() !== 'post') { json_response(['success'=>false],405); return; }
        if (cannot('view',PRIV_APPOINTMENTS) || cannot('view',PRIV_CUSTOMERS)) {
            json_response(['success'=>false],403); return;
        }
        $action = $this->input->post('action');
        $scope = $this->input->post('scope');
        $raw = $this->input->post('customer_id');
        $one = $scope==='one' && is_string($raw) && (string)(int)$raw===$raw && (int)$raw>0;
        if ((!$one && !($scope==='all' && $raw===null)) || !in_array($action,['preview','execute'],true)) {
            json_response(['success'=>false],400); return;
        }
        try {
            $result = Agenda_cleanup::resetData($action==='execute',(string)$this->input->post('ticket'),
                (string)$this->input->post('confirm'),$one ? (int)$raw : 0,$this->input->post('notify')==='1');
            unset($result['phrase']);
            json_response(['success'=>true,'result'=>$result]);
        } catch (Throwable $e) { json_response(['success'=>false],409); }
    }

    public function reset_data(): void
    {
        $this->output->set_header('Cache-Control: no-store, private');
        if ($this->input->method() !== 'post') { json_response(['success'=>false],405); return; }
        if (cannot('view', PRIV_APPOINTMENTS) || cannot('view', PRIV_CUSTOMERS)) {
            json_response(['success'=>false],403);
            return;
        }
        $action = $this->input->post('action');
        if (!in_array($action, ['preview','execute'], true) || $this->input->post('provider_id') !== null) {
            json_response(['success'=>false],400);
            return;
        }
        try {
            $result = Agenda_cleanup::resetData($action === 'execute',
                (string)$this->input->post('ticket'), (string)$this->input->post('confirmation'));
            json_response(['success'=>true,'result'=>$result]);
        } catch (Throwable $e) {
            log_message('error', 'EA reset declined or rolled back ('.get_class($e).').');
            json_response(['success'=>false],409);
        }
    }

    public function preview(): void
    {
        try {
            method('post');
            $this->output->set_header('Cache-Control: no-store');
            $kind = (string) request('kind');
            $id = (int) request('provider_id', 0);
            $plan = $this->plan($kind,$id);
            if ($kind === 'calendar') Agenda_cleanup::issue($plan);
            json_response(['success' => true, 'plan' => $this->publicPlan($plan)]);
        } catch (Throwable $e) { json_exception($e); }
    }

    public function relink(): void
    {
        if ($this->input->method() !== 'post') { json_response(['success'=>false],405); return; }
        if (cannot('edit', PRIV_APPOINTMENTS) || cannot('view', PRIV_APPOINTMENTS)) {
            json_response(['success'=>false],403); return;
        }
        $this->output->set_header('Cache-Control: no-store');
        try {
            Caldav_journal::lock();
            try {
                $provider = $this->provider((int)$this->input->post('provider_id'));
                $plan = Agenda_cleanup::plan($provider,$this->input->post('include_missing') === '1');
                if (!hash_equals($plan['fingerprint'],(string)$this->input->post('fingerprint'))) {
                    throw new RuntimeException('Stale preview.');
                }
                Agenda_cleanup::relink($provider,$plan,(int)$this->input->post('appointment_id'),
                    (string)$this->input->post('confirmation'));
            } finally { Caldav_journal::unlock(); }
            json_response(['success'=>true]);
        } catch (Throwable $e) { json_response(['success'=>false],409); }
    }

    public function execute(): void
    {
        try {
            method('post');
            $this->output->set_header('Cache-Control: no-store');
            $kind = (string) request('kind');
            $id = (int) request('provider_id', 0);
            Caldav_journal::lock();
            try {
                $plan = $this->plan($kind, $id);
                if (($kind==='calendar' && $plan['mode']!=='standard' && $this->input->post('ack_protected')!=='1') ||
                    ($kind==='calendar' && $plan['includeMissing'] && $this->input->post('ack_missing') !== '1') ||
                    $plan['reason'] || !$plan['items'] || request('confirmation') !== $plan['phrase'] ||
                    !hash_equals($plan['fingerprint'], (string) request('fingerprint'))) {
                    throw new RuntimeException('Preview changed or confirmation is invalid. No action performed.');
                }
                if ($kind === 'calendar') {
                    [$next,$queued,$silent] = Agenda_cleanup::apply($this->provider($id),$plan);
                    unset($next['details']);
                    json_response(['success'=>true,'processed'=>count($plan['items']),'queued'=>$queued,'silent'=>$silent,'plan'=>$this->publicPlan($next)]);
                    return;
                }
                $done = 0;
                foreach ($plan['items'] as $item) {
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
