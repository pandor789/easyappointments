<?php defined('BASEPATH') or exit('No direct script access allowed');

/* ----------------------------------------------------------------------------
 * Easy!Appointments - Online Appointment Scheduler
 *
 * @package     EasyAppointments
 * @author      A.Tselegidis <alextselegidis@gmail.com>
 * @copyright   Copyright (c) Alex Tselegidis
 * @license     https://opensource.org/licenses/GPL-3.0 - GPLv3
 * @link        https://easyappointments.org
 * @since       v1.6.0
 * ---------------------------------------------------------------------------- */

/**
 * Caldav_settings controller.
 *
 * Handles CalDAV integration settings.
 *
 * @package Controllers
 */
require_once APPPATH . 'libraries/Caldav_journal.php';
require_once APPPATH . 'libraries/Caldav_held_review.php';
require_once APPPATH . 'libraries/Calendar_supervision.php';
require_once APPPATH . 'libraries/Calendar_subscription.php';
require_once APPPATH . 'libraries/Calendar_identity.php';

class Caldav_settings extends EA_Controller
{
    public function __construct()
    {
        parent::__construct();

        if (!session('user_id') || cannot('edit', PRIV_SYSTEM_SETTINGS) || cannot('edit', PRIV_USERS)) {
            show_error('Forbidden', 403);
        }

        $this->load->model('providers_model');
        $this->load->model('roles_model');
        $this->load->library('accounts');
    }

    /** Do not send provider records or stored credentials to the browser. */
    public function index(): void
    {
        method('get');

        $providers = array_map(fn($provider) => [
            'id' => (int) $provider['id'],
            'name' => trim($provider['first_name'] . ' ' . $provider['last_name']),
        ], array_values(array_filter($this->providers_model->get(), fn($provider) => can_manage_provider((int) $provider['id']))));

        $selected = (int) request('provider_id', 0);
        if (!in_array($selected, array_column($providers, 'id'), true)) {
            $selected = $providers[0]['id'] ?? 0;
        }

        $user_id = session('user_id');
        $role_slug = session('role_slug');

        html_vars([
            'page_title' => 'Baïkal / CalDAV',
            'active_menu' => PRIV_SYSTEM_SETTINGS,
            'user_display_name' => $this->accounts->get_user_display_name($user_id),
            'privileges' => $this->roles_model->get_permissions_by_slug($role_slug),
            'baikal_providers' => $providers,
            'baikal_selected_provider' => $selected,
            'baikal_allowed_hosts' => setting('caldav_allowed_hosts', ''),
        ]);

        script_vars([
            'user_id' => $user_id,
            'role_slug' => $role_slug,
        ]);

        $this->load->view('pages/caldav_settings');
    }

    private function provider(): array
    {
        check('provider_id', 'integer');
        $id = (int) request('provider_id');
        if ($id <= 0 || !can_manage_provider($id)) {
            throw new InvalidArgumentException('Invalid provider.');
        }
        $provider = $this->providers_model->find($id);
        if ((int) $provider['id_roles'] !== $this->providers_model->get_provider_role_id()) {
            throw new InvalidArgumentException('Invalid provider.');
        }
        return $provider;
    }

    /** Local read-only inventory. Includes historical sources but never their credentials. */
    public function held_inventory(): void
    {
        if ($this->input->method() !== 'get') {
            show_error('Method not allowed', 405);
        }
        try {
            $provider = $this->provider();
            $page = (int) request('page', 1);
            $this->output->set_header('Cache-Control: no-store');
            json_response(['success' => true] + Caldav_held_review::inventory($provider, $page));
        } catch (Throwable $e) {
            json_response(['success' => false, 'message' => 'Inventory unavailable.'], 400);
        }
    }

    /** Explicit single-row comparison: GET/PROPFIND/REPORT on the current calendar only. */
    public function held_check(): void
    {
        if ($this->input->method() !== 'post') {
            show_error('Method not allowed', 405);
        }
        try {
            $provider = $this->provider();
            check('journal_id', 'integer');
            $id = (int) request('journal_id');
            $this->output->set_header('Cache-Control: no-store');
            json_response(['success' => true, 'journal_id' => $id,
                'remote' => Caldav_held_review::checkRemote($provider, $id)]);
        } catch (Throwable $e) {
            json_response(['success' => false, 'message' => 'Mapping unavailable or outside the active calendar.'], 400);
        }
    }

    /** Names and title format change local preferences only. No DAV write or email. */
    public function identity(): void
    {
        if ($this->input->method() !== 'post') show_error('Method not allowed', 405);
        Caldav_journal::lock();
        try {
            $provider = $this->provider();
            Calendar_identity::saveLocal($provider, request('ea_name'), request('title_format'), request('baikal_name'));
            json_response(['success' => true, 'identity' => Calendar_identity::preferences($provider)]);
        } catch (Throwable $e) {
            json_response(['success' => false, 'message' => 'Invalid calendar name or title format.'], 400);
        } finally { Caldav_journal::unlock(); }
    }

    /** Separate opt-in: the setting itself never synchronizes, sends email or cancels an event. */
    public function cancellation_policy(): void
    {
        if ($this->input->method() !== 'post') show_error('Method not allowed', 405);
        Caldav_journal::lock();
        try {
            $provider = $this->provider();
            $enabled = request('enabled');
            if (!in_array($enabled, ['0', '1'], true)) throw new InvalidArgumentException('Invalid policy.');
            if ($enabled === '1' && request('confirm') !== '1') throw new InvalidArgumentException('Confirmation required.');
            Caldav_journal::setRemoteCancellation($provider, $enabled === '1');
            json_response(['success' => true, 'remote_cancellation_enabled' => (bool) Caldav_journal::remoteCancellationSince($provider)]);
        } catch (Throwable $e) {
            json_response(['success' => false, 'message' => config('language') === 'french' ? 'Vérifiez la connexion Baïkal et la confirmation.' : 'Policy unchanged: check Baikal connection and confirmation.'], 400);
        } finally { Caldav_journal::unlock(); }
    }

    /** Issue or revoke a single provider's private subscription; no calendar changes. */
    public function subscription(): void
    {
        if ($this->input->method() !== 'post') {
            show_error('Method not allowed', 405);
        }
        try {
            $provider = $this->provider();
            $id = (int) $provider['id'];
            $action = request('action');
            $this->output->set_header('Cache-Control: no-store');
            if ($action === 'rotate') {
                $token = Calendar_subscription::rotate($id);
                $url = trusted_site_url('calendar_feed/read') . '?' . http_build_query(['provider_id' => $id, 'token' => $token]);
                json_response(['success' => true, 'enabled' => true, 'url' => $url]);
            } elseif ($action === 'revoke') {
                Calendar_subscription::revoke($id);
                json_response(['success' => true, 'enabled' => false]);
            } else {
                json_response(['success' => false, 'message' => 'Unknown subscription action.'], 400);
            }
        } catch (Throwable $e) {
            json_response(['success' => false, 'message' => 'Subscription operation failed.'], 400);
        }
    }

    /** Explicit live diagnostic; POST gives CSRF protection, but never changes state. */
    public function supervision(): void
    {
        if ($this->input->method() !== 'post') {
            show_error('Method not allowed', 405);
        }
        try {
            $provider = $this->provider();
            $this->output->set_header('Cache-Control: no-store');
            json_response(['success' => true] + Calendar_supervision::report($provider, (int) request('days', 30)));
        } catch (Throwable $e) {
            json_response(['success' => false, 'message' => config('language') === 'french'
                ? 'Diagnostic incomplet : inventaire trop volumineux, indisponible ou modifié pendant la lecture. Réessayez.'
                : 'Diagnostic incomplete: inventory too large, unavailable or changed during the read. Try again.'], 400);
        }
    }

    /** Read actual connection configuration and journal counts; not an online connectivity claim. */
    public function status(): void
    {
        try {
            method('get');
            $provider = $this->provider();
            $settings = $provider['settings'];
            $enabled = filter_var($settings['caldav_sync'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $counts = ['pending' => 0, 'conflict' => 0, 'held' => 0];
            $last_success = null;
            $remote_cancellations = [];
            if ($enabled) {
                foreach (Caldav_journal::entries($provider) as $entry) {
                    if (isset($counts[$entry['state']])) {
                        ++$counts[$entry['state']];
                    }
                }
                $recent = array_values(array_filter(Caldav_journal::entries($provider),
                    fn($entry) => $entry['state'] === 'deleted' && $entry['reason'] === 'remote_cancel_confirmed'));
                usort($recent, fn($a, $b) => strcmp($b['updated_at'], $a['updated_at']));
                foreach (array_slice($recent, 0, 10) as $entry) {
                    $job = $this->db->get_where('appointment_notification_outbox', [
                        'appointment_id' => $entry['appointment_id'], 'provider_id' => $provider['id'],
                    ])->row_array();
                    $remote_cancellations[] = ['appointment_id' => (int) $entry['appointment_id'],
                        'start' => $entry['remote_start'], 'end' => $entry['remote_end'],
                        'at' => $entry['updated_at'], 'notification' => $this->db->get_where('cancellation_history',
                            ['appointment_id'=>$entry['appointment_id']])->row_array()['mail'] ?? $job['state'] ?? 'unknown'];
                }
                $stored = json_decode((string) setting('caldav_last_success_' . $provider['id'], ''), true);
                if (($stored['source'] ?? '') === Caldav_journal::source($settings)) {
                    $last_success = $stored['at'] ?? null;
                }
            }

            json_response(['success' => true, 'enabled' => $enabled,
                'google_enabled' => filter_var($settings['google_sync'] ?? false, FILTER_VALIDATE_BOOLEAN),
                'url' => $enabled ? (string) $settings['caldav_url'] : '',
                'username' => $enabled ? (string) $settings['caldav_username'] : '',
                'pending' => $counts['pending'], 'conflicts' => $counts['conflict'], 'held' => $counts['held'],
                'last_success' => $last_success, 'outlook' => Outlook_calendar_store::status($provider),
                'notifications' => Calendar_supervision::notificationStatus($provider),
                'identity' => Calendar_identity::preferences($provider),
                'remote_cancellation_enabled' => (bool) Caldav_journal::remoteCancellationSince($provider),
                'remote_cancellations' => $remote_cancellations,
                'subscription_enabled' => Calendar_subscription::enabled((int) $provider['id'])]);
        } catch (Throwable $e) {
            json_exception($e);
        }
    }

    /** Read-only discovery. Password is used for this request, not stored or returned. */
    public function discover(): void
    {
        try {
            method('post');
            $this->provider();
            check('caldav_url', 'string');
            check('caldav_username', 'string');
            check('caldav_password', 'string');
            $this->load->library('caldav_sync');
            $calendars = $this->caldav_sync->discover_calendars(
                trim(request('caldav_url')),
                trim(request('caldav_username')),
                request('caldav_password'),
            );
            json_response(['success' => true, 'calendars' => $calendars]);
        } catch (Throwable $e) {
            $this->connection_error($e);
        }
    }

    /** Recheck a stored connection without sending its password to the browser. */
    public function test_saved(): void
    {
        try {
            method('post');
            $provider = $this->provider();
            $settings = $provider['settings'];
            if (!filter_var($settings['caldav_sync'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                throw new InvalidArgumentException('No CalDAV calendar is configured.');
            }
            $this->load->library('caldav_sync');
            $result = $this->caldav_sync->inspect_calendar(
                $settings['caldav_url'], $settings['caldav_username'], $settings['caldav_password']
            );
            json_response(['success' => true, 'calendar' => $result]);
        } catch (Throwable $e) {
            $this->connection_error($e);
        }
    }

    private function connection_error(Throwable $e): void
    {
        $status = $e instanceof \GuzzleHttp\Exception\RequestException && $e->hasResponse()
            ? $e->getResponse()->getStatusCode() : 0;
        if ($status === 401) {
            $message = lang('invalid_credentials_provided');
        } elseif ($status === 403) {
            $message = config('language') === 'french' ? 'Accès au calendrier refusé.' : 'Calendar access denied.';
        } elseif ($e instanceof InvalidArgumentException) {
            $message = $e->getMessage();
        } else {
            // Do not return or log DAV response bodies or credentials.
            $message = config('language') === 'french'
                ? 'Le serveur CalDAV ne répond pas correctement. Vérifiez son adresse, le réseau et le certificat.'
                : 'The CalDAV server did not respond correctly. Check its address, network and certificate.';
            log_message('error', 'CalDAV settings connection check failed: HTTP ' . $status);
        }
        json_response(['success' => false, 'message' => $message], $status === 401 || $status === 403 ? $status : 400);
    }

    /** Save only the dedicated allow-list; never accept arbitrary setting names. */
    public function save(): void
    {
        try {
            method('post');
            check('caldav_settings', 'array');
            $settings = request('caldav_settings');
            if (count($settings) !== 1 || ($settings[0]['name'] ?? '') !== 'caldav_allowed_hosts' ||
                !is_string($settings[0]['value'] ?? null) || strlen($settings[0]['value']) > 8000) {
                throw new InvalidArgumentException('Invalid CalDAV allowed hosts setting.');
            }
            setting(['caldav_allowed_hosts' => trim($settings[0]['value'])]);
            json_response(['success' => true]);
        } catch (Throwable $e) {
            json_exception($e);
        }
    }
}
