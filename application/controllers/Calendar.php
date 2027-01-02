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
 * Calendar controller.
 *
 * Handles calendar related operations.
 *
 * @package Controllers
 */
require_once APPPATH . 'libraries/Caldav_journal.php';
require_once APPPATH . 'libraries/Calendar_layers.php';

require_once APPPATH.'libraries/Mirotalk_booking.php';

class Calendar extends EA_Controller
{
    public array $allowed_customer_fields = [
        'id',
        'first_name',
        'last_name',
        'email',
        'phone_number',
        'address',
        'city',
        'state',
        'zip_code',
        'timezone',
        'language',
        'notes',
        'custom_field_1',
        'custom_field_2',
        'custom_field_3',
        'custom_field_4',
        'custom_field_5',
    ];

    public array $optional_customer_fields = [
        //
    ];

    public array $allowed_appointment_fields = [
        'id',
        'start_datetime',
        'end_datetime',
        'location',
        'meeting_link',
        'notes',
        'color',
        'status',
        'is_unavailability',
        'id_users_provider',
        'id_users_customer',
        'id_services',
    ];

    public array $optional_appointment_fields = [
        //
    ];

    public array $allowed_unavailability_fields = [
        'id',
        'start_datetime',
        'end_datetime',
        'location',
        'notes',
        'is_unavailability',
        'id_users_provider',
    ];

    /**
     * Calendar constructor.
     */
    public function __construct()
    {
        parent::__construct();

        $this->load->model('appointments_model');
        $this->load->model('unavailabilities_model');
        $this->load->model('blocked_periods_model');
        $this->load->model('customers_model');
        $this->load->model('services_model');
        $this->load->model('providers_model');
        $this->load->model('roles_model');

        $this->load->library('accounts');
        $this->load->library('google_sync');
        $this->load->library('notifications');
        $this->load->library('synchronization');
        $this->load->library('timezones');
        $this->load->library('webhooks_client');
        $this->load->library('permissions');
        $this->load->library('jitsi_client');
    }

    /**
     * Render the calendar page and display the selected appointment.
     *
     * This method will call the "index" callback to handle the page rendering.
     *
     * @param string $appointment_hash Appointment hash.
     */
    public function reschedule(string $appointment_hash): void
    {
        $this->index($appointment_hash);
    }

    /**
     * Display the main backend page.
     *
     * This method displays the main backend page. All login permission can view this page which displays a calendar
     * with the events of the selected provider or service. If a user has more privileges he will see more menus at the
     * top of the page.
     *
     * @param string $appointment_hash Appointment hash.
     */
    public function index(string $appointment_hash = ''): void
    {
        method('get');

        // A bookmark opens the read-only list, never a maintenance action.
        $show_list = $appointment_hash === '' && request('view') === 'list';
        $chosen = filter_var(request('provider_id'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        $destination = $show_list
            ? 'calendar?view=list' . ($chosen ? '&provider_id=' . $chosen : '')
            : 'calendar' . ($appointment_hash !== '' ? '/index/' . $appointment_hash : '');
        session(['dest_url' => site_url($destination)]);
        $this->output->set_header('Cache-Control: no-store, private');

        $user_id = session('user_id');

        if (cannot('view', PRIV_APPOINTMENTS)) {
            if ($user_id) {
                abort(403, 'Forbidden');
            }

            redirect('login');

            return;
        }

        $role_slug = session('role_slug');

        $user = $this->users_model->find($user_id);

        $secretary_providers = [];

        if ($role_slug === DB_SLUG_SECRETARY) {
            $secretary = $this->secretaries_model->find(session('user_id'));

            $secretary_providers = $secretary['providers'];
        }

        $edit_appointment = null;

        if (!empty($appointment_hash)) {
            $occurrences = $this->appointments_model->get(['hash' => $appointment_hash]);

            if ($appointment_hash !== '' && !empty($occurrences)) {
                $candidate = $occurrences[0];
                $provider_id = (int) $candidate['id_users_provider'];

                // Only expose the appointment if the logged-in user is allowed to see this provider.
                $owns_appointment =
                    ($role_slug === DB_SLUG_PROVIDER && $provider_id === (int) $user_id) ||
                    ($role_slug === DB_SLUG_SECRETARY &&
                        $this->secretaries_model->is_provider_supported((int) $user_id, $provider_id)) ||
                    ($role_slug !== DB_SLUG_PROVIDER && $role_slug !== DB_SLUG_SECRETARY);

                if ($owns_appointment) {
                    $edit_appointment = $candidate;
                    $this->appointments_model->load($edit_appointment, ['customer']);
                }
            }
        }

        $privileges = $this->roles_model->get_permissions_by_slug($role_slug);

        $available_providers = $this->providers_model->get_available_providers();

        if ($role_slug === DB_SLUG_PROVIDER) {
            $available_providers = array_values(
                array_filter($available_providers, function ($available_provider) use ($user_id) {
                    return (int) $available_provider['id'] === (int) $user_id;
                }),
            );
        }

        if ($role_slug === DB_SLUG_SECRETARY) {
            $available_providers = array_values(
                array_filter($available_providers, function ($available_provider) use ($secretary_providers) {
                    return in_array($available_provider['id'], $secretary_providers);
                }),
            );
        }

        $available_services = $this->services_model->get_available_services();

        // Filter services to only include those that can be served by at least one available provider
        $provider_service_ids = [];
        foreach ($available_providers as $provider) {
            foreach ($provider['services'] as $service_id) {
                $provider_service_ids[$service_id] = true;
            }
        }

        $available_services = array_values(
            array_filter($available_services, function ($service) use ($provider_service_ids) {
                return isset($provider_service_ids[$service['id']]);
            }),
        );

        // Historical table preferences and bookmarks now open the standard calendar.
        $calendar_view = CALENDAR_VIEW_DEFAULT;

        $appointment_status_options = setting('appointment_status_options');

        $customers = $this->customers_model->get(null, 50, null, 'update_datetime DESC');

        if (setting('limit_customer_access') && $role_slug === DB_SLUG_PROVIDER) {
            // Only include the customers that the provider is supposed to see (they had past booking together)
            $CI = $this;

            $customers = array_values(
                array_filter($customers, function ($customer) use ($user_id, $CI) {
                    if (!$CI->permissions->has_customer_access($user_id, $customer['id'])) {
                        return false;
                    }

                    return true;
                }),
            );
        }

        $meetingModes=[];
        if (setting('owavi_mirotalk_enabled','0')==='1') {
            $modes=$this->db->select('name,value')->like('name','owavi_mirotalk_service_','after')->get('settings')->result_array();
            $modes=array_column($modes,'value','name');
            foreach ($available_services as $service) {
                $meetingModes[$service['id']]=$modes['owavi_mirotalk_service_'.$service['id']]??'onsite';
            }
        }
        script_vars([
            'miro_modes'=>$meetingModes,
            'user_id' => $user_id,
            'role_slug' => $role_slug,
            'date_format' => setting('date_format'),
            'time_format' => setting('time_format'),
            'first_weekday' => setting('first_weekday'),
            'company_working_plan' => setting('company_working_plan'),
            'timezones' => $this->timezones->to_array(),
            'privileges' => $privileges,
            'calendar_view' => $calendar_view,
            'available_providers' => filter_sensitive_users_data($available_providers),
            'available_services' => $available_services,
            'secretary_providers' => $secretary_providers,
            'edit_appointment' => $edit_appointment,
            'google_sync_feature' => filter_var(
                setting('google_sync_feature') ?: config('google_sync_feature'),
                FILTER_VALIDATE_BOOLEAN,
            ),
            'customers' => $customers,
            'default_language' => setting('default_language'),
            'default_timezone' => setting('default_timezone'),
        ]);

        html_vars([
            'page_title' => $show_list ? (config('language') === 'french' ? 'Liste des rendez-vous' : 'Appointment list') : lang('calendar'),
            'show_list' => $show_list,
            'active_menu' => PRIV_APPOINTMENTS,
            'list_providers' => array_map(static fn($p) => ['id'=>(int)$p['id'],'label'=>trim((string)($p['settings']['username']??'')) ?: $p['first_name']],
                array_filter($this->providers_model->get(), static fn($p) => can_manage_provider((int)$p['id']))),
            'user_display_name' => $this->accounts->get_user_display_name($user_id),
            'timezone' => session('timezone'),
            'timezones' => $this->timezones->to_array(),
            'grouped_timezones' => $this->timezones->to_grouped_array(),
            'privileges' => $privileges,
            'calendar_view' => $calendar_view,
            'available_providers' => filter_sensitive_users_data($available_providers),
            'available_services' => $available_services,
            'secretary_providers' => $secretary_providers,
            'appointment_status_options' => json_decode($appointment_status_options, true) ?? [],
            'require_first_name' => setting('require_first_name'),
            'require_last_name' => setting('require_last_name'),
            'require_email' => setting('require_email'),
            'require_phone_number' => setting('require_phone_number'),
            'require_address' => setting('require_address'),
            'require_city' => setting('require_city'),
            'require_zip_code' => setting('require_zip_code'),
            'require_notes' => setting('require_notes'),
        ]);

        $this->load->view('pages/calendar');
    }

    /** Preview and explicitly confirm a single saved EA appointment. Never accept a recipient address. */
    public function resend_confirmation(): void
    {
        if ($this->input->method() !== 'post') {
            $this->output->set_header('Allow: POST');
            json_response(['success'=>false,'error'=>'method'],405);
            return;
        }
        $this->output->set_header('Cache-Control: no-store, private');
        $input=$this->input->post(null,false);
        $id=filter_var($input['appointment_id']??null,FILTER_VALIDATE_INT);
        if (!$id || $id<1 || !session('user_id') || cannot('edit',PRIV_APPOINTMENTS) ||
            cannot('view',PRIV_APPOINTMENTS) ||
            !in_array(session('role_slug'),[DB_SLUG_ADMIN,DB_SLUG_PROVIDER,DB_SLUG_SECRETARY],true)) {
            json_response(['success'=>false,'error'=>'access'],403); return;
        }
        try {
            Caldav_journal::lock();
            try {
                $data=Appointment_delivery::handle($id,$input);
            } finally { Caldav_journal::unlock(); }
            json_response(['success'=>true]+$data);
        } catch (DomainException $e) {
            $code=$e->getMessage();
            if (!in_array($code,['access','stale','past','conflict','busy','invalid'],true)) $code='invalid';
            json_response(['success'=>false,'error'=>$code],$code==='access'?403:409);
        } catch (Throwable $e) {
            log_message('error','Confirmation check failed for '.$id.': '.get_class($e).' '.basename($e->getFile()).' L'.$e->getLine());
            json_response(['success'=>false,'error'=>'unknown'],422);
        }
    }

    /** List all EA appointments with no date horizon. Scope is checked on every request. */
    public function provider_agenda(): void
    {
        method('post');
        $this->output->set_header('Cache-Control: no-store, private');
        $id = filter_var(request('provider_id'), FILTER_VALIDATE_INT);
        if (!session('user_id') || cannot('view', PRIV_APPOINTMENTS) || !$id || $id < 1 ||
            !in_array(session('role_slug'),[DB_SLUG_ADMIN,DB_SLUG_PROVIDER,DB_SLUG_SECRETARY],true) ||
            !can_manage_provider($id)) {
            json_response(['success'=>false],403); return;
        }
        try {
            require_once APPPATH . 'libraries/Provider_agenda.php';
            $p = $this->providers_model->find($id);
            if ((int) $p['id_roles'] !== $this->providers_model->get_provider_role_id()) throw new InvalidArgumentException();
            $agenda = new Provider_agenda();
            $result = match ((string) request('action','list')) {
                'list' => $agenda->page($p,(string) request('period','all'),trim((string) request('search','')),(int) request('page',1)),
                'detail','edit' => $agenda->detail($p,(int) request('appointment_id'), request('action')==='edit'),
                default => throw new InvalidArgumentException(),
            };
            json_response(['success'=>true] + $result);
        } catch (Throwable $e) {
            log_message('error','Agenda check failed: '.get_class($e).' '.basename($e->getFile()).' L'.$e->getLine());
            json_response(['success'=>false],422);
        }
    }

    /**
     * Check whether the provider is already booked for the requested time period.
     *
     * The appointment modal uses this before saving, so that the conflict question comes before the notification
     * question and no changes are performed on the database.
     */
    public function check_provider_conflict(): void
    {
        try {
            method('post');

            check('provider_id', 'numeric');
            check('start_datetime', 'date');
            check('end_datetime', 'date');
            check('appointment_id', 'numeric|null');

            if (cannot('add', PRIV_APPOINTMENTS) && cannot('edit', PRIV_APPOINTMENTS)) {
                throw new RuntimeException('You do not have the required permissions for this task.');
            }

            $provider_id = (int) request('provider_id');

            $this->check_event_permissions($provider_id);

            $appointment_id = request('appointment_id');

            $has_conflict = $this->appointments_model->has_provider_conflict(
                $provider_id,
                request('start_datetime'),
                request('end_datetime'),
                !empty($appointment_id) ? (int) $appointment_id : null,
            );

            json_response([
                'success' => true,
                'conflict' => $has_conflict,
                'message' => $has_conflict ? lang('provider_has_conflicting_appointment') : '',
            ]);
        } catch (Throwable $e) {
            json_exception($e);
        }
    }

    /**
     * Save appointment changes that are made from the backend calendar page.
     */
    public function save_appointment(): void
    {
        try {
            method('post');

            check('customer_data', 'array|null');
            check('appointment_data', 'array');
            check('notify_users', 'bool|null');
            check('force_save', 'bool|null');

            $customer_data = request('customer_data');

            $appointment_data = request('appointment_data');

            $notify_users = filter_var(request('notify_users', true), FILTER_VALIDATE_BOOLEAN);

            $force_save = filter_var(request('force_save', false), FILTER_VALIDATE_BOOLEAN);

            authorize_event_write($appointment_data['id'] ?? null, $appointment_data['id_users_provider'] ?? null);

            // Save customer changes to the database.
            if ($customer_data) {
                $customer = $customer_data;

                $required_permissions = !empty($customer['id'])
                    ? can('edit', PRIV_CUSTOMERS)
                    : can('add', PRIV_CUSTOMERS);

                if (!$required_permissions) {
                    throw new RuntimeException('You do not have the required permissions for this task.');
                }

                $this->customers_model->only($customer, $this->allowed_customer_fields);

                $this->customers_model->optional($customer, $this->optional_customer_fields);

                // Reuse existing customers by email (same behavior as public booking).
                if (empty($customer['id']) && $this->customers_model->exists($customer)) {
                    $customer['id'] = $this->customers_model->find_record_id($customer);
                }

                if (
                    !empty($customer['id']) &&
                    !$this->permissions->has_customer_access((int) session('user_id'), (int) $customer['id'])
                ) {
                    abort(403, 'Forbidden');
                }

                $is_new_customer = empty($customer['id']);

                $customer['id'] = $this->customers_model->save($customer);
            }

            // Save appointment changes to the database.
            $manage_mode = !empty($appointment_data['id']);

            if ($appointment_data) {
                $appointment = $appointment_data;

                $required_permissions = !empty($appointment['id'])
                    ? can('edit', PRIV_APPOINTMENTS)
                    : can('add', PRIV_APPOINTMENTS);

                if (!$required_permissions) {
                    throw new RuntimeException('You do not have the required permissions for this task.');
                }

                // If the appointment does not contain the customer record id, then it means that is going to be inserted.

                if (!isset($appointment['id_users_customer'])) {
                    $appointment['id_users_customer'] = $customer['id'] ?? $customer_data['id'];
                }

                // A customer that was just created has no appointments yet, any other one must be accessible.
                $is_created_customer =
                    !empty($is_new_customer) && (int) $appointment['id_users_customer'] === (int) $customer['id'];

                if (
                    !$is_created_customer &&
                    !empty($appointment['id_users_customer']) &&
                    !$this->permissions->has_customer_access(
                        (int) session('user_id'),
                        (int) $appointment['id_users_customer'],
                    )
                ) {
                    abort(403, 'Forbidden');
                }

                Caldav_journal::lock();
                try {
                    // Check if the provider has a conflicting appointment at the selected time
                    $exclude_appointment_id = !empty($appointment['id']) ? (int) $appointment['id'] : null;

                    $has_conflict = $this->appointments_model->has_provider_conflict(
                        (int) $appointment['id_users_provider'],
                        $appointment['start_datetime'],
                        $appointment['end_datetime'],
                        $exclude_appointment_id,
                    );

                    $slot_provider = $this->providers_model->find((int) $appointment['id_users_provider']);
                    $external_conflict = Caldav_journal::blocksBooking($slot_provider, $appointment);
                    if ($external_conflict || ($has_conflict && !$force_save)) {
                        json_response([
                            'success' => false,
                            'conflict' => true,
                            'message' => lang('provider_has_conflicting_appointment'),
                        ]);
                        return;
                    }

                    if ($manage_mode && !empty($appointment['id'])) {
                        $this->synchronization->remove_appointment_on_provider_change(
                            $appointment['id'],
                            $appointment['id_users_provider'],
                        );
                    }

                    if (empty($appointment['meeting_link'])) {
                        $mode=Mirotalk_booking::mode((int)$appointment['id_services']);
                        if ($mode==='video' || ($mode==='choice' && ($appointment['request_miro']??'')==='1')) {
                            $base=Mirotalk_booking::base(setting('owavi_mirotalk_base',Mirotalk_booking::DEFAULT_URL));
                            $previous=$manage_mode ? $this->appointments_model->find((int)$appointment['id']) : [];
                            $old=(string)($previous['meeting_link']??'');
                            $appointment['meeting_link']=Mirotalk_booking::isRoom($old,$base)?$old:Mirotalk_booking::room($base);
                        } elseif (setting('owavi_mirotalk_enabled','0')!=='1' && setting('jitsi_enabled')==='1') {
                            $appointment['meeting_link']=$this->jitsi_client->generate_link();
                        }
                    }
                    unset($appointment['request_miro']);

                    $this->appointments_model->only($appointment, $this->allowed_appointment_fields);

                    $this->appointments_model->optional($appointment, $this->optional_appointment_fields);

                    $appointment['id'] = $notify_users ? Appointment_notification_outbox::withIntent('save', $manage_mode, '',
                        fn() => $this->appointments_model->save($appointment)) : $this->appointments_model->save($appointment);
                } finally {
                    Caldav_journal::unlock();
                }
            }

            if (empty($appointment['id'])) {
                throw new RuntimeException('The appointment ID is not available.');
            }

            $appointment = $this->appointments_model->find($appointment['id']);
            $provider = $this->providers_model->find($appointment['id_users_provider']);
            $customer = $this->customers_model->find($appointment['id_users_customer']);
            $service = $this->services_model->find($appointment['id_services']);

            $company_color = setting('company_color');

            $settings = [
                'company_name' => setting('company_name'),
                'company_link' => setting('company_link'),
                'company_email' => setting('company_email'),
                'company_color' =>
                    !empty($company_color) && $company_color != DEFAULT_COMPANY_COLOR ? $company_color : null,
                'date_format' => setting('date_format'),
                'time_format' => setting('time_format'),
            ];

            $this->synchronization->sync_appointment_saved($appointment, $service, $provider, $customer, $settings);

            if ($notify_users) {
                $this->notifications->notify_appointment_saved(
                    $appointment,
                    $service,
                    $provider,
                    $customer,
                    $settings,
                    $manage_mode,
                );
            }

            $this->webhooks_client->trigger(WEBHOOK_APPOINTMENT_SAVE, $appointment);

            json_response([
                'success' => true,
            ]);
        } catch (Throwable $e) {
            json_exception($e);
        }
    }

    private function check_event_permissions(int $provider_id): void
    {
        if (!can_manage_provider($provider_id)) {
            abort(403);
        }
    }

    /**
     * Delete appointment from the database.
     *
     * This method deletes an existing appointment from the database. Once this action is finished it cannot be undone.
     * Notification emails are send to both provider and customer and the delete action is executed to the Google
     * Calendar account of the provider, if the "google_sync" setting is enabled.
     */
    public function delete_appointment(): void
    {
        try {
            method('post');

            if (cannot('delete', 'appointments')) {
                throw new RuntimeException('You do not have the required permissions for this task.');
            }

            check('appointment_id', 'numeric');
            check('cancellation_reason', 'string|null');
            check('notify_users', 'bool|null');

            $appointment_id = request('appointment_id');
            $cancellation_reason = (string) request('cancellation_reason');
            $notify_users = filter_var(request('notify_users', true), FILTER_VALIDATE_BOOLEAN);

            if (empty($appointment_id)) {
                throw new InvalidArgumentException('No appointment id provided.');
            }

            // Store appointment data for later use in this method.
            $appointment = $this->appointments_model->find($appointment_id);

            $this->check_event_permissions((int) $appointment['id_users_provider']);
            authorize_event_write((int) $appointment_id, null);

            $provider = $this->providers_model->find($appointment['id_users_provider']);
            $customer = $this->customers_model->find($appointment['id_users_customer']);
            $service = $this->services_model->find($appointment['id_services']);

            $company_color = setting('company_color');

            $settings = [
                'company_name' => setting('company_name'),
                'company_email' => setting('company_email'),
                'company_link' => setting('company_link'),
                'company_color' =>
                    !empty($company_color) && $company_color != DEFAULT_COMPANY_COLOR ? $company_color : null,
                'date_format' => setting('date_format'),
                'time_format' => setting('time_format'),
            ];

            // Delete appointment record from the database.
            if ($notify_users) {
                Appointment_notification_outbox::withIntent('delete', true, $cancellation_reason,
                    fn() => $this->appointments_model->delete($appointment_id));
            } else {
                $this->appointments_model->delete($appointment_id);
            }

            if ($notify_users) {
                $this->notifications->notify_appointment_deleted(
                    $appointment,
                    $service,
                    $provider,
                    $customer,
                    $settings,
                    $cancellation_reason,
                );
            }

            $this->synchronization->sync_appointment_deleted($appointment, $provider);

            $this->webhooks_client->trigger(WEBHOOK_APPOINTMENT_DELETE, $appointment);

            json_response([
                'success' => true,
            ]);
        } catch (Throwable $e) {
            json_exception($e);
        }
    }

    /**
     * Insert of update unavailability to database.
     */
    public function save_unavailability(): void
    {
        try {
            method('post');

            check('unavailability', 'array');

            // Check privileges
            $unavailability = request('unavailability');

            $required_permissions = !isset($unavailability['id'])
                ? can('add', PRIV_APPOINTMENTS)
                : can('edit', PRIV_APPOINTMENTS);

            if (!$required_permissions) {
                throw new RuntimeException('You do not have the required permissions for this task.');
            }

            $provider_id = (int) $unavailability['id_users_provider'];

            authorize_event_write($unavailability['id'] ?? null, $provider_id);

            $this->unavailabilities_model->only($unavailability, $this->allowed_unavailability_fields);

            $provider = $this->providers_model->find($provider_id);

            // Blocking out time that already contains a customer appointment needs a confirmation, as the operator
            // has to contact the customer about it.
            $force_save = filter_var(request('force_save'), FILTER_VALIDATE_BOOLEAN);

            $has_conflict = $this->appointments_model->has_provider_conflict(
                $provider_id,
                $unavailability['start_datetime'],
                $unavailability['end_datetime'],
                !empty($unavailability['id']) ? (int) $unavailability['id'] : null,
                true,
            );

            if ($has_conflict && !$force_save) {
                json_response([
                    'success' => false,
                    'conflict' => true,
                    'message' => lang('provider_has_conflicting_appointment'),
                ]);

                return;
            }

            $unavailability_id = $this->unavailabilities_model->save($unavailability);

            $unavailability = $this->unavailabilities_model->find($unavailability_id);

            $this->synchronization->sync_unavailability_saved($unavailability, $provider);

            $this->webhooks_client->trigger(WEBHOOK_UNAVAILABILITY_SAVE, $unavailability);

            json_response([
                'success' => true,
                'warnings' => $warnings ?? [],
            ]);
        } catch (Throwable $e) {
            json_exception($e);
        }
    }

    /**
     * Delete an unavailability from database.
     */
    public function delete_unavailability(): void
    {
        method('post');
        try {
            if (cannot('delete', PRIV_APPOINTMENTS)) {
                throw new RuntimeException('You do not have the required permissions for this task.');
            }

            check('unavailability_id', 'numeric');

            $unavailability_id = request('unavailability_id');

            $unavailability = $this->unavailabilities_model->find($unavailability_id);

            $this->check_event_permissions((int) $unavailability['id_users_provider']);

            $provider = $this->providers_model->find($unavailability['id_users_provider']);

            $this->unavailabilities_model->delete($unavailability_id);

            $this->synchronization->sync_unavailability_deleted($unavailability, $provider);

            $this->webhooks_client->trigger(WEBHOOK_UNAVAILABILITY_DELETE, $unavailability);

            json_response([
                'success' => true,
            ]);
        } catch (Throwable $e) {
            json_exception($e);
        }
    }

    /**
     * Insert or update working plan exceptions to database.
     */
    public function save_working_plan_exception(): void
    {
        try {
            method('post');

            if (cannot('edit', PRIV_USERS)) {
                throw new RuntimeException('You do not have the required permissions for this task.');
            }

            check('working_plan_exception', 'array');
            check('provider_id', 'numeric');

            $working_plan_exception = request('working_plan_exception');

            $provider_id = request('provider_id');

            $this->check_event_permissions((int) $provider_id);

            $exception_id = $this->providers_model->save_working_plan_exception($provider_id, $working_plan_exception);

            json_response([
                'success' => true,
                'id' => $exception_id,
            ]);
        } catch (Throwable $e) {
            json_exception($e);
        }
    }

    /**
     * Delete a working plan exception from database.
     */
    public function delete_working_plan_exception(): void
    {
        try {
            method('post');

            if (cannot('edit', PRIV_USERS)) {
                throw new RuntimeException('You do not have the required permissions for this task.');
            }

            check('exception_id', 'numeric');
            check('provider_id', 'numeric');

            $exception_id = request('exception_id');

            $this->load->model('working_plan_exceptions_model');

            $working_plan_exception = $this->working_plan_exceptions_model->find($exception_id);

            $this->check_event_permissions((int) $working_plan_exception['id_users_provider']);

            $this->working_plan_exceptions_model->delete($exception_id);

            json_response([
                'success' => true,
            ]);
        } catch (Throwable $e) {
            json_exception($e);
        }
    }

    /**
     * Get Calendar Events
     *
     * This method will return all the calendar events within a specified period.
     */
    public function get_calendar_appointments_for_table_view(): void
    {
        try {
            method('post');

            $required_permissions = can('view', PRIV_APPOINTMENTS);

            if (!$required_permissions) {
                throw new RuntimeException('You do not have the required permissions for this task.');
            }

            check('start_date', 'date');
            check('end_date', 'date');

            $start_date = request('start_date') . ' 00:00:00';

            $end_date = request('end_date') . ' 23:59:59';

            $response = [
                'appointments' => $this->appointments_model->get([
                    'start_datetime >=' => $start_date,
                    'end_datetime <=' => $end_date,
                ]),
                'unavailabilities' => $this->unavailabilities_model->get([
                    'start_datetime >=' => $start_date,
                    'end_datetime <=' => $end_date,
                ]),
            ];

            foreach ($response['appointments'] as &$appointment) {
                $appointment['provider'] = filter_sensitive_user_data(
                    $this->providers_model->find($appointment['id_users_provider']),
                );
                $appointment['service'] = $this->services_model->find($appointment['id_services']);
                $appointment['customer'] = $this->customers_model->find($appointment['id_users_customer']);
            }

            unset($appointment);

            $user_id = session('user_id');

            $role_slug = session('role_slug');

            // If the current user is a provider he must only see his own appointments.
            if ($role_slug === DB_SLUG_PROVIDER) {
                foreach ($response['appointments'] as $index => $appointment) {
                    if ((int) $appointment['id_users_provider'] !== (int) $user_id) {
                        unset($response['appointments'][$index]);
                    }
                }

                $response['appointments'] = array_values($response['appointments']);

                foreach ($response['unavailabilities'] as $index => $unavailability) {
                    if ((int) $unavailability['id_users_provider'] !== (int) $user_id) {
                        unset($response['unavailabilities'][$index]);
                    }
                }

                $response['unavailabilities'] = array_values($response['unavailabilities']);
            }

            // If the current user is a secretary he must only see the appointments of his providers.
            if ($role_slug === DB_SLUG_SECRETARY) {
                $providers = $this->secretaries_model->find($user_id)['providers'];

                foreach ($response['appointments'] as $index => $appointment) {
                    if (!in_array((int) $appointment['id_users_provider'], $providers)) {
                        unset($response['appointments'][$index]);
                    }
                }

                $response['appointments'] = array_values($response['appointments']);

                foreach ($response['unavailabilities'] as $index => $unavailability) {
                    if (!in_array((int) $unavailability['id_users_provider'], $providers)) {
                        unset($response['unavailabilities'][$index]);
                    }
                }

                $response['unavailabilities'] = array_values($response['unavailabilities']);
            }

            foreach ($response['unavailabilities'] as &$unavailability) {
                $unavailability['provider'] = filter_sensitive_user_data(
                    $this->providers_model->find($unavailability['id_users_provider']),
                );
            }

            unset($unavailability);

            // Add blocked periods to the response.
            $start_date = request('start_date');
            $end_date = request('end_date');
            $response['blocked_periods'] = $this->blocked_periods_model->get_for_period($start_date, $end_date);
            $response['unavailabilities'] = Calendar_privacy::maskRows($response['unavailabilities']);
            $this->output->set_header('Cache-Control: no-store');

            json_response($response);
        } catch (Throwable $e) {
            json_exception($e);
        }
    }

    /**
     * Get the registered appointments for the given date period and record.
     *
     * This method returns the database appointments and unavailability periods for the user selected date period and
     * record type (provider or service).
     */
    public function get_calendar_appointments(): void
    {
        try {
            method('post');

            if (cannot('view', PRIV_APPOINTMENTS)) {
                throw new RuntimeException('You do not have the required permissions for this task.');
            }

            check('record_id', 'string|numeric|null');
            check('filter_type', 'string|null');
            check('start_date', 'date');
            check('end_date', 'date');

            $record_id = request('record_id');

            $is_all = request('record_id') === FILTER_TYPE_ALL;

            $filter_type = request('filter_type');

            if (!$filter_type && !$is_all) {
                json_response([
                    'appointments' => [],
                    'unavailabilities' => [],
                ]);

                return;
            }

            // Validate filter_type to prevent SQL injection via column name
            $allowed_filter_types = [FILTER_TYPE_PROVIDER, FILTER_TYPE_SERVICE, FILTER_TYPE_ALL];
            if ($filter_type && !in_array($filter_type, $allowed_filter_types, true)) {
                throw new InvalidArgumentException('Invalid filter type provided.');
            }

            // Determine which column to filter by
            if ($filter_type == FILTER_TYPE_PROVIDER) {
                $where_id = 'id_users_provider';
            } elseif ($filter_type === FILTER_TYPE_SERVICE) {
                $where_id = 'id_services';
            } else {
                $where_id = 'id_users_provider'; // Default for FILTER_TYPE_ALL
            }

            // Validate record_id is numeric when not "all"
            if (!$is_all && !is_numeric($record_id)) {
                throw new InvalidArgumentException('Invalid record ID provided.');
            }

            // Get appointments using query builder for safety
            $start_date = request('start_date');
            $end_date = date('Y-m-d', strtotime(request('end_date') . ' +1 day'));

            // Build query using CodeIgniter's query builder for SQL injection protection
            $this->db->select('*');
            $this->db->from('appointments');

            if (!$is_all) {
                $this->db->where($where_id, $record_id);
            }

            $this->db->group_start();
            $this->db->group_start();
            $this->db->where('start_datetime >', $start_date);
            $this->db->where('start_datetime <', $end_date);
            $this->db->group_end();
            $this->db->or_group_start();
            $this->db->where('end_datetime >', $start_date);
            $this->db->where('end_datetime <', $end_date);
            $this->db->group_end();
            $this->db->or_group_start();
            $this->db->where('start_datetime <=', $start_date);
            $this->db->where('end_datetime >=', $end_date);
            $this->db->group_end();
            $this->db->group_end();

            $this->db->where('is_unavailability', 0);

            $response['appointments'] = $this->db->get()->result_array();

            foreach ($response['appointments'] as &$appointment) {
                $appointment['provider'] = filter_sensitive_user_data(
                    $this->providers_model->find($appointment['id_users_provider']),
                );
                $appointment['service'] = $this->services_model->find($appointment['id_services']);
                $appointment['customer'] = $this->customers_model->find($appointment['id_users_customer']);
            }

            unset($appointment);

            // Get unavailability periods (only for provider).
            $response['unavailabilities'] = [];

            if ($filter_type == FILTER_TYPE_PROVIDER || $is_all) {
                // Build query using CodeIgniter's query builder for SQL injection protection
                $this->db->select('*');
                $this->db->from('appointments');

                if (!$is_all) {
                    $this->db->where($where_id, $record_id);
                }

                $this->db->group_start();
                $this->db->group_start();
                $this->db->where('start_datetime >', $start_date);
                $this->db->where('start_datetime <', $end_date);
                $this->db->group_end();
                $this->db->or_group_start();
                $this->db->where('end_datetime >', $start_date);
                $this->db->where('end_datetime <', $end_date);
                $this->db->group_end();
                $this->db->or_group_start();
                $this->db->where('start_datetime <=', $start_date);
                $this->db->where('end_datetime >=', $end_date);
                $this->db->group_end();
                $this->db->group_end();

                $this->db->where('is_unavailability', 1);

                $response['unavailabilities'] = $this->db->get()->result_array();
            }

            $user_id = session('user_id');

            $role_slug = session('role_slug');

            // If the current user is a provider he must only see his own appointments.
            if ($role_slug === DB_SLUG_PROVIDER) {
                foreach ($response['appointments'] as $index => $appointment) {
                    if ((int) $appointment['id_users_provider'] !== (int) $user_id) {
                        unset($response['appointments'][$index]);
                    }
                }

                $response['appointments'] = array_values($response['appointments']);

                foreach ($response['unavailabilities'] as $index => $unavailability) {
                    if ((int) $unavailability['id_users_provider'] !== (int) $user_id) {
                        unset($response['unavailabilities'][$index]);
                    }
                }

                unset($unavailability);

                $response['unavailabilities'] = array_values($response['unavailabilities']);
            }

            // If the current user is a secretary he must only see the appointments of his providers.
            if ($role_slug === DB_SLUG_SECRETARY) {
                $providers = $this->secretaries_model->find($user_id)['providers'];

                foreach ($response['appointments'] as $index => $appointment) {
                    if (!in_array((int) $appointment['id_users_provider'], $providers)) {
                        unset($response['appointments'][$index]);
                    }
                }

                $response['appointments'] = array_values($response['appointments']);

                foreach ($response['unavailabilities'] as $index => $unavailability) {
                    if (!in_array((int) $unavailability['id_users_provider'], $providers)) {
                        unset($response['unavailabilities'][$index]);
                    }
                }

                $response['unavailabilities'] = array_values($response['unavailabilities']);
            }

            foreach ($response['unavailabilities'] as &$unavailability) {
                $unavailability['provider'] = filter_sensitive_user_data(
                    $this->providers_model->find($unavailability['id_users_provider']),
                );
            }

            unset($unavailability);

            // Add blocked periods to the response.
            $start_date = request('start_date');
            $end_date = request('end_date');
            $response['blocked_periods'] = $this->blocked_periods_model->get_for_period($start_date, $end_date);

            // Scope the display sources independently of the appointment query.
            $providers = array_values(array_filter($this->providers_model->get_available_providers(),
                function ($provider) use ($is_all, $filter_type, $record_id) {
                    if (!can_manage_provider((int) $provider['id'])) return false;
                    if ($is_all) return true;
                    if ($filter_type === FILTER_TYPE_PROVIDER) return (int) $provider['id'] === (int) $record_id;
                    return in_array((int) $record_id, array_map('intval', $provider['services'] ?? []), true);
                }));
            // The input uses an inclusive end date. The overlay uses half-open bounds.
            $response = Calendar_layers::decorate($response, $providers, $start_date,
                date('Y-m-d', strtotime($end_date . ' +1 day')));
            $this->output->set_header('Cache-Control: no-store');
            json_response($response);
        } catch (Throwable $e) {
            json_exception($e);
        }
    }
}
