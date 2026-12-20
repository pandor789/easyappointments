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

use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Jsvrcek\ICS\Exception\CalendarEventException;

require_once APPPATH . 'libraries/Calendar_sync_policy.php';

/**
 * Caldav controller.
 *
 * Handles the Caldav Calendar synchronization related operations.
 *
 * @package Controllers
 */
class Caldav extends EA_Controller
{
    /**
     * Caldav constructor.
     */
    public function __construct()
    {
        parent::__construct();

        $this->load->library('caldav_sync');

        $this->load->model('appointments_model');
        $this->load->model('unavailabilities_model');
        $this->load->model('providers_model');
    }

    /**
     * Connect to the target CalDAV server
     *
     * @return void
     */
    public function connect_to_server(): void
    {
        try {
            method('post');

            check('provider_id', 'numeric');
            check('caldav_url', 'string');
            check('caldav_username', 'string');
            check('caldav_password', 'string');
            check('allow_private_host', 'bool|null');

            $provider_id = request('provider_id');

            if (cannot('edit', PRIV_USERS) && !is_current_provider($provider_id)) {
                throw new RuntimeException('You do not have the required permissions for this task.');
            }

            $caldav_url = request('caldav_url');
            $caldav_username = request('caldav_username');
            $caldav_password = request('caldav_password');

            $provider = $this->providers_model->find($provider_id);

            // The administrator confirmed the host of a server that sits on a private network, so allow it for this
            // request, otherwise the private address check rejects it again before the connection can be tested.
            if (filter_var(request('allow_private_host'), FILTER_VALIDATE_BOOLEAN)) {
                if (cannot('edit', PRIV_SYSTEM_SETTINGS)) {
                    throw new RuntimeException('You do not have the required permissions for this task.');
                }

                $this->caldav_sync->allow_host($caldav_url);
            }

            $this->caldav_sync->test_connection($caldav_url, $caldav_username, $caldav_password);

            // Store the confirmed host only now, so that a failed attempt does not leave it allowed for good.
            $this->caldav_sync->persist_allowed_host();

            $provider['settings']['caldav_sync'] = true;
            $provider['settings']['caldav_url'] = $caldav_url;
            $provider['settings']['caldav_username'] = $caldav_username;
            $provider['settings']['caldav_password'] = $caldav_password;

            $this->providers_model->save($provider);

            json_response([
                'success' => true,
            ]);
        } catch (GuzzleException | InvalidArgumentException $e) {
            log_message('error', 'CalDAV - Connection test failed: ' . $e->getMessage());

            $message = lang('calendar_sync_failed');

            if ($e instanceof RequestException && $e->hasResponse() && $e->getResponse()->getStatusCode() === 401) {
                $message = lang('invalid_credentials_provided');
            } elseif ($e instanceof InvalidArgumentException) {
                $message = $e->getMessage(); // E.g. invalid URL or non-calendar URL provided.
            }

            // Offer to allow a host that only failed the private address check, but only to the users who are
            // allowed to change the setting that holds the allowed connection URLs.
            $blocked_host = can('edit', PRIV_SYSTEM_SETTINGS)
                ? $this->caldav_sync->get_blocked_host($caldav_url)
                : null;

            json_response([
                'success' => false,
                'message' => $message,
                'blocked_host' => $blocked_host,
            ]);
        } catch (Throwable $e) {
            json_exception($e);
        }
    }

    /**
     * Sync the provider events with the remote CalDAV calendar.
     *
     * @param string $provider_id Provider ID (String because this is used with HTTP and CLI)
     *
     * @return void
     *
     * @throws CalendarEventException
     * @throws Exception
     * @throws Throwable
     */
    public static function sync(string $provider_id): void
    {
        try {
            /** @var EA_Controller $CI */
            $CI = get_instance();

            $CI->load->library('caldav_sync');

            // Load the libraries as this method is called statically from the CLI command

            $CI->load->model('appointments_model');
            $CI->load->model('unavailabilities_model');
            $CI->load->model('providers_model');
            $CI->load->model('services_model');
            $CI->load->model('customers_model');
            $CI->load->model('settings_model');

            $user_id = session('user_id');

            if (!$user_id && !is_cli()) {
                return;
            }

            if (empty($provider_id)) {
                throw new InvalidArgumentException('No provider ID provided.');
            }

            if (!is_cli() && !can_manage_provider((int) $provider_id)) {
                json_response(['success' => false, 'message' => 'Forbidden'], 403);
                return;
            }

            $provider = $CI->providers_model->find($provider_id);

            // Check whether the selected provider has the CalDAV Sync enabled.

            if (!$provider['settings']['caldav_sync']) {
                return; // The selected provider does not have the CalDAV Sync enabled.
            }

            // Fetch provider's appointments that belong to the sync time period.

            $sync_past_days = $provider['settings']['sync_past_days'];

            $sync_future_days = $provider['settings']['sync_future_days'];

            $timezone = new DateTimeZone($provider['timezone']);
            $start_date_time_object = new DateTime('-' . $sync_past_days . ' days', $timezone);
            $start_date_time_object->setTime(0, 0);
            $start_date_time = $start_date_time_object->format('Y-m-d H:i:s');

            $end_date_time_object = new DateTime('+' . $sync_future_days . ' days', $timezone);
            $end_date_time_object->modify('+1 day')->setTime(0, 0); // Exclusive end.
            $end_date_time = $end_date_time_object->format('Y-m-d H:i:s');

            $where = [
                'start_datetime <' => $end_date_time,
                'end_datetime >' => $start_date_time,
                'id_users_provider' => $provider['id'],
            ];

            $appointments = $CI->appointments_model->get($where);

            $unavailabilities = $CI->unavailabilities_model->get($where);

            $local_events = [...$appointments, ...$unavailabilities];

            // Validate the entire remote snapshot before modifying either calendar. A missing
            // collection, malformed resource or failed REPORT must not erase availability data.
            $caldav_events = $CI->caldav_sync->get_sync_events($provider, $start_date_time, $end_date_time);
            $review_count = 0;
            $legacy_recurring_ids = [];
            $ignore_remote_ids = [];

            // Sync each appointment with CalDAV Calendar by following the project's sync protocol (see documentation).

            foreach ($local_events as $local_event) {
                if (str_contains((string) $local_event['id_caldav_calendar'], '-RECURRENCE-')) {
                    continue;
                }

                if (!$local_event['is_unavailability']) {
                    $service = $CI->services_model->find($local_event['id_services']);
                    $customer = $CI->customers_model->find($local_event['id_users_customer']);
                    $events_model = $CI->appointments_model;
                } else {
                    $service = null;
                    $customer = null;
                    $events_model = $CI->unavailabilities_model;
                }

                if (!$local_event['id_caldav_calendar']) {
                    if (!$local_event['is_unavailability']) {
                        $caldav_event_id = $CI->caldav_sync->save_appointment(
                            $local_event,
                            $service,
                            $provider,
                            $customer,
                        );
                    } else {
                        $caldav_event_id = $CI->caldav_sync->save_unavailability($local_event, $provider);
                    }

                    $local_event['id_caldav_calendar'] = $caldav_event_id;

                    $events_model->save($local_event); // Save the CalDAV Calendar ID.

                    continue;
                }

                // Appointment is synced with CalDAV Calendar.

                $caldav_event = $CI->caldav_sync->get_event($provider, $local_event['id_caldav_calendar']);

                $action = Calendar_sync_policy::remote_availability_action(
                    (bool) $local_event['is_unavailability'],
                    $caldav_event,
                );

                if ($action === Calendar_sync_policy::REVIEW) {
                    // A client appointment is a business record: do not silently cancel it.
                    $review_count++;
                    log_message(
                        'error',
                        'CalDAV sync: remote cancellation or removal requires review for appointment ID ' .
                            $local_event['id'],
                    );
                    continue;
                }

                if ($action === Calendar_sync_policy::REMOVE_BUSY) {
                    // Only a confirmed cancellation, deletion or free flag may release a blocked period.
                    $events_model->delete($local_event['id']);
                    $ignore_remote_ids[(string) $local_event['id_caldav_calendar']] = true;
                    continue;
                }

                if (str_contains($caldav_event['id'], '-RECURRENCE-')) {
                    // Older versions could import the first occurrence with its bare UID.
                    // Replace that projection only inside the successful snapshot transaction.
                    if ($local_event['is_unavailability']) {
                        $legacy_recurring_ids[] = (int) $local_event['id'];
                    } else {
                        $review_count++;
                        log_message('error', 'CalDAV sync: recurring client appointment requires manual review.');
                    }
                    continue;
                }

                // Both values are already expressed in the provider time zone. Avoid converting
                // them through the server time zone and losing offsets around daylight saving time.
                $calendar_notes = $caldav_event['description'];
                if (!str_starts_with((string) $local_event['id_caldav_calendar'], 'ea-')) {
                    $calendar_notes = trim($caldav_event['summary'] . ' ' . $calendar_notes);
                }

                $time_changed =
                    $local_event['start_datetime'] !== $caldav_event['start_datetime'] ||
                    $local_event['end_datetime'] !== $caldav_event['end_datetime'];

                if (
                    $time_changed &&
                    !$local_event['is_unavailability'] &&
                    $CI->appointments_model->has_provider_conflict(
                        (int) $provider['id'],
                        $caldav_event['start_datetime'],
                        $caldav_event['end_datetime'],
                        (int) $local_event['id'],
                    )
                ) {
                    $review_count++;
                    log_message(
                        'error',
                        'CalDAV sync: conflicting remote time change requires review for appointment ID ' .
                            $local_event['id'],
                    );
                    continue;
                }

                if ($time_changed || ($local_event['is_unavailability'] && $local_event['notes'] !== $calendar_notes)) {
                    $local_event['start_datetime'] = $caldav_event['start_datetime'];
                    $local_event['end_datetime'] = $caldav_event['end_datetime'];

                    if ($local_event['is_unavailability']) {
                        $local_event['notes'] = $calendar_notes;
                        $local_event['location'] = $caldav_event['location'];
                    }

                    // Validation and database failures now propagate rather than triggering deletion.
                    $events_model->save($local_event);
                }
            }

            // The recurring projection is replaced atomically. If one import fails,
            // roll back the purge and all imports so that stale availability is retained.
            if (!$CI->db->trans_begin()) {
                throw new RuntimeException('Could not start the CalDAV import transaction.');
            }

            try {
                $CI->appointments_model->delete_caldav_recurring_events(
                    $start_date_time,
                    $end_date_time,
                    $provider['id'],
                );

                foreach ($legacy_recurring_ids as $legacy_id) {
                    $CI->unavailabilities_model->delete($legacy_id);
                }

                foreach ($caldav_events as $caldav_event) {
                    if (
                        isset($ignore_remote_ids[$caldav_event['id']]) ||
                        $caldav_event['status'] === 'CANCELLED' ||
                        strcasecmp($caldav_event['transparency'] ?? 'OPAQUE', 'TRANSPARENT') === 0 ||
                        $caldav_event['start_datetime'] === $caldav_event['end_datetime']
                    ) {
                        continue;
                    }

                    $identity = [
                        'id_caldav_calendar' => $caldav_event['id'],
                        'id_users_provider' => $provider['id'],
                    ];

                    if (
                        $CI->appointments_model->get($identity) ||
                        $CI->unavailabilities_model->get($identity)
                    ) {
                        continue;
                    }

                    $notes = trim($caldav_event['summary'] . ' ' . $caldav_event['description']);

                    $matching_unavailability = $CI->unavailabilities_model
                        ->query()
                        ->where([
                            'start_datetime' => $caldav_event['start_datetime'],
                            'end_datetime' => $caldav_event['end_datetime'],
                            'notes' => $notes,
                            'id_users_provider' => $provider_id,
                            'is_unavailability' => true,
                        ])
                        ->where('id_caldav_calendar IS NULL', null, false)
                        ->get()
                        ->row_array();

                    if ($matching_unavailability) {
                        $matching_unavailability['id_caldav_calendar'] = $caldav_event['id'];
                        $CI->unavailabilities_model->save($matching_unavailability);
                        continue;
                    }

                    $CI->unavailabilities_model->save([
                        'start_datetime' => $caldav_event['start_datetime'],
                        'end_datetime' => $caldav_event['end_datetime'],
                        'location' => $caldav_event['location'],
                        'notes' => $notes,
                        'id_users_provider' => $provider_id,
                        'id_caldav_calendar' => $caldav_event['id'],
                    ]);
                }

                if (!$CI->db->trans_status() || !$CI->db->trans_commit()) {
                    throw new RuntimeException('Could not commit the CalDAV import.');
                }
            } catch (Throwable $e) {
                $CI->db->trans_rollback();
                throw $e;
            }

            if ($review_count > 0) {
                json_response([
                    'success' => false,
                    'message' => 'CalDAV Sync: ' . $review_count .
                        ' appointment(s) require manual review; local client appointments were preserved.',
                ], 409);
                return;
            }

            json_response([
                'success' => true,
            ]);
        } catch (GuzzleException $e) {
            $status_code = 0;
            $body = '';

            if ($e instanceof RequestException && $e->hasResponse()) {
                $status_code = $e->getResponse()->getStatusCode();
                $body = (string) $e->getResponse()->getBody();
            }

            log_message(
                'error',
                'CalDAV - Sync failed (provider ID "' .
                    $provider_id .
                    '"): HTTP ' .
                    $status_code .
                    ' - ' .
                    $e->getMessage() .
                    ($body ? ' Body: ' . $body : ''),
            );

            $message = $status_code === 401 ? lang('invalid_credentials_provided') : $e->getMessage();

            json_response(
                [
                    'success' => false,
                    'message' => 'CalDAV Sync: ' . $message,
                ],
                $status_code === 401 ? 401 : 500,
            );
        } catch (InvalidArgumentException $e) {
            log_message(
                'error',
                'CalDAV - Sync failed on the connection settings (provider ID "' .
                    $provider_id .
                    '"): ' .
                    $e->getMessage(),
            );

            // Keep the exception type, so that json_exception() answers with a "bad request" and the calendar page
            // can tell a connection setting that needs fixing apart from a server that is merely unreachable.
            json_exception(new InvalidArgumentException('CalDAV Sync: ' . $e->getMessage(), $e->getCode(), $e));
        } catch (Throwable $e) {
            log_message(
                'error',
                'CalDAV - Sync completed with an error (provider ID "' . $provider_id . '"): ' . $e->getMessage(),
            );

            // Re-wrap so json_exception() prefixes the user-visible message with the
            // "CalDAV Sync" label (untranslated, so the user knows the failure comes
            // from the calendar synchronization and not from Easy!Appointments itself).
            json_exception(new RuntimeException('CalDAV Sync: ' . $e->getMessage(), $e->getCode(), $e));
        }
    }

    /**
     * Disable a providers sync setting.
     *
     * This method resets the CalDAV related settings from the user_settings DB table.
     *
     * @return void
     */
    public function disable_provider_sync(): void
    {
        try {
            method('post');

            check('provider_id', 'numeric');

            $provider_id = request('provider_id');

            if (!$provider_id) {
                throw new Exception('Provider id not specified.');
            }

            if (cannot('edit', PRIV_USERS) && !is_current_provider($provider_id)) {
                throw new RuntimeException('You do not have the required permissions for this task.');
            }

            $provider = $this->providers_model->find($provider_id);

            $provider['settings']['caldav_sync'] = false;
            $provider['settings']['caldav_url'] = null;
            $provider['settings']['caldav_username'] = null;
            $provider['settings']['caldav_password'] = null;

            $this->providers_model->save($provider);

            $this->appointments_model->clear_caldav_sync_ids($provider_id);

            json_response([
                'success' => true,
            ]);
        } catch (Throwable $e) {
            json_exception($e);
        }
    }
}
