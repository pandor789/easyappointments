<?php defined('BASEPATH') or exit('No direct script access allowed');

/* ----------------------------------------------------------------------------
 * Easy!Appointments - Online Appointment Scheduler
 *
 * @package     EasyAppointments
 * @author      A.Tselegidis <alextselegidis@gmail.com>
 * @copyright   Copyright (c) Alex Tselegidis
 * @license     https://opensource.org/licenses/GPL-3.0 - GPLv3
 * @link        https://easyappointments.org
 * @since       v1.5.0
 * ---------------------------------------------------------------------------- */

/**
 * Integrations controller.
 *
 * Displays the integrations page.
 *
 * @package Controllers
 */
class Integrations extends EA_Controller
{
    /**
     * Integrations constructor.
     */
    public function __construct()
    {
        parent::__construct();

        $this->load->model('appointments_model');
        $this->load->model('customers_model');
        $this->load->model('services_model');
        $this->load->model('providers_model');
        $this->load->model('roles_model');
        $this->load->model('settings_model');

        $this->load->library('accounts');
        $this->load->library('google_sync');
        $this->load->library('notifications');
        $this->load->library('synchronization');
        $this->load->library('timezones');
    }

    /**
     * Render the settings page.
     */
    public function index(): void
    {
        method('get');

        session(['dest_url' => site_url('integrations')]);

        $user_id = session('user_id');

        if (cannot('view', PRIV_SYSTEM_SETTINGS)) {
            if ($user_id) {
                abort(403, 'Forbidden');
            }

            redirect('login');

            return;
        }

        $role_slug = session('role_slug');

        // Report only configuration flags, never tokens, identities or endpoint details.
        $configured=[
            'baikal'=>(bool)$this->db->where('caldav_sync',1)->count_all_results('user_settings'),
            'outlook'=>$this->db->table_exists('outlook_sources') && $this->db->count_all('outlook_sources')>0,
            'mirotalk'=>setting('owavi_mirotalk_enabled','0')==='1',
            'google-calendar'=>(bool)$this->db->where('google_sync',1)->count_all_results('user_settings'),
            'jitsi'=>setting('jitsi_enabled','0')==='1',
            'webhooks'=>$this->db->table_exists('webhooks') && $this->db->count_all('webhooks')>0,
            'google_analytics'=>!empty(setting('google_analytics_code')),
            'matomo_analytics'=>!empty(setting('matomo_analytics_url')) && !empty(setting('matomo_analytics_site_id')),
            'api'=>!empty(setting('api_token')), 'ldap'=>setting('ldap_is_active','0')==='1',
            'altcha'=>setting('altcha_enabled','0')==='1',
        ];
        html_vars([
            'connected'=>$configured,
            'page_title' => lang('integrations'),
            'active_menu' => PRIV_SYSTEM_SETTINGS,
            'user_display_name' => $this->accounts->get_user_display_name($user_id),
            'privileges' => $this->roles_model->get_permissions_by_slug($role_slug),
        ]);

        $this->load->view('pages/integrations');
    }
}
