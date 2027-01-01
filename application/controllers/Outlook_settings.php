<?php defined('BASEPATH') or exit('No direct script access allowed');

require_once APPPATH . 'libraries/Caldav_journal.php';

class Outlook_settings extends EA_Controller
{
    public function __construct()
    {
        parent::__construct();
        if (!session('user_id') || cannot('edit', PRIV_SYSTEM_SETTINGS) || cannot('edit', PRIV_USERS)) {
            show_error('Forbidden', 403);
        }
        $this->output->set_header('Cache-Control: no-store, private');
        $this->output->set_header('Referrer-Policy: no-referrer');
        $this->load->model('providers_model');
        $this->load->model('roles_model');
        $this->load->library('accounts');
    }

    private function provider(int $id): array
    {
        if ($id <= 0 || !can_manage_provider($id)) {
            show_error('Forbidden', 403);
        }
        $provider = $this->providers_model->find($id);
        if ((int) $provider['id_roles'] !== $this->providers_model->get_provider_role_id()) {
            show_error('Forbidden', 403);
        }
        return $provider;
    }

    public function index(): void
    {
        if ($this->input->method() !== 'get') {
            show_error('Method not allowed', 405);
        }
        $providers = [];
        foreach ($this->providers_model->get() as $provider) {
            if (can_manage_provider((int) $provider['id'])) {
                $providers[] = ['id' => (int) $provider['id'], 'name' => trim($provider['first_name'] . ' ' . $provider['last_name'])];
            }
        }
        $selected = (int) $this->input->get('provider_id');
        if (!$selected) {
            $selected = $providers[0]['id'] ?? 0;
        }
        if ($selected && !in_array($selected, array_column($providers, 'id'), true)) {
            show_error('Forbidden', 403);
        }
        $status = $selected ? Outlook_calendar_store::status($this->provider($selected)) : ['enabled' => false, 'fresh' => false];
        $user = session('user_id');
        html_vars([
            'page_title' => 'Outlook / ICS',
            'active_menu' => PRIV_SYSTEM_SETTINGS,
            'user_display_name' => $this->accounts->get_user_display_name($user),
            'privileges' => $this->roles_model->get_permissions_by_slug(session('role_slug')),
            'outlook_providers' => $providers,
            'outlook_selected' => $selected,
            'outlook_status' => $status,
            'outlook_feedback' => $this->session->flashdata('outlook_feedback'),
        ]);
        script_vars(['user_id' => $user, 'role_slug' => session('role_slug')]);
        $this->load->view('pages/outlook_settings');
    }

    public function status(): void
    {
        if ($this->input->method() !== 'get') {
            show_error('Method not allowed', 405);
        }
        $provider = $this->provider((int) $this->input->get('provider_id'));
        json_response(['success' => true] + Outlook_calendar_store::status($provider));
    }

    private function feedback(int $id, string $code): void
    {
        $this->session->set_flashdata('outlook_feedback', $code);
        redirect('outlook_settings?provider_id=' . $id, 'location', 303);
    }

    public function connect(): void
    {
        if ($this->input->method() !== 'post') {
            show_error('Method not allowed', 405);
        }
        $id = (int) $this->input->post('provider_id');
        $provider = $this->provider($id);
        try {
            // POST only: never accept a confidential ICS URL in a query string.
            $url = $this->input->post('ics_url');
            if (!is_string($url)) {
                throw new InvalidArgumentException('Missing Outlook link.');
            }
            Outlook_calendar_store::connect($provider, trim($url));
            $this->feedback($id, 'connected');
        } catch (Throwable $e) {
            // No original exception or request content (including ICS URL).
            $this->feedback($id, 'connect_failed');
        }
    }

    public function rename(): void
    {
        if ($this->input->method() !== 'post') show_error('Method not allowed', 405);
        $id = (int) $this->input->post('provider_id');
        $provider = $this->provider($id);
        try {
            Outlook_calendar_store::rename($provider, $this->input->post('calendar_name'));
            $this->feedback($id, 'renamed');
        } catch (Throwable $e) { $this->feedback($id, 'rename_failed'); }
    }

    public function refresh(): void
    {
        if ($this->input->method() !== 'post') {
            show_error('Method not allowed', 405);
        }
        $id = (int) $this->input->post('provider_id');
        $provider = $this->provider($id);
        try {
            $ok = Outlook_calendar_store::refresh($provider, true);
            $this->feedback($id, $ok ? 'refreshed' : 'refresh_failed');
        } catch (Throwable $e) {
            $this->feedback($id, 'refresh_failed');
        }
    }

    public function disconnect(): void
    {
        if ($this->input->method() !== 'post') {
            show_error('Method not allowed', 405);
        }
        $id = (int) $this->input->post('provider_id');
        $provider = $this->provider($id);
        if ($this->input->post('confirm_disconnect') !== '1') {
            show_error('Confirmation required', 400);
        }
        try {
            Outlook_calendar_store::disconnect($provider);
            $this->feedback($id, 'disconnected');
        } catch (Throwable $e) {
            $this->feedback($id, 'disconnect_failed');
        }
    }
}
