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
require_once APPPATH . 'libraries/Caldav_journal.php';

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
        $locked = false;
        $caldav_url = '';
        try {
            method('post');

            check('provider_id', 'integer');
            check('caldav_url', 'string');
            check('caldav_username', 'string');
            check('caldav_password', 'string');
            check('allow_private_host', 'bool|null');

            $provider_id = request('provider_id');

            if (!session('user_id') || !can_manage_provider((int) $provider_id) ||
                (cannot('edit', PRIV_USERS) && !is_current_provider($provider_id))) {
                json_response(['success' => false, 'message' => 'Forbidden'], 403);
                return;
            }

            $caldav_url = trim(request('caldav_url'));
            $caldav_username = trim(request('caldav_username'));
            $caldav_password = request('caldav_password');

            Caldav_journal::lock();
            $locked = true;
            $provider = $this->providers_model->find($provider_id);
            if ((int) $provider['id_roles'] !== $this->providers_model->get_provider_role_id()) {
                throw new InvalidArgumentException('Invalid provider.');
            }
            if (filter_var($provider['settings']['google_sync'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                throw new InvalidArgumentException(config('language') === 'french'
                    ? 'Désactivez Google Calendar avant de connecter Baïkal.'
                    : 'Disable Google Calendar before connecting Baikal.');
            }

            if (filter_var($provider['settings']['caldav_sync'] ?? false, FILTER_VALIDATE_BOOLEAN) &&
                Caldav_journal::source($provider['settings']) !== Caldav_journal::source([
                    'caldav_url' => $caldav_url, 'caldav_username' => $caldav_username,
                ])) {
                Caldav_journal::assertNoUnsettled($provider);
                throw new InvalidArgumentException(config('language') === 'french'
                    ? 'Déconnectez le calendrier actuel avant de choisir un autre calendrier.'
                    : 'Disconnect the current calendar before connecting another calendar.');
            }

            // The administrator confirmed the host of a server that sits on a private network, so allow it for this
            // request, otherwise the private address check rejects it again before the connection can be tested.
            if (filter_var(request('allow_private_host'), FILTER_VALIDATE_BOOLEAN)) {
                if (cannot('edit', PRIV_SYSTEM_SETTINGS)) {
                    throw new RuntimeException('You do not have the required permissions for this task.');
                }

                $this->caldav_sync->allow_host($caldav_url);
            }

            $calendar = $this->caldav_sync->inspect_calendar($caldav_url, $caldav_username, $caldav_password);
            if ($calendar['writable'] === false) {
                throw new InvalidArgumentException(config('language') === 'french'
                    ? 'Ce calendrier est en lecture seule. Sélectionnez un calendrier modifiable.'
                    : 'This calendar is read-only. Select a writable calendar.');
            }

            // Store the confirmed host only now, so that a failed attempt does not leave it allowed for good.
            $this->caldav_sync->persist_allowed_host();

            $provider['settings']['caldav_sync'] = true;
            $provider['settings']['caldav_url'] = $caldav_url;
            $provider['settings']['caldav_username'] = $caldav_username;
            $provider['settings']['caldav_password'] = $caldav_password;
            if (setting('owavi_remote_cancel_' . $provider['id']) === null) {
                Caldav_journal::setRemoteCancellation($provider,true);
            }

            $this->providers_model->save($provider);

            json_response([
                'success' => true,
                'calendar' => $calendar,
            ]);
        } catch (GuzzleException | InvalidArgumentException $e) {
            log_message('error', 'CalDAV - Connection test failed (details omitted).');

            $message = lang('calendar_sync_failed');

            if ($e instanceof RequestException && $e->hasResponse() && $e->getResponse()->getStatusCode() === 401) {
                $message = lang('invalid_credentials_provided');
            } elseif ($e instanceof InvalidArgumentException) {
                $message = $e->getMessage(); // E.g. invalid URL or non-calendar URL provided.
            }

            // Offer to allow a host that only failed the private address check, but only to the users who are
            // allowed to change the setting that holds the allowed connection URLs.
            $blocked_host = $caldav_url !== '' && can('edit', PRIV_SYSTEM_SETTINGS)
                ? $this->caldav_sync->get_blocked_host($caldav_url)
                : null;

            json_response([
                'success' => false,
                'message' => $message,
                'blocked_host' => $blocked_host,
            ]);
        } catch (Throwable $e) {
            json_exception($e);
        } finally {
            if ($locked) {
                Caldav_journal::unlock();
            }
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
        $locked = false;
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
                json_response(['success' => false, 'message' => 'Forbidden'], 403);
                return;
            }

            if (!is_cli() && strtoupper($CI->input->method()) !== 'POST') {
                json_response(['success' => false, 'message' => 'Method not allowed'], 405);
                return;
            }

            if (empty($provider_id)) {
                throw new InvalidArgumentException('No provider ID provided.');
            }

            if (!is_cli() && !can_manage_provider((int) $provider_id)) {
                json_response(['success' => false, 'message' => 'Forbidden'], 403);
                return;
            }

            Caldav_journal::lock();
            $locked = true;
            $provider = $CI->providers_model->find($provider_id);

            // Check whether the selected provider has the CalDAV Sync enabled.

            if ((int) $provider['id_roles'] !== $CI->providers_model->get_provider_role_id() ||
                !filter_var($provider['settings']['caldav_sync'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                json_response(['success' => false, 'message' => 'CalDAV calendar not configured.'], 409);
                return;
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

            // Validate the complete remote snapshot before delivering any outbox operation.
            try {
                $caldav_events = $CI->caldav_sync->get_sync_events($provider, $start_date_time, $end_date_time);
            } catch (Throwable $e) {
                Caldav_journal::deferDue($provider);
                throw $e;
            }

            // Includes tombstones and events outside the ordinary sync window.
            Caldav_journal::flush($provider, null, false);
            // Refresh both sides after delivery, so deleted resources cannot be reimported from a stale REPORT.
            $caldav_events = $CI->caldav_sync->get_sync_events($provider, $start_date_time, $end_date_time);
            $local_events = [...$CI->appointments_model->get($where), ...$CI->unavailabilities_model->get($where)];
            $review_count = 0;
            $legacy_recurring_ids = [];
            $ignore_remote_ids = [];
            $remote_cancellations = [];
            $active_uids = [];
            foreach ($caldav_events as $event) {
                if ($event['status'] !== 'CANCELLED') $active_uids[$event['id']] = true;
            }

            // Sync each appointment with CalDAV Calendar by following the project's sync protocol (see documentation).

            foreach ($local_events as $local_event) {
                if (!empty($local_event['owavi_local_restore'])) continue; // Archive restores never recreate remote events.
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

                $journal = Caldav_journal::row($provider, (int) $local_event['id']);
                if (Caldav_journal::isInternalBlock($provider, $local_event, $journal) ||
                    ($journal && $journal['state'] === 'held')) {
                    continue; // Local restriction and historical held records never synchronize.
                }
                if ($journal && $journal['state'] === 'pending') {
                    continue; // Outbox owns this record until the retry succeeds.
                }
                if ($journal && $journal['state'] === 'conflict' &&
                    in_array($journal['reason'], ['calendar_source_changed', 'detached_mapping_unverified'], true)) {
                    continue; // Never adopt a different source or guess a lost mapping.
                }
                if (!$journal && Caldav_journal::retireForeignProjection($provider, $local_event)) {
                    continue; // Only the known obsolete local projection was removed.
                }
                if (!$local_event['id_caldav_calendar'] && $journal) {
                    $recovered = Caldav_journal::restoreDetachedMapping($provider, $local_event, $journal);
                    if ($recovered === null) {
                        Caldav_journal::review($provider, $local_event, 'detached_mapping_unverified');
                        continue;
                    }
                    $local_event = $recovered;
                } elseif (!$local_event['id_caldav_calendar'] && !$journal &&
                    Caldav_journal::hasForeignHistory($provider, $local_event)) {
                    Caldav_journal::review($provider, $local_event, 'calendar_source_changed');
                    continue;
                }
                if ($journal && $journal['state'] === 'conflict' && $journal['action'] !== 'review') {
                    Caldav_journal::reconcileConflict($provider, $local_event, $journal);
                    continue;
                }
                if ($journal && $journal['state'] !== 'conflict' && $journal['ownership'] === 'owned' &&
                    $journal['local_hash'] && $journal['local_hash'] !== Caldav_journal::localHash($local_event)) {
                    Caldav_journal::queue($provider, $local_event);
                    continue;
                }
                if (!$local_event['id_caldav_calendar']) {
                    // Legacy unmapped records discovered after upgrading are journaled before any network write.
                    Caldav_journal::queue($provider, $local_event);
                    Caldav_journal::flush($provider, (int) $local_event['id'], false);
                    continue;
                }
                if (!$journal && Caldav_journal::foreignMapping($provider, $local_event)) {
                    Caldav_journal::review($provider, $local_event, 'calendar_source_changed');
                    continue;
                }

                $revision = $CI->caldav_sync->get_event_revision($provider, $local_event['id_caldav_calendar']);
                $caldav_event = $revision['event'] ?? null;

                $action = Calendar_sync_policy::remote_availability_action(
                    (bool) $local_event['is_unavailability'],
                    $caldav_event,
                );

                if ($action === Calendar_sync_policy::REVIEW) {
                    if (Caldav_journal::cancellationCandidate($provider, $local_event, $journal, $revision)) {
                        if (!isset($active_uids[$journal['uid']])) {
                            $remote_cancellations[] = [$local_event, $journal, $revision];
                        } // A stale report and a new deletion must agree before the next cycle can cancel.
                    } else {
                        // Opt-out, concurrent edits and unverifiable mappings still need a decision.
                        if (!in_array($journal['reason'] ?? '', ['remote_cancel_batch_review', 'remote_cancelled_or_missing'], true)) {
                            Caldav_journal::review($provider, $local_event, 'remote_cancelled_or_missing');
                        }
                    }
                    $review_count++;
                    continue;
                }

                if ($action === Calendar_sync_policy::REMOVE_BUSY) {
                    // Only a confirmed cancellation, deletion or free flag may release a blocked period.
                    Caldav_journal::atomicRemote(function () use ($events_model, $local_event, $provider) {
                        $events_model->delete($local_event['id']);
                        Caldav_journal::forget($provider, (int) $local_event['id']);
                    });
                    $ignore_remote_ids[(string) $local_event['id_caldav_calendar']] = true;
                    continue;
                }

                if (str_contains($caldav_event['id'], '-RECURRENCE-')) {
                    // Older versions could import the first occurrence with its bare UID.
                    // Replace that projection only inside the successful snapshot transaction.
                    if ($local_event['is_unavailability']) {
                        $legacy_recurring_ids[] = (int) $local_event['id'];
                    } else {
                        Caldav_journal::review($provider, $local_event, 'remote_recurring_appointment');
                        $review_count++;
                        log_message('error', 'CalDAV sync: recurring client appointment requires manual review.');
                    }
                    continue;
                }

                // Both values are already expressed in the provider time zone. Avoid converting
                // them through the server time zone and losing offsets around daylight saving time.
                // Imported calendar contents are private: keep only the busy interval.
                $calendar_notes = '';

                $time_changed =
                    $local_event['start_datetime'] !== $caldav_event['start_datetime'] ||
                    $local_event['end_datetime'] !== $caldav_event['end_datetime'];

                if ((!$journal || !$journal['remote_etag']) && $time_changed) {
                    Caldav_journal::review($provider, $local_event, 'unverified_legacy_mapping');
                    continue;
                }

                if (
                    !$local_event['is_unavailability'] &&
                    (Caldav_journal::remoteOverlap($provider, $caldav_event, $local_event['id_caldav_calendar']) ||
                        ($time_changed && Outlook_calendar_store::blocksBooking($provider, $caldav_event)) ||
                        ($time_changed && $CI->appointments_model->has_provider_conflict(
                            (int) $provider['id'],
                            $caldav_event['start_datetime'],
                            $caldav_event['end_datetime'],
                            (int) $local_event['id'],
                        )))
                ) {
                    Caldav_journal::review($provider, $local_event, $time_changed ? 'remote_time_conflict' : 'external_overlap', $caldav_event);
                    $review_count++;
                    log_message(
                        'error',
                        'CalDAV sync: conflicting remote time change requires review for appointment ID ' .
                            $local_event['id'],
                    );
                    continue;
                }

                if ($time_changed || ($local_event['is_unavailability'] && (!empty($local_event['notes']) || !empty($local_event['location'])))) {
                    $local_event['start_datetime'] = $caldav_event['start_datetime'];
                    $local_event['end_datetime'] = $caldav_event['end_datetime'];

                    if ($local_event['is_unavailability']) {
                        $local_event['notes'] = $calendar_notes;
                        $local_event['location'] = '';
                    }

                    // Validation and database failures now propagate rather than triggering deletion.
                    Caldav_journal::atomicRemote(function () use ($events_model, $local_event, $provider, $revision, $time_changed) {
                        $events_model->save($local_event);
                        Caldav_journal::ack($provider, $local_event, $revision['etag']);
                        if ($time_changed && !$local_event['is_unavailability']) {
                            Appointment_notification_outbox::enqueue($local_event, 'save', true);
                        }
                    });
                } else {
                    Caldav_journal::ack($provider, $local_event, $revision['etag']);
                }
            }

            $batch = count(array_filter($remote_cancellations,fn($item)=>$item[2]===null)) > Caldav_journal::REMOTE_CANCEL_BATCH;
            foreach ($remote_cancellations as [$local, $state, $revision]) {
                Caldav_journal::observeRemoteCancellation($provider,$local,$state,$revision,$batch);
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
                    Caldav_journal::withoutCapture(fn() => $CI->unavailabilities_model->delete($legacy_id));
                    Caldav_journal::forget($provider, $legacy_id);
                }

                foreach ($caldav_events as $caldav_event) {
                    if (
                        isset($ignore_remote_ids[$caldav_event['id']]) ||
                        $caldav_event['status'] === 'CANCELLED' ||
                        Caldav_journal::blocksImport($provider, $caldav_event['id']) ||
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

                    // Only an established UID identifies a remote projection. Equal
                    // text and timestamps are not proof that a local block is the same event.
                    $imported_id = Caldav_journal::withoutCapture(fn() => $CI->unavailabilities_model->save([
                        'start_datetime' => $caldav_event['start_datetime'],
                        'end_datetime' => $caldav_event['end_datetime'],
                        'location' => '',
                        'notes' => '',
                        'id_users_provider' => $provider_id,
                        'id_caldav_calendar' => $caldav_event['id'],
                    ]));
                    Caldav_journal::ackImport($provider, $CI->unavailabilities_model->find($imported_id), $caldav_event);
                }

                if (!$CI->db->trans_status() || !$CI->db->trans_commit()) {
                    throw new RuntimeException('Could not commit the CalDAV import.');
                }
            } catch (Throwable $e) {
                $CI->db->trans_rollback();
                throw $e;
            }

            $journal_entries = Caldav_journal::entries($provider);
            $review_count = count(array_filter($journal_entries, fn($row) => $row['state'] === 'conflict'));
            $pending_count = count(array_filter($journal_entries, fn($row) => $row['state'] === 'pending'));
            if ($review_count > 0) {
                json_response([
                    'success' => false,
                    'message' => 'CalDAV Sync: ' . $review_count .
                        ' record(s) require manual review; conflicting changes were preserved.',
                    'pending' => $pending_count,
                    'conflicts' => $review_count,
                ], 409);
                return;
            }

            if ($pending_count > 0) {
                json_response(['success' => false, 'message' => 'CalDAV Sync: pending automatic retry.', 'pending' => $pending_count], 503);
                return;
            }
            // A successful cycle is distinct from a mere connection check or journal update.
            try {
                setting(['caldav_last_success_' . $provider['id'] => json_encode([
                    'source' => Caldav_journal::source($provider['settings']),
                    'at' => gmdate('c'),
                ], JSON_THROW_ON_ERROR)]);
            } catch (Throwable $e) {
                log_message('error', 'Could not record CalDAV last successful cycle.');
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
        } finally {
            if ($locked) {
                Caldav_journal::unlock();
            }
        }
    }

    /** Read-only secondary queue; appointment editing/cancellation uses existing authorized UI. */
    public function conflicts(string $provider_id): void
    {
        try {
            method('get');
            if (!session('user_id') || !can_manage_provider((int) $provider_id)) {
                json_response(['success' => false], 403);
                return;
            }
            $provider = $this->providers_model->find((int) $provider_id);
            $result = [];
            if (!empty($provider['settings']['caldav_sync'])) {
                foreach (Caldav_journal::entries($provider) as $row) {
                    if ($row['state'] !== 'conflict') {
                        continue;
                    }
                    $appointment = $this->db->get_where('appointments', ['id' => $row['appointment_id'],
                        'id_users_provider' => $provider_id, 'is_unavailability' => false])->row_array();
                    $result[] = [
                        'appointment_id' => (int) $row['appointment_id'], 'reason' => $row['reason'],
                        'start' => $appointment['start_datetime'] ?? null,
                        'end' => $appointment['end_datetime'] ?? null,
                        'remote_start' => $row['remote_start'], 'remote_end' => $row['remote_end'],
                        'hash' => $appointment['hash'] ?? null,
                        'can_cancel' => !empty($appointment) && can('delete', PRIV_APPOINTMENTS) &&
                            $row['ownership'] === 'owned' && ($row['record_kind'] ?? '') === 'appointment',
                    ];
                }
            }
            json_response(['success' => true, 'conflicts' => $result]);
        } catch (Throwable $e) {
            json_exception($e);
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
        $locked = false;
        try {
            method('post');

            check('provider_id', 'integer');

            $provider_id = request('provider_id');

            if (!$provider_id) {
                throw new Exception('Provider id not specified.');
            }

            if (!session('user_id') || !can_manage_provider((int) $provider_id) ||
                (cannot('edit', PRIV_USERS) && !is_current_provider($provider_id))) {
                json_response(['success' => false, 'message' => 'Forbidden'], 403);
                return;
            }

            Caldav_journal::lock();
            $locked = true;
            $provider = $this->providers_model->find($provider_id);
            if ((int) $provider['id_roles'] !== $this->providers_model->get_provider_role_id()) {
                throw new InvalidArgumentException('Invalid provider.');
            }

            Caldav_journal::assertNoUnsettled($provider);
            Caldav_journal::atomicRemote(function () use ($provider) {
                if (filter_var($provider['settings']['caldav_sync'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
                    Caldav_journal::detachProjections($provider);
                }
                // Remember the original source across disconnects. Never turn a user's explicit off into on.
                if (setting('owavi_remote_cancel_' . $provider['id']) === null && Caldav_journal::remoteCancellationSince($provider)) {
                    Caldav_journal::setRemoteCancellation($provider,true);
                }
                $provider['settings']['caldav_sync'] = false;
                $provider['settings']['caldav_url'] = null;
                $provider['settings']['caldav_username'] = null;
                $provider['settings']['caldav_password'] = null;
                $this->providers_model->save($provider);
            });

            json_response([
                'success' => true,
            ]);
        } catch (Throwable $e) {
            json_exception($e);
        } finally {
            if ($locked) {
                Caldav_journal::unlock();
            }
        }
    }
}
