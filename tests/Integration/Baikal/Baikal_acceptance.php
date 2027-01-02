<?php defined('BASEPATH') or exit('No direct script access allowed');

/**
 * CLI-only acceptance harness copied into application/controllers by the CI workflow.
 * Real EA models, synchronization controller, MySQL and Baikal HTTP. No mocks.
 */
use GuzzleHttp\Client;
use Sabre\VObject\Reader;

require_once APPPATH . 'controllers/Caldav.php';
require_once APPPATH . 'libraries/Caldav_held_review.php';
require_once APPPATH . 'libraries/Calendar_supervision.php';

class Baikal_acceptance extends EA_Controller
{
    private const URL = 'http://127.0.0.1:8100/dav.php/calendars/ea-ci/default/';
    private const USER = 'ea-ci';
    private const PASSWORD = 'ea-ci-disposable-password';

    private Client $remote;
    private ?Closure $webPost = null;
    private ?Closure $guardedPost = null;
    private ?Closure $webGet = null;
    private DateTimeImmutable $today;
    private array $provider;

    public function __construct()
    {
        if (!is_cli() || getenv('EA_BAIKAL_FIXTURE') !== '1' || Config::DB_NAME !== 'ea_baikal_test' ||
            Config::DB_HOST !== '127.0.0.1' || Config::DB_USERNAME !== 'ea_ci') {
            exit(1);
        }

        parent::__construct();
        $this->load->model('providers_model');
        $this->load->model('appointments_model');
        $this->load->model('unavailabilities_model');
        $this->load->model('services_model');
        $this->load->model('customers_model');
        $this->load->library('caldav_sync');
        $this->load->library('synchronization');
    }

    private function verify(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new RuntimeException($message);
        }
    }

    private function passed(string $name): void
    {
        fwrite(STDERR, "PASS: $name\n");
    }

    private function day(int $days, string $time = '00:00:00'): string
    {
        return $this->today->modify(sprintf('%+d days', $days))->format('Y-m-d') . ' ' . $time;
    }

    private function utc(string $local): string
    {
        return (new DateTimeImmutable($local, $this->today->getTimezone()))
            ->setTimezone(new DateTimeZone('UTC'))->format('Ymd\THis\Z');
    }

    private function sync(bool $success = true, ?string $expectedMessage = null): void
    {
        $this->output->set_output('');
        Caldav::sync((string) $this->provider['id']);
        $result = json_decode($this->output->get_output(), true, 512, JSON_THROW_ON_ERROR);
        $this->verify(is_array($result) && ($result['success'] ?? null) === $success,
            'Unexpected controller response: ' . json_encode($result) . ' Journal: ' .
            json_encode(array_map(fn($r) => array_intersect_key($r, array_flip(['appointment_id','state','action','reason','attempts'])),
                Caldav_journal::entries($this->provider))));
        if ($expectedMessage !== null) {
            $this->verify(str_contains($result['message'] ?? '', $expectedMessage), 'Missing review message.');
        }
    }

    private function configure(string $url = self::URL, string $password = self::PASSWORD): void
    {
        $this->provider = $this->providers_model->find($this->provider['id']);
        unset($this->provider['settings']['password']);
        $this->provider['settings'] = array_replace($this->provider['settings'], [
            'caldav_sync' => true, 'caldav_url' => $url, 'caldav_username' => self::USER,
            'caldav_password' => $password, 'google_sync' => false,
            'sync_past_days' => 3, 'sync_future_days' => 40,
        ]);
        $this->provider['timezone'] = 'Europe/Paris';
        $this->providers_model->save($this->provider);
    }

    private function events(): array
    {
        $provider = $this->providers_model->find($this->provider['id']);
        return $this->caldav_sync->get_sync_events($provider, $this->day(0), $this->day(39));
    }

    private function busy(string $uid): array
    {
        return $this->unavailabilities_model->get([
            'id_caldav_calendar' => $uid, 'id_users_provider' => $this->provider['id'],
        ]);
    }

    private function checkBusy(string $uid, string $start, string $end): array
    {
        $rows = $this->busy($uid);
        $this->verify(count($rows) === 1, "Expected exactly one busy record for $uid.");
        $this->verify($rows[0]['start_datetime'] === $start && $rows[0]['end_datetime'] === $end,
            "Incorrect busy projection for $uid: " . json_encode($rows));
        $this->verify($this->appointments_model->has_provider_conflict($this->provider['id'], $start, $end),
            'Imported interval does not register as a provider conflict.');
        return $rows[0];
    }

    private function calendar(string $uid, string $start, string $end, array $extras = []): string
    {
        return implode("\r\n", [
            'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//EA CI//Baikal Test//EN', 'BEGIN:VEVENT',
            'UID:' . $uid, 'DTSTAMP:' . gmdate('Ymd\THis\Z'), 'SUMMARY:CI busy interval',
            'DTSTART:' . $this->utc($start), 'DTEND:' . $this->utc($end),
            ...$extras, 'END:VEVENT', 'END:VCALENDAR', '',
        ]);
    }

    private function put(string $href, string $ics, ?string $etag = null): void
    {
        $headers = ['Content-Type' => 'text/calendar'];
        $headers[$etag === null ? 'If-None-Match' : 'If-Match'] = $etag ?? '*';
        $response = $this->remote->put($href, ['headers' => $headers, 'body' => $ics]);
        $this->verify(in_array($response->getStatusCode(), [201, 204], true), 'Remote PUT failed.');
    }

    private function move(string $href, string $start, string $end): void
    {
        $response = $this->remote->get($href);
        $calendar = Reader::read((string) $response->getBody());
        $calendar->VEVENT->DTSTART->setDateTime((new DateTimeImmutable($start, $this->today->getTimezone()))->setTimezone(new DateTimeZone('UTC')));
        $calendar->VEVENT->DTEND->setDateTime((new DateTimeImmutable($end, $this->today->getTimezone()))->setTimezone(new DateTimeZone('UTC')));
        $calendar->VEVENT->SEQUENCE = ((int) (string) ($calendar->VEVENT->SEQUENCE ?? '0')) + 1;
        $this->put($href, $calendar->serialize(), $response->getHeaderLine('ETag'));
    }

    private function remove(string $href): void
    {
        $etag = $this->remote->get($href)->getHeaderLine('ETag');
        $this->verify($etag !== '', 'Missing Baikal ETag.');
        $this->remote->delete($href, ['headers' => ['If-Match' => $etag]]);
    }

    public function run(): void
    {
        try {
            $this->exercise();
            fwrite(STDERR, "BAIKAL ACCEPTANCE PASSED\n");
            exit(0);
        } catch (Throwable $e) {
            fwrite(STDERR, "BAIKAL ACCEPTANCE FAILED: " . $e . "\n");
            exit(1);
        }
    }

    /** Exercise the exact HTTP endpoints used by the new administrative page. */
    private function settings_flow(): void
    {
        setting(['require_captcha' => '0']);
        $web = new Client([
            'base_uri' => 'http://127.0.0.1:8082/index.php/',
            'cookies' => true, 'http_errors' => false, 'timeout' => 60,
            'allow_redirects' => false,
        ]);
        $request = function (string $path, array $data = []) use ($web): array {
            $csrf = $web->getConfig('cookies')->getCookieByName('csrf_cookie');
            $this->verify($csrf !== null, 'Missing HTTP CSRF cookie.');
            $response = $web->post($path, ['form_params' => ['csrf_token' => $csrf->getValue(), ...$data]]);
            $body = (string) $response->getBody();
            $this->verify($response->getStatusCode() === 200, 'HTTP endpoint failed: ' . $path . ' (' .
                $response->getStatusCode() . ') ' . substr($body, 0, 500));
            $result = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            $this->verify(match ($path) {
                'calendar/get_calendar_appointments' => isset($result['calendar_layers']),
                'calendar/get_calendar_appointments_for_table_view' => isset($result['unavailabilities']),
                'unavailabilities/search' => array_is_list($result),
                default => ($result['success'] ?? false) === true,
            }, 'Unsuccessful endpoint: ' . $path);
            $this->verify(!str_contains($body, self::PASSWORD), 'Stored password was exposed in an HTTP response.');
            return $result;
        };
        $anonymous = $web->get('caldav_settings/status', ['query' => ['provider_id' => $this->provider['id']]]);
        $this->verify($anonymous->getStatusCode() === 403, 'Anonymous administrator settings access was allowed.');
        $this->verify($web->get('outlook_settings/status', ['query' => ['provider_id' => $this->provider['id']]])->getStatusCode() === 403,
            'Anonymous Outlook settings access was allowed.');
        $this->verify($web->get('caldav_settings/held_inventory', ['query' => ['provider_id' => $this->provider['id']]])->getStatusCode() === 403,
            'Anonymous audit access was allowed.');
        $this->verify($web->get('caldav_settings/supervision', ['query' => ['provider_id' => $this->provider['id']]])->getStatusCode() === 403,
            'Anonymous supervision access was allowed.');
        $this->verify($web->get('deleted_appointments')->getStatusCode()===403,'Anonymous history access.');
        $this->verify($web->get('mail_center')->getStatusCode()===403,'Anonymous mail log access.');
        $web->get('login');
        $request('login/validate', ['username' => 'administrator', 'password' => 'administrator']);
        $this->webPost = $request;
        $this->guardedPost = static function(string $path,array $data) use($web) {
            $csrf = $web->getConfig('cookies')->getCookieByName('csrf_cookie');
            return $web->post($path,['form_params'=>['csrf_token'=>$csrf->getValue(), ...$data]]);
        };
        $this->webGet = fn($path, $query = []) => $web->get($path, ['query' => $query]);

        $response = $web->get('integrations');
        $html = (string) $response->getBody();
        $this->verify($response->getStatusCode() === 200 && str_contains($html, 'baikal-integration') &&
            !str_contains($html, 'easyappointments.org/premium'), 'Integration overview is not rendered correctly.');
        $this->verify(str_contains($html, 'outlook-integration'), 'Outlook integration card missing.');
        $response = $web->get('outlook_settings');
        $this->verify($response->getStatusCode() === 200 && str_contains((string) $response->getBody(), 'outlook-ics-url'),
            'Outlook settings page missing or inaccessible.');
        $this->verify($web->get('outlook_settings/connect')->getStatusCode() === 405, 'Outlook connect accepted unsafe GET.');
        $this->verify($web->get('outlook_settings/refresh')->getStatusCode() === 405, 'Outlook refresh accepted unsafe GET.');
        $response = $web->get('caldav_settings');
        $html = (string) $response->getBody();
        $this->verify($response->getStatusCode() === 200 && str_contains($html, 'baikal-provider') &&
            str_contains($html, 'baikal-discover') && str_contains($html, 'held-review-load') && !str_contains($html, self::PASSWORD),
            'Central integration page was not rendered safely.');

        $id = $this->provider['id'];
        $status = function () use ($web, $id): array {
            $response = $web->get('caldav_settings/status', ['query' => ['provider_id' => $id]]);
            $body = (string) $response->getBody();
            $this->verify($response->getStatusCode() === 200 && !str_contains($body, self::PASSWORD),
                'Unexpected status response.');
            return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        };
        $this->verify(($status()['enabled'] ?? false) === true, 'Existing configuration is missing.');
        $request('caldav/disable_provider_sync', ['provider_id' => $id]);
        $this->verify(($status()['enabled'] ?? true) === false, 'Disconnected status is incorrect.');
        $credentials = ['provider_id' => $id, 'caldav_username' => self::USER, 'caldav_password' => self::PASSWORD];
        $found = $request('caldav_settings/discover', $credentials + ['caldav_url' => 'http://127.0.0.1:8100/dav.php/']);
        $choices = array_column($found['calendars'], null, 'url');
        $this->verify(isset($choices[self::URL]) && $choices[self::URL]['writable'] !== false,
            'Discovery did not return the writable default calendar.');
        $request('caldav/connect_to_server', $credentials + ['caldav_url' => self::URL]);
        $request('caldav_settings/test_saved', ['provider_id' => $id]);
        $this->verify($web->get('caldav/sync/' . $id)->getStatusCode() === 405, 'Synchronization accepted unsafe GET.');
        $this->verify($web->get('caldav_settings/held_check', ['query' => ['provider_id' => $id]])->getStatusCode() === 405,
            'Remote audit accepted unsafe GET.');
        $this->verify($web->get('caldav_settings/supervision', ['query' => ['provider_id' => $id]])->getStatusCode() === 405,
            'Supervision accepted GET.');
        $request('caldav/sync/' . $id);
        $after = $status();
        $this->verify(($after['enabled'] ?? false) === true && !empty($after['last_success']) &&
            $after['pending'] === 0 && $after['conflicts'] === 0, 'Sync status did not reflect the successful cycle.');
        $this->passed('Administrative integration page, discovery, connect, test, manual sync, status and disconnect via HTTP');
    }

    /** Verify content-based cache invalidation for the actual production asset variant. */
    private function check_asset_cache(): void
    {
        $base = 'assets/js/http/ci-caldav-cache-' . bin2hex(random_bytes(6));
        $file = FCPATH . $base . '.min.js';
        $debug = config('debug');
        try {
            config(['debug' => false]);
            file_put_contents($file, '/* fixture old */');
            clearstatcache(true, $file);
            $old = asset_url($base . '.js');
            $oldDigest = substr(hash_file('sha256', $file), 0, 20);
            $this->verify(str_contains($old, '.min.js?') && str_ends_with($old, '-' . $oldDigest),
                'Production minified asset URL does not contain its content fingerprint.');
            // Same name, same version, same length and timestamps: only bytes differ.
            $mtime = filemtime($file);
            file_put_contents($file, '/* fixture new */');
            touch($file, $mtime);
            clearstatcache(true, $file);
            $new = asset_url($base . '.js');
            $newDigest = substr(hash_file('sha256', $file), 0, 20);
            $this->verify($new !== $old && str_ends_with($new, '-' . $newDigest),
                'Changed JavaScript still uses its previous cached URL.');
            $this->passed('Content fingerprint invalidates changed minified assets even with the same version and timestamp');
        } finally {
            config(['debug' => $debug]);
            if (is_file($file)) unlink($file);
        }
    }

    /** Exercise populated disconnect/reconnect and the exact older orphaned-link regression. */
    private function reconnect_populated(int $appointmentId, string $appointmentHref, string $appointmentUid,
                                         array $busy, string $busyHref, string $busyUid): void
    {
        $post = $this->webPost;
        $this->verify($post !== null, 'Missing authenticated HTTP fixture.');
        $providerId = (int) $this->provider['id'];
        $appointmentTag = $this->remote->get($appointmentHref)->getHeaderLine('ETag');
        $busyTag = $this->remote->get($busyHref)->getHeaderLine('ETag');
        // Simulate the old blanket clear on disconnect, including a projected
        // unavailability and an owned appointment. Journal ownership stays intact.
        $this->verify($this->db->where_in('id', [$appointmentId, $busy['id']])
            ->where('id_users_provider', $providerId)
            ->update('appointments', ['id_caldav_calendar' => null]), 'Could not emulate old disconnect.');
        $local = $this->unavailabilities_model->find($busy['id']);
        $rejected = false;
        try {
            $local['notes'] = 'attempted detached projection edit';
            $this->unavailabilities_model->save($local);
        } catch (RuntimeException $e) {
            $rejected = str_contains($e->getMessage(), 'read-only');
        }
        $this->verify($rejected, 'An orphaned imported event lost its read-only protection.');
        // Run the same manual POST as the actual frontend, while data exists.
        if (getenv('EA_BROWSER_TEST') === '1') {
            passthru('node ' . escapeshellarg(FCPATH . 'tests/Integration/Baikal/browser-sync.cjs'), $exit);
            $this->verify($exit === 0, 'Real browser manual sync failed.');
        }
        $post('caldav/sync/' . $providerId);
        $recovered = $this->checkBusy($busyUid, $busy['start_datetime'], $busy['end_datetime']);
        $this->verify((int) $recovered['id'] === (int) $busy['id'] &&
            $this->appointments_model->find($appointmentId)['id_caldav_calendar'] === $appointmentUid,
            'Old disconnect did not recover the original local links.');
        $this->verify($this->remote->get($busyHref)->getHeaderLine('ETag') === $busyTag &&
            $this->remote->get($appointmentHref)->getHeaderLine('ETag') === $appointmentTag &&
            count($this->events()) === 2, 'Recovering a link modified or duplicated a DAV resource.');
        $this->passed('Old disconnected mappings repaired via authenticated manual sync with remote data unchanged');

        $post('caldav/disable_provider_sync', ['provider_id' => $providerId]);
        $this->verify($this->busy($busyUid) === [] &&
            $this->appointments_model->find($appointmentId)['id_caldav_calendar'] === $appointmentUid,
            'Disconnect did not remove only the imported projection and preserve the appointment link.');
        $this->verify($this->remote->get($busyHref)->getHeaderLine('ETag') === $busyTag &&
            $this->remote->get($appointmentHref)->getHeaderLine('ETag') === $appointmentTag,
            'Disconnect modified events on Baikal.');
        $post('caldav/connect_to_server', [
            'provider_id' => $providerId, 'caldav_url' => self::URL,
            'caldav_username' => self::USER, 'caldav_password' => self::PASSWORD,
        ]);
        $post('caldav/sync/' . $providerId);
        $post('caldav/sync/' . $providerId);
        $this->checkBusy($busyUid, $busy['start_datetime'], $busy['end_datetime']);
        $this->verify(count($this->events()) === 2 && count($this->appointments_model->get()) === 1 &&
            $this->remote->get($busyHref)->getHeaderLine('ETag') === $busyTag &&
            $this->remote->get($appointmentHref)->getHeaderLine('ETag') === $appointmentTag,
            'Populated reconnect changed or duplicated existing events.');
        $this->provider = $this->providers_model->find($providerId);
        $this->passed('Populated disconnect and same-calendar reconnect via HTTP preserve owned appointments and remote revisions');
        // Older versions also left detached projections when the calendar URL
        // or account changed. Emulate the recorded old source, not a second live calendar.
        $oldProjection = $this->checkBusy($busyUid, $busy['start_datetime'], $busy['end_datetime']);
        $this->verify($this->db->where('appointment_id', $oldProjection['id'])
            ->where('provider_id', $providerId)->update('caldav_journal', ['source_key' => hash('sha256', 'old-ci-source')]),
            'Could not emulate previous source provenance.');
        $this->verify($this->db->where('id', $oldProjection['id'])
            ->where('id_users_provider', $providerId)->update('appointments', ['id_caldav_calendar' => null]),
            'Could not emulate detached previous projection.');
        $post('caldav/sync/' . $providerId);
        $fresh = $this->checkBusy($busyUid, $busy['start_datetime'], $busy['end_datetime']);
        $this->verify((int) $fresh['id'] !== (int) $oldProjection['id'] &&
            !$this->db->get_where('appointments', ['id' => $oldProjection['id']])->num_rows() &&
            count($this->events()) === 2 &&
            $this->remote->get($busyHref)->getHeaderLine('ETag') === $busyTag,
            'An unchanged historical projection was exported or not retired safely.');
        $this->passed('Detached projection of previous source retired locally and reimported without DAV write');

    }

    /** Real DB + DAV: Outlook data is a separate busy snapshot, never a DAV object. */
    private function calendarScope(array $service, array $customer): void
    {
        $provider = $this->provider;
        $pid = (int) $provider['id'];
        $block = [
            'id_users_provider' => $pid,
            'start_datetime' => $this->day(1, '10:00:00'),
            'end_datetime' => $this->day(1, '11:00:00'), 'notes' => 'Internal restriction',
        ];
        $id = $this->unavailabilities_model->save($block);
        $local = $this->unavailabilities_model->find($id);
        $this->synchronization->sync_unavailability_saved($local, $provider);
        $rejected = false;
        try {
            $this->caldav_sync->save_appointment($local, $service, $provider, $customer);
        } catch (RuntimeException $e) {
            $rejected = str_contains($e->getMessage(), 'Only customer appointments');
        }
        Appointment_notification_outbox::enqueue($local, 'save');
        $this->verify($rejected && !$this->db->get_where('appointment_notification_outbox', ['appointment_id' => $id])->row_array(),
            'Direct transport or notification bypass for local restrictions.');
        $this->sync();
        $this->verify($this->events() === [] && !Caldav_journal::row($provider, $id),
            'Internal unavailability exported or queued.');
        $this->load->library('availability');
        $planProvider = $provider;
        $planProvider['settings']['working_plan'] = json_encode(array_fill_keys(
            ['monday','tuesday','wednesday','thursday','friday','saturday','sunday'],
            ['start'=>'08:00','end'=>'18:00','breaks'=>[]]));
        $blockDate = substr($block['start_datetime'], 0, 10);
        $hours = $this->availability->get_available_hours($blockDate, $service, $planProvider);
        $this->verify(!in_array('10:00', $hours, true) && in_array('15:00', $hours, true),
            'Local restriction not reflected in public availability.');

        $local['end_datetime'] = $this->day(1, '11:30:00');
        $this->unavailabilities_model->save($local);
        $this->sync();
        $this->verify($this->events() === [], 'Edited internal restriction exported.');
        $this->unavailabilities_model->delete($id);
        $this->synchronization->sync_unavailability_deleted($local, $provider);
        $this->sync();
        $this->verify($this->events() === [], 'Deleting local restriction wrote to Baikal.');
        $this->passed('Internal unavailability create/edit/delete stays local through model hooks and full sync');

        // Recreate a historical ~ynh5 owned block and pending unknown tombstone,
        // then execute the additive migration on the real fixture DB.
        $id = $this->unavailabilities_model->save($block);
        $uid = 'ea-' . md5((string) $id);
        $href = $uid . '.ics';
        $this->put($href, $this->calendar($uid, $block['start_datetime'], $block['end_datetime']));
        $etag = $this->remote->get($href)->getHeaderLine('ETag');
        $this->db->update('appointments', ['id_caldav_calendar' => $uid], ['id' => $id]);
        $row = $this->unavailabilities_model->find($id);
        $this->verify($this->db->insert('caldav_journal', [
            'provider_id' => $pid, 'source_key' => Caldav_journal::source($provider['settings']),
            'appointment_id' => $id, 'uid' => $uid, 'local_hash' => Caldav_journal::localHash($row),
            'ownership' => 'owned', 'state' => 'clean', 'remote_etag' => $etag, 'updated_at' => gmdate('Y-m-d H:i:s'),
        ]), 'Could not seed historical mirror.');
        $unknownUid = 'unknown-old-delete';
        $this->put('unknown-old-delete.ics', $this->calendar($unknownUid, $this->day(1, '13:00:00'), $this->day(1, '14:00:00')));
        $unknownTag = $this->remote->get('unknown-old-delete.ics')->getHeaderLine('ETag');
        $this->verify($this->db->insert('caldav_journal', [
            'provider_id' => $pid, 'source_key' => Caldav_journal::source($provider['settings']),
            'appointment_id' => 999999, 'uid' => $unknownUid, 'ownership' => 'owned',
            'state' => 'pending', 'action' => 'delete', 'remote_etag' => $unknownTag, 'updated_at' => gmdate('Y-m-d H:i:s'),
        ]), 'Could not seed historical tombstone.');
        $this->load->library('migration');
        require_once APPPATH . 'migrations/073_outlook_sources_and_export_scope.php';
        (new Migration_Outlook_sources_and_export_scope())->up();
        $this->sync();
        $held = Caldav_journal::row($provider, $id);
        $this->verify($held['record_kind'] === 'internal' && $held['state'] === 'held' &&
            empty($this->unavailabilities_model->find($id)['id_caldav_calendar']) &&
            Caldav_journal::row($provider, 999999)['state'] === 'held' &&
            $this->remote->get($href)->getHeaderLine('ETag') === $etag &&
            $this->remote->get('unknown-old-delete.ics')->getHeaderLine('ETag') === $unknownTag,
            'Migration altered a historical DAV resource or lost provenance.');
        $projected = $this->checkBusy($uid, $block['start_datetime'], $block['end_datetime']);
        $coincident = $this->unavailabilities_model->save(array_replace($block, ['notes' => 'Independent coincident restriction']));
        // Verify the exact administrative HTTP audit against real DAV, including
        // old sources, not-found/changed revision and failure read-only behavior.
        $oldSource = str_repeat('a', 64);
        $this->verify($this->db->insert('caldav_journal', [
            'provider_id' => $pid, 'source_key' => $oldSource, 'appointment_id' => 999998,
            'uid' => 'historical-url-not-to-contact', 'ownership' => 'legacy', 'state' => 'held',
            'reason' => 'unverified_legacy_record_type', 'updated_at' => gmdate('Y-m-d H:i:s'),
        ]), 'Could not seed historical source.');
        // Chromium exercises a full group of 24 current mappings, mirroring the
        // actual LAB's row count, plus a historical source which must never be read.
        $bulkIds = [];
        if (getenv('EA_BROWSER_TEST') === '1') {
            for ($n = 0; $n < 22; ++$n) {
                $aid = 990000 + $n;
                $bulkIds[] = $aid;
                $this->verify($this->db->insert('caldav_journal', [
                    'provider_id' => $pid, 'source_key' => Caldav_journal::source($provider['settings']),
                    'appointment_id' => $aid, 'uid' => 'bulk-disposable-not-found-' . $n,
                    'ownership' => 'legacy', 'state' => 'held',
                    'reason' => 'unverified_legacy_record_type', 'updated_at' => gmdate('Y-m-d H:i:s'),
                ]), 'Could not seed grouped audit fixture.');
            }
        }
        // Different UID with same slot: a candidate, not an authorized deletion.
        $this->put('distinct-same-slot.ics', $this->calendar('distinct-same-slot-ci',
            $block['start_datetime'], $block['end_datetime']));
        $count = 2 + count($bulkIds);
        $snapshot = fn() => [
            $this->db->order_by('id')->get('caldav_journal')->result_array(),
            $this->db->order_by('id')->get('appointments')->result_array(),
            $this->events(),
        ];
        $before = $snapshot();
        $get = $this->webGet;
        $post = $this->webPost;
        $diagnostic = $post('caldav_settings/supervision', ['provider_id' => $pid]);
        $this->verify($diagnostic['baikal'] === 'read' && $diagnostic['outlook'] === 'disabled' &&
            $diagnostic['held']['current'] === $count && $diagnostic['pair_counts']['expected_mirror'] >= 1 &&
            $diagnostic['pair_counts']['same_slot'] >= 1 && $diagnostic['comparisons_complete'] &&
            !str_contains(json_encode($diagnostic), 'distinct-same-slot-ci') &&
            !str_contains(json_encode($diagnostic), $uid) && $before === $snapshot(),
            'Global diagnosis failed or changed data / disclosed remote UID.');
        $response = $get('caldav_settings/held_inventory', ['provider_id' => $pid]);
        $raw = (string) $response->getBody();
        $audit = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $this->verify($response->getStatusCode() === 200 && $audit['success'] &&
            $audit['current'] === $count && $audit['historical'] === 1 && $audit['total'] === $count + 1 &&
            !str_contains($raw, $uid) && !str_contains($raw, $etag) && !str_contains($raw, self::PASSWORD) &&
            !str_contains($raw, 'Internal restriction') && !str_contains($raw, self::URL),
            'Read-only inventory failed, counts incorrect, or sensitive details disclosed.');
        $entries = array_column($audit['rows'], null, 'appointment_id');
        $this->verify($entries[$id]['classification'] === 'detached_internal' &&
            $entries[999999]['classification'] === 'missing_local' &&
            !$entries[999998]['can_check'] && $entries[999998]['duplicates']['scope'] === 'not_checked' &&
            $entries[$id]['duplicates']['projection_exact'] === 1 && $entries[$id]['duplicates']['other_same_slot'] === 1 &&
            $entries[$id]['duplicates']['unverified_linked'] === 0 && $entries[$id]['plan'] === 'verify_remote',
            'Audit classification or exact-UID/coincident-slot distinction failed.');
        $result = $post('caldav_settings/held_check', ['provider_id' => $pid, 'journal_id' => $entries[$id]['id']]);
        $this->verify($result['remote']['state'] === 'same_revision' &&
            $result['remote']['start'] === $block['start_datetime'] && $result['remote']['relation'] === 'exact' &&
            $result['remote']['plan'] === 'review_duplicate_projection', 'Exact remote revision comparison or duplicate plan failed.');
        if (getenv('EA_BROWSER_TEST') === '1') {
            passthru('node ' . escapeshellarg(FCPATH . 'tests/Integration/Baikal/browser-held-audit.cjs') .
                ' ' . (int) $entries[$id]['id'], $exit);
            $this->verify($exit === 0, 'Real browser held audit failed.');
        }
        $rejected = false;
        try {
            Caldav_held_review::checkRemote($provider, $entries[999998]['id']);
        } catch (InvalidArgumentException $e) {
            $rejected = true;
        }
        $this->verify($rejected && $snapshot() === $before &&
            $this->remote->get($href)->getHeaderLine('ETag') === $etag,
            'Audit altered DB or remote state, or checked a historical collection.');
        // A linked local row without matching clean journal provenance must never be a proven duplicate.
        $projectedState = Caldav_journal::row($provider, (int) $projected['id']);
        $this->db->update('caldav_journal', ['local_hash' => str_repeat('b', 64)], ['id' => $projectedState['id']]);
        $altered = $snapshot();
        $alteredAudit = array_column(Caldav_held_review::inventory($provider)['rows'], null, 'appointment_id');
        $this->verify($alteredAudit[$id]['duplicates']['projection_exact'] === 0 &&
            $alteredAudit[$id]['duplicates']['unverified_linked'] === 1 &&
            Caldav_held_review::checkRemote($provider, $entries[$id]['id'])['plan'] === 'preserve_ambiguous' &&
            $altered === $snapshot(), 'Unverified same-UID link was considered a proven duplicate or changed by the audit.');
        $this->db->update('caldav_journal', ['local_hash' => $projectedState['local_hash']], ['id' => $projectedState['id']]);
        $this->remove('distinct-same-slot.ics'); // disposable external fixture only
        if ($bulkIds) $this->db->where_in('appointment_id', $bulkIds)->delete('caldav_journal'); // disposable fixture only
        $this->unavailabilities_model->delete($coincident); // disposable fixture only
        $this->move($href, $block['start_datetime'], $this->day(1, '11:15:00'));
        $changed = $snapshot();
        $changedResult = Caldav_held_review::checkRemote($provider, $entries[$id]['id']);
        $this->verify($changedResult['state'] === 'changed_revision' && $changedResult['relation'] === 'overlap' &&
            $changedResult['plan'] === 'preserve_remote_changed' && $changed === $snapshot(), 'Remote change was not reported read-only.');
        $offlineProvider = $provider;
        $offlineProvider['settings']['caldav_password'] = 'incorrect-disposable-password';
        $this->verify(Caldav_held_review::checkRemote($offlineProvider, $entries[$id]['id'])['state'] === 'unverified' &&
            $changed === $snapshot(), 'Remote read error modified state or reported a false match.');
        $this->passed('Held audit: proven duplicate projection, independent coincident slot, unverified linked control, plan preview and zero DB/DAV changes');
        $this->remove($href); // External client removes its copy in disposable fixture only.
        $afterRemove = $snapshot();
        $missingResult = Caldav_held_review::checkRemote($provider, $entries[$id]['id']);
        $this->verify($missingResult['state'] === 'not_found' && $missingResult['plan'] === 'preserve_remote_not_found' &&
            $snapshot() === $afterRemove, 'Missing resource check modified state or reported a false revision.');
        $this->remove('unknown-old-delete.ics');
        $this->sync();
        $this->verify($this->unavailabilities_model->find($id)['start_datetime'] === $block['start_datetime'],
            'Remote removal deleted an internal restriction.');
        $this->unavailabilities_model->delete($id);
        $this->sync();
        $this->verify($this->events() === [], 'Historical cleanup re-exported local data.');
        $this->passed('Historical owned mirror and unknown delete held; no DAV write, local restriction preserved');

        $url = 'https://outlook.office365.com/owa/calendar/disposable-secret/calendar.ics';
        $busyStart = $this->day(3, '10:00:00');
        $busyEnd = $this->day(3, '11:00:00');
        $feed = $this->calendar('outlook-ci', $busyStart, $busyEnd);
        $reader = fn($link, $from, $to, $zone) => Ics_busy_source::parse($feed, $from, $to, $zone);
        Outlook_calendar_store::connect($provider, $url, $reader);
        $status = Outlook_calendar_store::status($provider);
        $stored = $this->db->get_where('outlook_sources', ['provider_id' => $pid])->row_array();
        $this->verify($status['fresh'] && $status['interval_count'] === 1 &&
            !str_contains(json_encode($stored), 'disposable-secret') &&
            !str_contains(json_encode($status), 'disposable-secret'), 'ICS link was not encrypted or snapshot not ready.');
        // Naming preferences never change a calendar or expose the secret link.
        $priorNames = $this->events();
        $identity = $post('caldav_settings/identity', ['provider_id' => $pid, 'ea_name' => 'OWAVI RDV',
            'baikal_name' => 'Personnel CI', 'title_format' => 'service']);
        Outlook_calendar_store::rename($provider, 'Travail CI');
        $this->verify($identity['identity']['baikal_name'] === 'Personnel CI' &&
            Outlook_calendar_store::status($provider)['name'] === 'Travail CI' &&
            $this->events() === $priorNames, 'Calendar naming performed a remote write.');
        $outlookDiagnostic = $post('caldav_settings/supervision', ['provider_id' => $pid]);
        $this->verify($outlookDiagnostic['outlook'] === 'cached' && $outlookDiagnostic['counts']['outlook_intervals'] === 1,
            'Supervision did not examine cached Outlook occupancy.');
        // Actual calendar HTTP response: the three layers are cached/read-only and scoped to the provider.
        $viewDate = substr($busyStart, 0, 10);
        $layerBlock = $this->unavailabilities_model->save([
            'id_users_provider' => $pid, 'start_datetime' => $this->day(3, '13:00:00'),
            'end_datetime' => $this->day(3, '14:00:00'), 'notes' => 'Layer local fixture',
        ]);
        $layerUid = 'calendar-layer-baikal-ci';
        $layerHref = $layerUid . '.ics';
        $this->put($layerHref, $this->calendar($layerUid, $this->day(3, '11:30:00'), $this->day(3, '12:00:00'),
            ['DESCRIPTION:PRIVATE-BAIKAL-CONTENT-CI', 'LOCATION:PRIVATE-BAIKAL-LOCATION-CI']));
        $this->sync();
        $projection = $this->checkBusy($layerUid, $this->day(3, '11:30:00'), $this->day(3, '12:00:00'));
        $this->verify(empty($projection['notes']) && empty($projection['location']), 'Fresh import retained private fields.');
        // Emulate pre-upgrade projection data without changing any DAV resource.
        $this->db->where('id', $projection['id'])->update('appointments', [
            'notes' => 'PRIVATE-BAIKAL-CONTENT-CI', 'location' => 'PRIVATE-BAIKAL-LOCATION-CI',
        ]);
        $layerSnapshot = $this->events();
        $layers = $post('calendar/get_calendar_appointments', [
            'record_id' => $pid, 'filter_type' => FILTER_TYPE_PROVIDER, 'start_date' => $viewDate, 'end_date' => $viewDate,
        ]);
        $sources = array_column($layers['unavailabilities'], 'calendar_source');
        $this->verify(in_array('easyappointments', $sources, true) && in_array('baikal', $sources, true) &&
            count($layers['calendar_layers']['outlook_busy']) === 1 &&
            $layers['calendar_layers']['outlook_busy'][0]['start_datetime'] === $busyStart &&
            $layers['calendar_layers']['providers'][0]['outlook_state'] === 'fresh' &&
            $layers['calendar_layers']['outlook_busy'][0]['source_label'] === 'Outlook · Travail CI' &&
            in_array('Baïkal · Personnel CI', array_column($layers['unavailabilities'], 'calendar_source_label'), true) &&
            in_array('Easy!Appointments · OWAVI RDV', array_column($layers['unavailabilities'], 'calendar_source_label'), true) &&
            !str_contains(json_encode($layers['calendar_layers']), 'disposable-secret'),
            'Calendar overlay does not distinguish the three sources.');
        $this->verify(!str_contains(json_encode($layers), 'PRIVATE-BAIKAL-') &&
            str_contains(json_encode($layers), 'Layer local fixture'), 'Calendar response leaked legacy private content or hid local notes.');
        $table = $post('calendar/get_calendar_appointments_for_table_view', ['start_date' => $viewDate, 'end_date' => $viewDate]);
        $this->verify(!str_contains(json_encode($table), 'PRIVATE-BAIKAL-') &&
            str_contains(json_encode($table), 'Layer local fixture') &&
            in_array(true, array_column($table['unavailabilities'], 'read_only'), true), 'Table view privacy failed.');
        $encoded = $this->unavailabilities_model->find($projection['id']);
        $this->unavailabilities_model->api_encode($encoded);
        $this->verify(!str_contains(json_encode($encoded), 'PRIVATE-BAIKAL-') && $encoded['readOnly'] &&
            $encoded['caldavCalendarId'] === null, 'API exposed private content or remote identity.');
        $this->verify($post('unavailabilities/search', ['keyword' => 'PRIVATE-BAIKAL-']) === [],
            'Search revealed external private notes or location.');
        $this->verify(!str_contains(json_encode($this->unavailabilities_model->to_options()), 'PRIVATE-BAIKAL-'),
            'Dropdown revealed external private notes.');
        if (getenv('EA_BROWSER_TEST') === '1') {
            passthru('node ' . escapeshellarg(FCPATH . 'tests/Integration/Baikal/browser-calendar-layers.cjs') .
                ' ' . escapeshellarg($viewDate), $exit);
            $this->verify($exit === 0, 'Real browser calendar layer filters failed.');
        }
        $this->verify($this->events() === $layerSnapshot, 'Calendar overlay made a remote modification.');
        $this->sync();
        $clean = $this->unavailabilities_model->find($projection['id']);
        $this->verify(empty($clean['notes']) && empty($clean['location']) && $this->events() === $layerSnapshot,
            'Normal read-only synchronization did not sanitize legacy projection or altered remote resource.');
        $this->passed('External privacy: import, legacy overlay, table, API, search, dropdown, read-only remote resync');
        // Only disposable test data is removed, before returning to the existing fixture.
        $this->unavailabilities_model->delete($layerBlock);
        $this->remove($layerHref);
        $this->sync();
        $this->passed('Calendar HTTP overlay: local, Baikal and Outlook distinguishable; no remote write');
        $this->verify(Outlook_calendar_store::blocksBooking($provider, ['start_datetime' => $busyStart, 'end_datetime' => $busyEnd]),
            'Final booking check ignores Outlook.');
        $this->load->library('availability');
        $plan = array_fill_keys(['monday','tuesday','wednesday','thursday','friday','saturday','sunday'],
            ['start' => '08:00', 'end' => '18:00', 'breaks' => []]);
        $provider['settings']['working_plan'] = json_encode($plan, JSON_THROW_ON_ERROR);
        $date = $this->today->modify('+3 days')->format('Y-m-d');
        foreach ([1, 2] as $attendants) {
            $testService = $service;
            $testService['attendants_number'] = $attendants;
            $hours = $this->availability->get_available_hours($date, $testService, $provider);
            $this->verify(!in_array('10:00', $hours, true) && in_array('15:00', $hours, true),
                'Public availability ignores Outlook or unnecessarily closes free slots.');
        }
        $rejected = false;
        try {
            $this->appointments_model->save([
                'id_users_provider' => $pid, 'id_users_customer' => $customer['id'], 'id_services' => $service['id'],
                'start_datetime' => $busyStart, 'end_datetime' => $busyEnd,
            ]);
        } catch (RuntimeException $e) {
            $rejected = str_contains($e->getMessage(), 'Outlook');
        }
        $this->verify($rejected && $this->appointments_model->get() === [],
            'Model/API bypass could commit an overlapping customer appointment.');
        $this->sync();
        $this->verify($this->events() === [] && $this->unavailabilities_model->get() === [],
            'Outlook occupancy became an appointment, unavailability copy, or Baikal event.');
        $this->passed('ICS snapshot encrypted link; availability and model guard block busy intervals without DAV exports');

        $failed = Outlook_calendar_store::refresh($provider, true, fn() => throw new RuntimeException('fixture outage'));
        $after = $this->db->get_where('outlook_sources', ['provider_id' => $pid])->row_array();
        $this->verify(!$failed && $after['intervals'] === $stored['intervals'] &&
            $after['last_success'] === $stored['last_success'] && $after['last_error'] === 'refresh_failed',
            'Failed refresh removed the last known good snapshot.');
        $this->db->update('outlook_sources', ['last_success' => gmdate('Y-m-d H:i:s', time() - 1500)], ['provider_id' => $pid]);
        $staleDiagnostic = $post('caldav_settings/supervision', ['provider_id' => $pid]);
        $this->verify($staleDiagnostic['outlook'] === 'unavailable', 'Stale Outlook diagnostic incorrectly treated source as free.');
        $this->verify($this->availability->get_available_hours($date, $service, $provider) === [] &&
            Outlook_calendar_store::blocksBooking($provider, ['start_datetime' => $this->day(3, '15:00:00'),
                'end_datetime' => $this->day(3, '15:30:00')]), 'Stale Outlook is treated as free.');
        $empty = fn($link, $from, $to, $zone) => Ics_busy_source::parse(
            "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//CI//EN\r\nEND:VCALENDAR\r\n", $from, $to, $zone);
        $this->verify(Outlook_calendar_store::refresh($provider, true, $empty) &&
            Outlook_calendar_store::status($provider)['interval_count'] === 0 &&
            in_array('10:00', $this->availability->get_available_hours($date, $service, $provider), true),
            'Verified empty source did not safely release Outlook-only occupancy.');
        // An older request must never overwrite a newly connected source.
        $previousAttempt = function (...$args) use ($provider, $url, $reader, $empty) {
            Outlook_calendar_store::connect($provider, $url, $reader);
            return $empty(...$args);
        };
        $this->verify(!Outlook_calendar_store::refresh($provider, true, $previousAttempt) &&
            Outlook_calendar_store::status($provider)['interval_count'] === 1,
            'Obsolete refresh overwrote replacement source.');
        Outlook_calendar_store::disconnect($provider);
        $this->verify(!Outlook_calendar_store::status($provider)['enabled'] && $this->events() === [] &&
            in_array('10:00', $this->availability->get_available_hours($date, $service, $provider), true),
            'Disconnect affected remote calendars or did not release this source.');
        $this->passed('Failed refresh, stale coverage, empty snapshot, generation race and disconnect validated');
    }

    private function exercise(): void
    {
        $this->today = new DateTimeImmutable('today', new DateTimeZone('Europe/Paris'));
        $this->remote = new Client([
            'base_uri' => self::URL, 'auth' => [self::USER, self::PASSWORD, strtolower(getenv('EA_BAIKAL_AUTH_TYPE') ?: 'Basic')],
            'connect_timeout' => 5, 'timeout' => 15, 'allow_redirects' => false,
        ]);

        $providers = $this->providers_model->get();
        $customers = $this->customers_model->get();
        $services = $this->services_model->get();
        $this->verify(count($providers) === 1 && count($customers) === 1 && count($services) === 1,
            'Expected the isolated seeded EA database.');
        $this->provider = $providers[0];
        $customer = $customers[0];
        $service = $services[0];
        setting(['caldav_allowed_hosts' => '127.0.0.1']);
        $this->configure();
        $this->caldav_sync->test_connection(self::URL, self::USER, self::PASSWORD);
        $this->verify($this->events() === [], 'Fixture calendar is not empty.');
        $this->passed('Authenticated PROPFIND and REPORT on real Baikal');
        $this->check_asset_cache();
        $this->settings_flow();
        // Refresh the provider in the CLI acceptance process after HTTP disconnect/reconnect.
        $this->provider = $this->providers_model->find($this->provider['id']);
        $this->verify($this->events() === [], 'Connection setup modified the empty remote calendar.');

        $this->calendarScope($service, $customer);

        // EA -> Baikal: cron reconciles a local record without an external UID.
        $id = $this->appointments_model->save([
            'start_datetime' => $this->day(2, '10:00:00'), 'end_datetime' => $this->day(2, '10:30:00'),
            'id_users_provider' => $this->provider['id'], 'id_users_customer' => $customer['id'],
            'id_services' => $service['id'], 'notes' => 'CI appointment',
        ]);
        $this->sync();
        $appointment = $this->appointments_model->find($id);
        $uid = $appointment['id_caldav_calendar'];
        $this->verify(is_string($uid) && $uid !== '', 'EA did not persist the remote UID.');
        $href = rawurlencode($uid) . '.ics';
        $record = $this->remote->get($href);
        $event = Reader::read((string) $record->getBody())->VEVENT;
        $instance=Caldav_journal::instanceId();
        $this->verify(preg_match('/^ea2-[0-9a-f]{24}-[0-9a-f]{32}$/D',$uid)===1 &&
            (string)$event->{'X-EA-INSTANCE'}===$instance && (string)$event->{'X-EA-ORIGIN'}==='EasyAppointments' &&
            Caldav_journal::identityKind($uid,$id,$instance)==='instance' &&
            Caldav_journal::identityKind($uid,$id,str_repeat('0',24))===null &&
            $uid===Caldav_journal::eventUid($id) && $uid!==Caldav_journal::eventUid($id+1),
            'Missing or unstable instance-specific event UID.');
        $this->passed('Per-installation UID and DAV calendar metadata round trip, separate namespace rejected');
        $this->verify((string) $event->UID === $uid && $event->DTSTART->getDateTime()->format('U') ===
            (new DateTimeImmutable($appointment['start_datetime'], $this->today->getTimezone()))->format('U'),
            'Remote UID or start time is wrong.');
        $this->sync();
        $this->verify(count($this->events()) === 1 && count($this->appointments_model->get()) === 1,
            'Repeat sync created a duplicate.');
        $this->passed('EA appointment creation and repeated sync without duplicates');

        // Exercise the real application save hook, not just the raw DAV client.
        $appointment['start_datetime'] = $this->day(2, '11:00:00');
        $appointment['end_datetime'] = $this->day(2, '11:30:00');
        $this->appointments_model->save($appointment);
        $appointment = $this->appointments_model->find($id);
        $this->synchronization->sync_appointment_saved($appointment, $service, $this->provider, $customer, []);
        $this->verify($this->caldav_sync->get_event($this->provider, $uid)['start_datetime'] === $appointment['start_datetime'],
            'Local reschedule was not written to Baikal.');
        $this->passed('EA reschedule uses application save hook and updates the same remote resource');

        // Retry create against the same real event, simulating a lost mapping acknowledgement.
        $retry = $this->appointments_model->find($id);
        $retry['id_caldav_calendar'] = null;
        $this->verify($this->caldav_sync->save_appointment($retry, $service, $this->provider, $customer) === $uid &&
            count($this->events()) === 1, 'Idempotent create retry failed.');
        $this->passed('Lost create acknowledgement recovered against real Baikal');

        // Baikal -> EA: change the actual resource through a separate authenticated client.
        $this->move($href, $this->day(3, '13:00:00'), $this->day(3, '13:30:00'));
        $this->sync();
        $appointment = $this->appointments_model->find($id);
        $this->verify($appointment['start_datetime'] === $this->day(3, '13:00:00') &&
            $appointment['end_datetime'] === $this->day(3, '13:30:00') &&
            $appointment['id_users_customer'] === $customer['id'], 'Remote move did not preserve the customer appointment.');
        $this->passed('Baikal reschedule updates EA start/end and preserves the customer');

        // Arbitrary remote href, independent UID and transparent toggling.
        $busyHref = 'calendar-client-random-href.ics';
        $busyUid = 'remote-busy-ci';
        $this->put($busyHref, $this->calendar($busyUid, $this->day(4, '09:00:00'), $this->day(4, '10:00:00')));
        $this->sync();
        $busy = $this->checkBusy($busyUid, $this->day(4, '09:00:00'), $this->day(4, '10:00:00'));
        $this->move($busyHref, $this->day(4, '14:00:00'), $this->day(4, '15:00:00'));
        $this->sync();
        $moved = $this->checkBusy($busyUid, $this->day(4, '14:00:00'), $this->day(4, '15:00:00'));
        $this->verify($busy['id'] === $moved['id'], 'Remote move replaced rather than updated the busy record.');
        $this->passed('External busy event created and moved in EA by UID despite different href');
        $this->reconnect_populated($id, $href, $uid, $moved, $busyHref, $busyUid);

        // A remote move that would overlap a known busy interval must not overwrite the appointment.
        $this->move($href, $this->day(4, '14:00:00'), $this->day(4, '14:30:00'));
        $this->sync(false, 'manual review');
        $this->verify($this->appointments_model->find($id)['start_datetime'] === $this->day(3, '13:00:00'),
            'Conflicting remote move overwrote the local appointment.');
        $this->move($href, $this->day(3, '13:00:00'), $this->day(3, '13:30:00'));
        $this->sync();
        $this->passed('Conflicting remote appointment move requires manual review');

        $prior = $this->remote->get($busyHref);
        $this->put($busyHref, $this->calendar($busyUid, $this->day(4, '14:00:00'), $this->day(4, '15:00:00'),
            ['TRANSP:TRANSPARENT']), $prior->getHeaderLine('ETag'));
        $this->sync();
        $this->verify($this->busy($busyUid) === [], 'Transparent event still blocks EA.');
        $this->passed('Transparent remote event releases EA availability');

        $prior = $this->remote->get($busyHref);
        $this->put($busyHref, $this->calendar($busyUid, $this->day(4, '14:00:00'), $this->day(4, '15:00:00')),
            $prior->getHeaderLine('ETag'));
        $this->sync();
        $this->checkBusy($busyUid, $this->day(4, '14:00:00'), $this->day(4, '15:00:00'));
        $this->remove($busyHref);
        $this->sync();
        $this->verify($this->busy($busyUid) === [], 'Deleted remote busy event still blocks EA.');
        $this->passed('Confirmed remote busy deletion releases EA availability');

        // Recurring series (EXDATE), multi-day and all-day projections.
        $this->put('series.ics', $this->calendar('series-ci', $this->day(6, '09:00:00'), $this->day(6, '10:00:00'),
            ['RRULE:FREQ=DAILY;COUNT=3', 'EXDATE:' . $this->utc($this->day(7, '09:00:00'))]));
        $this->put('multiday.ics', $this->calendar('multiday-ci', $this->day(10, '12:00:00'), $this->day(12, '12:00:00')));
        $this->put('allday.ics', implode("\r\n", [
            'BEGIN:VCALENDAR','VERSION:2.0','PRODID:-//EA CI//EN','BEGIN:VEVENT','UID:allday-ci',
            'DTSTAMP:' . gmdate('Ymd\THis\Z'), 'SUMMARY:All day', 'DTSTART;VALUE=DATE:' .
                $this->today->modify('+14 days')->format('Ymd'),
            'DTEND;VALUE=DATE:' . $this->today->modify('+15 days')->format('Ymd'),
            'END:VEVENT','END:VCALENDAR','',
        ]));
        $this->sync();
        $this->sync();
        $series = array_values(array_filter($this->unavailabilities_model->get(),
            fn(array $r) => str_starts_with((string) $r['id_caldav_calendar'], 'series-ci-RECURRENCE-')));
        $starts = array_column($series, 'start_datetime');
        sort($starts);
        $this->verify($starts === [$this->day(6, '09:00:00'), $this->day(8, '09:00:00')], 'Wrong recurrence projection.');
        $this->checkBusy('multiday-ci', $this->day(10, '12:00:00'), $this->day(12, '12:00:00'));
        $this->checkBusy('allday-ci', $this->day(14), $this->day(15));
        $this->passed('Recurring event with exclusion, multi-day and all-day event projection');

        // Snapshot preserved on transport failure, bad credentials and missing collection.
        $snapshot = $this->unavailabilities_model->get(null, null, null, 'id ASC');
        foreach ([
            ['http://127.0.0.1:1/dav.php/calendars/ea-ci/default/', self::PASSWORD],
            [self::URL, 'wrong-password'],
            [str_replace('/default/', '/missing/', self::URL), self::PASSWORD],
        ] as [$url, $password]) {
            $this->configure($url, $password);
            $this->sync(false);
            $this->verify($this->unavailabilities_model->get(null, null, null, 'id ASC') === $snapshot,
                'Failed sync changed existing busy intervals.');
            $this->verify($this->appointments_model->find($id)['start_datetime'] === $appointment['start_datetime'],
                'Failed sync altered customer appointment.');
        }
        $this->configure();
        $this->sync();
        $this->passed('Network refusal, invalid credentials and missing collection preserve stored data');

        // Check real ETag enforcement independent of mocked transport unit tests.
        $oldTag = $this->remote->get('multiday.ics')->getHeaderLine('ETag');
        $this->move('multiday.ics', $this->day(10, '13:00:00'), $this->day(12, '13:00:00'));
        $stalePut = $this->remote->put('multiday.ics', [
            'headers' => ['If-Match' => $oldTag, 'Content-Type' => 'text/calendar'],
            'body' => $this->calendar('multiday-ci', $this->day(10, '15:00:00'), $this->day(12, '15:00:00')),
            'http_errors' => false,
        ]);
        $staleDelete = $this->remote->delete('multiday.ics', ['headers' => ['If-Match' => $oldTag], 'http_errors' => false]);
        $this->verify($stalePut->getStatusCode() === 412 && $staleDelete->getStatusCode() === 412,
            'Baikal accepted a stale ETag.');
        $this->sync();
        $this->checkBusy('multiday-ci', $this->day(10, '13:00:00'), $this->day(12, '13:00:00'));
        $this->passed('Real Baikal rejects stale conditional PUT and DELETE');

        // A concurrent edit of the same owned appointment takes the remote slot when safe.
        $appointment = $this->appointments_model->find($id);
        $appointment['start_datetime'] = $this->day(5, '09:00:00');
        $appointment['end_datetime'] = $this->day(5, '09:30:00');
        $this->appointments_model->save($appointment);
        $this->move($href, $this->day(5, '11:00:00'), $this->day(5, '11:30:00'));
        $tag = $this->remote->get($href)->getHeaderLine('ETag');
        $this->sync();
        $this->verify($this->appointments_model->find($id)['start_datetime'] === $this->day(5, '11:00:00') &&
            Caldav_journal::row($this->provider, $id)['state'] === 'clean' &&
            $this->remote->get($href)->getHeaderLine('ETag') === $tag,
            'Safe remote convergence failed or rewrote the remote resource.');
        $this->passed('Concurrent edits converge automatically on the safe remote time without DAV write');

        // New external event overlaps an already confirmed appointment: flag only that record.
        $collisionUid = 'external-priority-ci';
        $collisionHref = 'external-priority.ics';
        $this->put($collisionHref, $this->calendar($collisionUid, $this->day(5, '11:00:00'), $this->day(5, '12:00:00')));
        $externalTag = $this->remote->get($collisionHref)->getHeaderLine('ETag');
        $this->sync(false, 'manual review');
        $state = Caldav_journal::row($this->provider, $id);
        $this->verify($state['state'] === 'conflict' && $state['reason'] === 'external_overlap' &&
            !Caldav_journal::hasUnsettled($this->provider) &&
            count(Caldav_journal::busyIntervals($this->provider)) === 1,
            'A real overlap did not create an appointment-scoped conflict.');
        $this->load->library('availability');
        $availableProvider = $this->provider;
        $plan = array_fill_keys(['monday','tuesday','wednesday','thursday','friday','saturday','sunday'],
            ['start' => '08:00', 'end' => '18:00', 'breaks' => []]);
        $availableProvider['settings']['working_plan'] = json_encode($plan, JSON_THROW_ON_ERROR);
        $hours = $this->availability->get_available_hours($this->today->modify('+5 days')->format('Y-m-d'), $service, $availableProvider);
        $this->verify(!in_array('11:00', $hours, true) && in_array('15:00', $hours, true),
            'Scoped conflict did not preserve unrelated bookable slots: ' . json_encode($hours));
        $external = $this->checkBusy($collisionUid, $this->day(5, '11:00:00'), $this->day(5, '12:00:00'));
        $this->verify($this->appointments_model->find($id)['start_datetime'] === $this->day(5, '11:00:00'),
            'Confirmed appointment was silently moved.');
        $rejected = false;
        try {
            $external['notes'] = 'attempted local external edit';
            $this->unavailabilities_model->save($external);
        } catch (RuntimeException $e) {
            $rejected = true;
        }
        $this->verify($rejected && $this->remote->get($collisionHref)->getHeaderLine('ETag') === $externalTag,
            'External projection could be edited.');
        $rejected = false;
        try {
            $this->caldav_sync->delete_event($this->provider, $collisionUid, $externalTag);
        } catch (RuntimeException $e) {
            $rejected = true;
        }
        $this->verify($rejected && $this->remote->get($collisionHref)->getHeaderLine('ETag') === $externalTag,
            'External DAV resource could be deleted.');
        // Administrative reschedule to a free slot resolves only the EA appointment.
        $appointment = $this->appointments_model->find($id);
        $appointment['start_datetime'] = $this->day(5, '15:00:00');
        $appointment['end_datetime'] = $this->day(5, '15:30:00');
        $this->appointments_model->save($appointment);
        $this->sync();
        $this->verify($this->caldav_sync->get_event($this->provider, $uid)['start_datetime'] === $this->day(5, '15:00:00') &&
            Caldav_journal::row($this->provider, $id)['state'] === 'clean' &&
            $this->remote->get($collisionHref)->getHeaderLine('ETag') === $externalTag,
            'Administrative rescheduling failed or modified the external event.');
        $this->remove($collisionHref);
        $this->sync();
        $this->passed('Real overlap is scoped, external event is read-only, administrator can select a free slot');

        // A local cancellation conflicting with a newer Baikal revision removes only the EA-owned mirror.
        $deleteId = $this->appointments_model->save([
            'start_datetime' => $this->day(16, '10:00:00'), 'end_datetime' => $this->day(16, '10:30:00'),
            'id_users_provider' => $this->provider['id'], 'id_users_customer' => $customer['id'],
            'id_services' => $service['id'], 'notes' => 'CI delete conflict',
        ]);
        $this->sync();
        $toDelete = $this->appointments_model->find($deleteId);
        $deleteUid = $toDelete['id_caldav_calendar'];
        $this->move(rawurlencode($deleteUid) . '.ics', $this->day(16, '11:00:00'), $this->day(16, '11:30:00'));
        $this->appointments_model->delete($deleteId);
        $this->synchronization->sync_appointment_deleted($toDelete, $this->provider);
        $this->sync();
        $this->verify($this->caldav_sync->get_event($this->provider, $deleteUid) === null &&
            Caldav_journal::row($this->provider, $deleteId)['state'] === 'deleted', 'Owned cancellation reconciliation failed.');
        $this->passed('Explicit local cancellation automatically removes only the owned mirror after revision check');

        setting(['owavi_remote_cancel_'.$this->provider['id']=>'','customer_notifications'=>'0']);
        $edit = $this->appointments_model->find($id);
        $edit['notes']='Last local edit';
        $this->appointments_model->save($edit);
        $this->remove($href);
        $this->sync();
        $this->sync();
        $archive = $this->db->get_where('cancellation_history',['appointment_id'=>$id])->row_array();
        $this->verify(!$this->appointments_model->get(['id'=>$id]) && $archive &&
            json_decode($archive['snapshot'],true)['notes']===$edit['notes'] &&
            !$this->caldav_sync->get_event_revision($this->provider,$uid),'Queued local change resurrected a deleted appointment.');
        Cancellation_history::purge($archive);
        $this->passed('Confirmed Baikal removal wins over a queued edit and legacy opt-out, preserving only a recoverable archive');

        $localId=$this->appointments_model->save([
            'id_users_provider'=>$this->provider['id'],'id_users_customer'=>$customer['id'],'id_services'=>$service['id'],
            'start_datetime'=>$this->day(5,'17:00:00'),'end_datetime'=>$this->day(5,'17:30:00')]);
        $this->sync();
        $appointment=$this->appointments_model->find($localId);
        $this->appointments_model->delete($localId);
        $this->synchronization->sync_appointment_deleted($appointment,$this->provider);
        $this->sync();
        $this->verify(!$this->caldav_sync->get_event_revision($this->provider,$appointment['id_caldav_calendar']) &&
            !$this->appointments_model->get(), 'Deleted appointment reappeared.');
        $this->passed('EA deletion removes remote appointment and does not recreate it');
        $this->notificationFlow($service, $customer);
    }

    /** Test real SMTP against isolated Mailpit, with a deterministic worker clock. */
    private function notificationFlow(array $service, array $customer): void
    {
        // The isolated HTTP and Chromium phases share one loopback IP. Reset only
        // their fixture rate-limit counters between scenarios; do not change app limits.
        $this->load->driver('cache', ['adapter' => 'file']);
        $this->cache->delete('rate_limit_key_127.0.0.1');
        $this->cache->delete('rate_limit_tmp_127.0.0.1');
        $mail = new Client(['base_uri' => 'http://127.0.0.1:8025/', 'timeout' => 10]);
        $messages = function () use ($mail): array {
            return json_decode((string) $mail->get('api/v1/messages')->getBody(), true, 512, JSON_THROW_ON_ERROR)['messages'] ?? [];
        };
        $job = fn(int $id) => $this->db->get_where('appointment_notification_outbox', ['appointment_id' => $id])->row_array();
        setting(['customer_notifications' => '1', 'company_email' => 'ea-ci@example.org',
            'company_name' => 'EA CI']);
        $this->providers_model->set_setting((int) $this->provider['id'], 'notifications', '1');
        $this->provider = $this->providers_model->find($this->provider['id']);
        $id = Appointment_notification_outbox::withIntent('save', false, '', fn() => $this->appointments_model->save([
            'start_datetime' => $this->day(25, '10:00:00'), 'end_datetime' => $this->day(25, '10:30:00'),
            'id_users_provider' => $this->provider['id'], 'id_users_customer' => $customer['id'],
            'id_services' => $service['id'], 'notes' => 'Notification fixture',
        ]));
        $this->verify($job($id)['state'] === 'waiting', 'Notification intent was not committed with the appointment.');
        $this->sync();
        $t = time();
        $before = count($messages());
        // Outlook can become occupied after the appointment was saved. No
        // confirmation until its latest cached occupancy is clear again.
        $feed = $this->calendar('notification-outlook-ci', $this->day(25, '10:00:00'), $this->day(25, '10:30:00'));
        Outlook_calendar_store::connect($this->provider, 'https://outlook.office365.com/owa/calendar/disposable-notify/calendar.ics',
            fn($link, $from, $to, $zone) => Ics_busy_source::parse($feed, $from, $to, $zone));
        Appointment_notification_outbox::process($t);
        $this->verify($job($id)['state'] === 'waiting' && count($messages()) === $before,
            'New Outlook conflict did not postpone notification.');
        Outlook_calendar_store::disconnect($this->provider); // fixture only
        Appointment_notification_outbox::process($t);
        Appointment_notification_outbox::process($t + 29);
        $this->verify(count($messages()) === $before && $job($id)['state'] === 'verified',
            'A message was sent before the verified delay.');
        Appointment_notification_outbox::process($t + 30);
        $first = $messages();
        $this->verify($job($id)['state'] === 'sent' && count($first) > $before,
            'No real SMTP delivery occurred for the verified appointment.');
        // The private read-only feed works without an authenticated back-office session.
        $anonymousFeed = new Client(['timeout' => 20, 'http_errors' => false, 'allow_redirects' => false]);
        $post = $this->webPost;
        $remoteBeforeFeed = $this->events();
        $generated = $post('caldav_settings/subscription', ['provider_id' => $this->provider['id'], 'action' => 'rotate']);
        $this->verify(str_starts_with($generated['url'], 'http://127.0.0.1:8082/'), 'Unexpected subscription origin.');
        $response = $anonymousFeed->get($generated['url']);
        $icsBody = (string) $response->getBody();
        $this->verify($response->getStatusCode() === 200 && str_contains($response->getHeaderLine('Content-Type'), 'text/calendar') &&
            str_contains($icsBody, 'BEGIN:VEVENT') && str_contains($icsBody, 'SUMMARY:Rendez-vous - Easy!Appointments') &&
            !str_contains($icsBody, $customer['email']) && !str_contains($icsBody, 'Notification fixture') &&
            !str_contains($icsBody, 'ATTENDEE') && !str_contains($icsBody, 'VALARM'), 'Private subscription did not return an anonymized calendar.');
        $parsed = \Sabre\VObject\Reader::read($icsBody);
        $this->verify(count($parsed->select('VEVENT')) > 0, 'Subscription is not valid iCalendar.');
        $this->verify($anonymousFeed->get(preg_replace('/token=[a-f0-9]+/', 'token=' . str_repeat('0', 64), $generated['url']))->getStatusCode() === 404,
            'Invalid subscription token was accepted.');
        $this->verify($anonymousFeed->head($generated['url'])->getStatusCode() === 200, 'HEAD on valid subscription failed.');
        $this->verify($anonymousFeed->post($generated['url'])->getStatusCode() >= 400, 'Subscription accepted an unsafe write.');
        $secondLink = $post('caldav_settings/subscription', ['provider_id' => $this->provider['id'], 'action' => 'rotate'])['url'];
        $this->verify($anonymousFeed->get($generated['url'])->getStatusCode() === 404 &&
            $anonymousFeed->get($secondLink)->getStatusCode() === 200, 'Subscription rotation failed.');
        $post('caldav_settings/subscription', ['provider_id' => $this->provider['id'], 'action' => 'revoke']);
        $this->verify($anonymousFeed->get($secondLink)->getStatusCode() === 404 && $this->events() === $remoteBeforeFeed,
            'Revocation failed or feed modified remote calendar.');
        $this->passed('Private ICS GET/HEAD, anonymization, invalid token rejection, rotation/revocation, no writes');
        $appointment = $this->appointments_model->find($id);
        $providerMessage = null;
        $customerMessage = null;
        foreach ($first as $message) {
            foreach ($message['To'] ?? [] as $recipient) {
                if (strcasecmp($recipient['Address'] ?? '', $customer['email']) === 0) {
                    $customerMessage = $message;
                }
                if (strcasecmp($recipient['Address'] ?? '', $this->provider['email']) === 0) {
                    $providerMessage = $message;
                }
            }
        }
        $this->verify($customerMessage !== null && $providerMessage !== null, 'Missing customer or provider message in Mailpit.');
        $providerBody = json_decode((string) $mail->get('api/v1/message/' . $providerMessage['ID'])->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->verify(str_contains(($providerBody['HTML'] ?? '') . ($providerBody['Text'] ?? ''), 'calendar/reschedule/' . $appointment['hash']) &&
            empty($providerBody['Attachments']), 'Provider email missing management link or contains duplicate calendar attachment.');
        $body = json_decode((string) $mail->get('api/v1/message/' . $customerMessage['ID'])->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $this->verify(!empty($body['Attachments']), 'Customer calendar invitation missing.');
        require_once APPPATH.'libraries/Appointment_calendar.php';
        $icsLink=trusted_site_url('booking_confirmation/calendar/'.$appointment['hash']);
        $draft=Appointment_calendar::google($appointment,$this->provider,$service);
        $expected=Appointment_calendar::filename($appointment,$this->provider,$this->customers_model->find($appointment['id_users_customer']));
        $attachment=array_change_key_case($body['Attachments'][0],CASE_LOWER);
        $this->verify(count($body['Attachments'])===1 && ($attachment['filename']??'')===$expected,
            'Mailpit customer ICS filename mismatch. Keys: '.implode(',',array_keys($attachment)));
        foreach ([$body['Text'],html_entity_decode($body['HTML'],ENT_QUOTES|ENT_HTML5,'UTF-8')] as $part) {
            $this->verify(str_contains($part,$icsLink) && str_contains($part,$draft) &&
                !str_contains($draft,$appointment['hash']) && !str_contains($draft,'add='),'Missing or unsafe calendar links.');
        }
        $fromMail=$anonymousFeed->get($icsLink);
        $this->verify($fromMail->getStatusCode()===200 &&
            'Content-Disposition: '.$fromMail->getHeaderLine('Content-Disposition')===Appointment_calendar::disposition($expected)
            && !str_contains($providerBody['HTML'],$icsLink) && !str_contains($providerBody['HTML'],'calendar.google.com/calendar/render'),
            'Individual calendar download vs. email attachment mismatch.');
        $this->passed('Customer Mailpit attachment and anonymous download names match, safe Google draft in both alternatives, provider unchanged');

        $this->verify(str_contains(($body['HTML'] ?? '') . ($body['Text'] ?? ''), 'booking/reschedule/' . $appointment['hash']),
            'Customer management link missing from delivered email.');
        foreach ([[$body,'booking'],[$providerBody,'calendar']] as [$messageBody,$route]) {
            $url=$route.'/reschedule/'.$appointment['hash'];
            $this->verify(str_contains($messageBody['HTML'],$url) && str_contains($messageBody['Text'],$url)
                && !str_contains($messageBody['HTML'],'cid:logo') && !str_contains($messageBody['Text'],'@media')
                && !str_contains($messageBody['HTML'],'>Booked<'),'Rendered appointment alternatives or routing failed.');
        }
        $this->passed('Mailpit HTML and text letters include the proper management links without a remote logo');
        $this->passed('Verified delay: no mail before 30 seconds; real SMTP email contains customer management link');

        // Use the actual emailed link and public HTTP endpoints, without a back-office session.
        $link = trusted_site_url('booking/reschedule/' . $appointment['hash']);
        $this->verify(str_contains(($body['HTML'] ?? '') . ($body['Text'] ?? ''), $link) &&
            str_starts_with($link, 'http://127.0.0.1:8082/'), 'Email did not contain the isolated HTTP link.');
        $web = new Client(['base_uri' => 'http://127.0.0.1:8082/index.php/', 'cookies' => true,
            'timeout' => 20, 'http_errors' => false]);
        $this->provider['settings']['working_plan'] = json_encode(array_fill_keys(
            ['monday','tuesday','wednesday','thursday','friday','saturday','sunday'],
            ['start' => '08:00', 'end' => '18:00', 'breaks' => []]), JSON_THROW_ON_ERROR);
        $this->providers_model->save($this->provider);
        setting(['disable_booking' => '0', 'require_captcha' => '0', 'display_terms_and_conditions' => '0',
            'display_privacy_policy' => '0']);
        if (getenv('EA_BROWSER_TEST') === '1') {
            passthru('node ' . escapeshellarg(FCPATH . 'tests/Integration/Baikal/browser-booking-slots.cjs') .
                ' ' . escapeshellarg(substr($this->day(26), 0, 10)), $exit);
            $this->verify($exit === 0, 'Mobile browser booking slots failed.');
        }
        $page = $web->get($link);
        $this->verify($page->getStatusCode() === 200 && str_contains((string) $page->getBody(), $appointment['hash']),
            'Customer management page did not open from the email.');
        // Multiple public edits coalesce; actual external overlap prevents the confirmation.
        setting(['owavi_mirotalk_enabled' => '1', 'owavi_mirotalk_base' => 'https://video.example.invalid',
            'owavi_mirotalk_service_' . $service['id'] => 'choice']);
        $room = null;
        foreach (['11', '12'] as $hour) {
            $appointment['start_datetime'] = $this->day(25, $hour . ':00:00');
            $appointment['end_datetime'] = $this->day(25, $hour . ':30:00');
            $response = $web->post('booking/register', ['form_params' => ['post_data' => [
                'appointment' => $appointment, 'customer' => $customer, 'manage_mode' => '1',
                'appointment_hash' => $appointment['hash'], 'meeting_format' => 'video',
            ]]]);
            $result = json_decode((string) $response->getBody(), true);
            $this->verify($response->getStatusCode() === 200 && (int) ($result['appointment_id'] ?? 0) === $id,
                'Public rescheduling failed: HTTP ' . $response->getStatusCode() . ' ' . substr((string) $response->getBody(), 0, 1000));
            $updated = $this->appointments_model->find($id);
            $this->verify($updated['start_datetime'] === $appointment['start_datetime'],
                'Public rescheduling did not update the appointment.');
            $this->verify(str_starts_with($updated['meeting_link'], 'https://video.example.invalid/join?room=owavi-') &&
                (!$room || $room === $updated['meeting_link']), 'MiroTalk meeting room missing or changed upon reschedule.');
            $room = $updated['meeting_link'];
        }
        $confirmation = $web->get('booking_confirmation/of/' . $appointment['hash']);
        $this->verify($confirmation->getStatusCode() === 200 && str_contains((string) $confirmation->getBody(), 'download-appointment-ics') &&
            !str_contains((string) $confirmation->getBody(), 'Powered by'), 'Confirmation page missing ICS or retains branding.');
        $download = $web->get('booking_confirmation/calendar/' . $appointment['hash']);
        $afterMove=Appointment_calendar::filename($updated,$this->provider,$this->customers_model->find($updated['id_users_customer']));
        $this->verify($afterMove!==$expected &&
            'Content-Disposition: '.$download->getHeaderLine('Content-Disposition')===Appointment_calendar::disposition($afterMove),
            'Stale ICS filename after move.');
        $downloadBody = (string) $download->getBody();
        $this->verify($download->getStatusCode() === 200 && str_contains($download->getHeaderLine('Content-Type'), 'text/calendar') &&
            str_contains($downloadBody, 'BEGIN:VEVENT') && !str_contains($downloadBody, 'ATTENDEE') &&
            !str_contains($downloadBody, $customer['email']) &&
            $web->get('booking_confirmation/calendar/000000000000')->getStatusCode() === 404,
            'Single appointment ICS download failed or disclosed another record.');
        $this->verify((string) Reader::read($downloadBody)->VEVENT->DTSTART === $this->utc($appointment['start_datetime']),
            'Single appointment download timezone mismatch.');
        setting(['owavi_mirotalk_enabled' => '0']);
        $this->passed('Customer can open the emailed link and reschedule twice via the public HTTP endpoint; stable MiroTalk link and private individual ICS');
        $this->sync();
        $this->put('notification-conflict.ics', $this->calendar('notification-conflict-ci',
            $this->day(25, '12:00:00'), $this->day(25, '13:00:00')));
        $this->sync(false, 'manual review');
        Appointment_notification_outbox::process($t + 45);
        $this->verify($job($id)['state'] === 'waiting' && count($messages()) === count($first),
            'Conflicting appointment triggered an email.');
        $this->remove('notification-conflict.ics');
        $this->sync();
        Appointment_notification_outbox::process($t + 60);
        Appointment_notification_outbox::process($t + 89);
        $this->verify(count($messages()) === count($first), 'A stale or early update was sent.');
        Appointment_notification_outbox::process($t + 90);
        $second = count($messages());
        $this->verify($job($id)['state'] === 'sent' && $second > count($first),
            'Latest verified update was not sent.');
        Appointment_notification_outbox::process($t + 105);
        $this->verify(count($messages()) === $second, 'Repeated worker execution duplicated the email.');
        $this->passed('Coalesced updates stay unsent during real conflict, then deliver after a fresh verification');

        $appointment = $this->appointments_model->find($id);
        $uid = $appointment['id_caldav_calendar'];
        $refused = $web->get('booking_cancellation/of/' . $appointment['hash']);
        $this->verify($refused->getStatusCode() === 403 && $this->appointments_model->find($id),
            'Cancellation was allowed through an unsafe GET.');
        $cancelled = $web->post('booking_cancellation/of/' . $appointment['hash'],
            ['form_params' => ['cancellation_reason' => 'CI cancellation']]);
        $this->verify($cancelled->getStatusCode() === 200 && !$this->appointments_model->get(['id' => $id]),
            'Public cancellation failed: HTTP ' . $cancelled->getStatusCode());
        $this->verify($job($id)['state'] === 'waiting' && count($messages()) === $second,
            'Public cancellation sent email immediately rather than queuing it.');
        $this->sync();
        $this->verify($this->caldav_sync->get_event_revision($this->provider, $uid) === null,
            'Cancellation did not remove the owned mirror.');
        Appointment_notification_outbox::process($t + 135);
        Appointment_notification_outbox::process($t + 165);
        $this->verify($job($id)['state'] === 'sent' && $job($id)['snapshot'] === null && count($messages()) > $second,
            'Verified cancellation email not sent or retained sensitive snapshot.');
        $this->passed('Customer cancels via POST from the emailed link; verified DAV deletion precedes SMTP delivery');

        // Real remote rescheduling and deletion: verified ownership, two independent reads, SMTP.
        $pid = (int) $this->provider['id'];
        $post('caldav_settings/identity', ['provider_id' => $pid, 'ea_name' => 'OWAVI RDV',
            'baikal_name' => 'Personnel CI', 'title_format' => 'service_client']);
        $remoteId = Appointment_notification_outbox::withIntent('save', false, '', fn() => $this->appointments_model->save([
            'start_datetime' => $this->day(27, '10:00:00'), 'end_datetime' => $this->day(27, '10:30:00'),
            'id_users_provider' => $pid, 'id_users_customer' => $customer['id'], 'id_services' => $service['id'],
        ]));
        $this->sync();
        $remoteLocal = $this->appointments_model->find($remoteId);
        $remoteUid = $remoteLocal['id_caldav_calendar'];
        $remoteHref = rawurlencode($remoteUid) . '.ics';
        $mirror = Reader::read((string) $this->remote->get($remoteHref)->getBody())->VEVENT;
        $this->verify(str_contains((string) $mirror->SUMMARY, 'OWAVI RDV') &&
            str_contains((string) $mirror->SUMMARY, $customer['first_name']) &&
            !isset($mirror->ATTENDEE) && !isset($mirror->ORGANIZER) && !isset($mirror->VALARM),
            'DAV mirror title or invitation isolation failed.');
        $moves = fn()=>$this->db->where('appointment_id',$remoteId)->order_by('id','ASC')->get('move_history')->result_array();
        $this->db->update('users',['email'=>''],['id'=>$customer['id']]);
        $this->move($remoteHref,$this->day(27,'12:00:00'),$this->day(27,'12:30:00'));
        $this->sync();
        $this->sync();
        $log=(string)($this->webGet)('deleted_appointments',['tab'=>'moves'])->getBody();
        $this->verify(count($moves())===1 && $moves()[0]['mail']==='no_address' &&
            $moves()[0]['old_start']===$this->day(27,'10:00:00') && $moves()[0]['new_start']===$this->day(27,'12:00:00') &&
            str_contains($log,'data-move="'.$moves()[0]['id'].'"') && !str_contains($log,$remoteUid) &&
            (str_contains($log,'another way') || str_contains($log,'autre moyen')), 'Missing contact guidance or duplicate move history.');
        $this->db->update('users',['email'=>$customer['email']],['id'=>$customer['id']]);
        $this->move($remoteHref, $this->day(27, '14:00:00'), $this->day(27, '14:30:00'));
        $this->sync();
        $this->verify($this->appointments_model->find($remoteId)['start_datetime'] === $this->day(27, '14:00:00') &&
            (bool) $job($remoteId)['manage_mode'] && $job($remoteId)['state'] === 'waiting', 'External move did not queue an update.');
        $customerCount = function () use ($messages, $customer): int {
            return count(array_filter($messages(), fn($message) => count(array_filter($message['To'] ?? [],
                fn($recipient) => strcasecmp($recipient['Address'] ?? '', $customer['email']) === 0)) > 0));
        };
        $beforeMoveCustomer = $customerCount();
        $beforeMove = count($messages());
        Appointment_notification_outbox::process($t + 200);
        Appointment_notification_outbox::process($t + 230);
        $this->verify($job($remoteId)['state'] === 'sent' && count($messages()) > $beforeMove && $customerCount() === $beforeMoveCustomer + 1, 'External move did not send its email.');
        $this->verify(count($moves())===2 && $moves()[0]['mail']==='superseded' &&
            $moves()[1]['mail']==='accepted' && $moves()[1]['attempt_at'] && $moves()[1]['old_start']===$this->day(27,'12:00:00') &&
            $moves()[1]['new_start']===$this->day(27,'14:00:00') && $job($remoteId)['move_id']==$moves()[1]['id'],
            'Delivery outcome attributed to wrong displacement.');
        $remoteLetters=array_values(array_filter($messages(),fn($m)=>in_array($customer['email'],array_column($m['To'],'Address'),true)));
        $receivedMove=json_decode((string)$mail->get('api/v1/message/'.$remoteLetters[0]['ID'])->getBody(),true);
        $this->verify(str_contains($receivedMove['HTML'],'<del ') && str_contains($receivedMove['Text'],'booking/reschedule/'),
            'Missing previous slot in Baikal reschedule letter.');
        $this->passed('Baikal move: comparison in delivered HTML and text');
        $this->passed('Baikal move history: old/new slots, no-address guidance, no duplicate, one customer SMTP receipt for latest change');
        $this->remove($remoteHref);
        $beforeDelete = count($messages());
        $beforeDeleteCustomer = $customerCount();
        $this->sync();
        $this->verify(!$this->appointments_model->get(['id' => $remoteId]) &&
            Caldav_journal::row($this->provider, $remoteId)['reason'] === 'remote_cancel_confirmed' &&
            $job($remoteId)['state'] === 'waiting' && $job($remoteId)['kind'] === 'delete' &&
            count($messages()) === $beforeDelete, 'Confirmed remote cancellation was not atomic.');
        Appointment_notification_outbox::process($t + 260);
        Appointment_notification_outbox::process($t + 290);
        $afterDelete = count($messages());
        $this->verify($job($remoteId)['state'] === 'sent' && $afterDelete > $beforeDelete && $customerCount() === $beforeDeleteCustomer + 1,
            'No SMTP cancellation after verified remote deletion.');
        $this->sync();
        Appointment_notification_outbox::process($t + 320);
        $this->verify(count($messages()) === $afterDelete && !$this->appointments_model->get(['id' => $remoteId]),
            'Remote cancellation was reimported or notification duplicated.');

        // STATUS:CANCELLED also works; the resource may remain on Baikal and must not be deleted or reimported.
        $statusId = $this->appointments_model->save([
            'start_datetime' => $this->day(28, '10:00:00'), 'end_datetime' => $this->day(28, '10:30:00'),
            'id_users_provider' => $pid, 'id_users_customer' => $customer['id'], 'id_services' => $service['id'],
        ]);
        $this->sync();
        $statusUid = $this->appointments_model->find($statusId)['id_caldav_calendar'];
        $statusHref = rawurlencode($statusUid) . '.ics';
        $original = $this->remote->get($statusHref);
        $cancelledIcs = Reader::read((string) $original->getBody());
        $cancelledIcs->VEVENT->STATUS = 'CANCELLED';
        $this->put($statusHref, $cancelledIcs->serialize(), $original->getHeaderLine('ETag'));
        $cancelledTag = $this->remote->get($statusHref)->getHeaderLine('ETag');
        $this->sync();
        $beforeStatusMail = count($messages());
        Appointment_notification_outbox::process($t + 350);
        Appointment_notification_outbox::process($t + 380);
        $this->verify(!$this->appointments_model->get(['id' => $statusId]) && $job($statusId)['state'] === 'sent' &&
            count($messages()) > $beforeStatusMail && $this->remote->get($statusHref)->getHeaderLine('ETag') === $cancelledTag,
            'STATUS cancellation failed or modified the remote resource.');
        $this->remove($statusHref); // disposable fixture cleanup only

        // Batch safety: a second successful cycle confirms a group disappearance without manual conflicts.
        $batch = [];
        foreach ([29,30,31,32] as $day) {
            $batch[] = $this->appointments_model->save([
                'start_datetime' => $this->day($day, '10:00:00'), 'end_datetime' => $this->day($day, '10:30:00'),
                'id_users_provider' => $pid, 'id_users_customer' => $customer['id'], 'id_services' => $service['id'],
            ]);
        }
        $this->sync();
        foreach ($batch as $batchId) {
            $record = $this->appointments_model->find($batchId);
            $this->remove(rawurlencode($record['id_caldav_calendar']) . '.ics');
        }
        $beforeBatch = count($messages());
        $this->sync();
        $this->verify(count($messages())===$beforeBatch,'Sync should not contact SMTP.');
        $historyRow=fn($id)=>$this->db->get_where('cancellation_history',['appointment_id'=>$id])->row_array();
        $historyUrl='deleted_appointments/apply';
        $eraseHistory=fn($id)=>$post($historyUrl,['action'=>'purge','appointment_id'=>$id,'confirm'=>'purge-'.$id]);
        foreach ($batch as $batchId) {
            $this->verify(!$this->appointments_model->get(['id'=>$batchId]) && $historyRow($batchId) &&
                $job($batchId)['state']==='waiting','Batch did not resolve automatically.');
            $eraseHistory($batchId);
            $this->verify(!$job($batchId) && !$historyRow($batchId) && !Caldav_journal::row($this->provider,$batchId),
                'Discarding pending cancellation failed.');
        }
        $this->passed('STATUS:CANCELLED left unchanged, four deletions rechecked without conflict, queued messages can be discarded');
        $statusResponse = ($this->webGet)('caldav_settings/status', ['provider_id' => $pid]);
        $shown = json_decode((string) $statusResponse->getBody(), true);
        $this->verify(in_array($remoteId, array_column($shown['remote_cancellations'], 'appointment_id'), true) &&
            in_array($statusId, array_column($shown['remote_cancellations'], 'appointment_id'), true), 'Received cancellation history missing.');
        $this->cache->delete('rate_limit_key_127.0.0.1');
        $this->cache->delete('rate_limit_tmp_127.0.0.1');
        $page=($this->webGet)('deleted_appointments');
        $html=(string)$page->getBody();
        $this->verify($page->getStatusCode()===200 && str_contains($html,'data-booking="'.$remoteId.'"') &&
            $historyRow($remoteId)['mail']==='accepted' && !empty($historyRow($remoteId)['attempt_at']) &&
            !str_contains($html,$remoteLocal['hash']) && !str_contains($html,$remoteUid) &&
            ($this->webGet)($historyUrl)->getStatusCode()===405,'Missing private history or SMTP evidence.');
        preg_match('/data-booking="'.$remoteId.'" data-revision="([0-9a-f]{64})"/',$html,$match);
        $restore=['action'=>'restore','appointment_id'=>$remoteId,'confirm'=>'restore-'.$remoteId,'revision'=>$match[1]??'',
            'when'=>substr($this->day(26,'15:00:00'),0,10).'T15:00','notes'=>'Restored at a new time'];
        $this->verify(($this->guardedPost)($historyUrl,array_replace($restore,['confirm'=>'']))->getStatusCode()===400,
            'Unconfirmed restore accepted.');
        $this->put('history-block.ics',$this->calendar('history-block',$this->day(26,'14:30:00'),$this->day(26,'16:00:00')));
        $blockedResponse=($this->guardedPost)($historyUrl,$restore);
        $this->verify($blockedResponse->getStatusCode()===409 &&
            str_contains((string)$blockedResponse->getBody(),'slot') && !$historyRow($remoteId)['restored_id'],
            'Occupied restoration did not refuse the slot: '.substr((string)$blockedResponse->getBody(),0,140));
        $this->remove('history-block.ics');
        $restoredId=$post($historyUrl,$restore)['restored'];
        $this->verify($restoredId!==$remoteId && $this->appointments_model->find($restoredId)['notes']===$restore['notes'] &&
            $this->appointments_model->find($restoredId)['hash']!==$remoteLocal['hash'] && $job($restoredId)['kind']==='save' &&
            ($this->guardedPost)($historyUrl,$restore)->getStatusCode()===409,'History restore replay or identity reuse.');
        $this->sync();
        $this->verify($this->appointments_model->find($restoredId)['id_caldav_calendar']!==$remoteUid &&
            !$this->caldav_sync->get_event_revision($this->provider,$remoteUid),'Restoration reused old DAV identity.');
        $eraseHistory($remoteId);
        $this->verify(!$moves() && !$historyRow($remoteId) && !$job($remoteId) && !Caldav_journal::row($this->provider,$remoteId) &&
            !$this->db->where('appointment_id',$remoteId)->count_all_results('mail_attempts') &&
            $this->appointments_model->find($restoredId),'Purge damaged restored appointment or left delivery data.');
        $this->appointments_model->delete($restoredId);
        $this->sync();
        $this->passed('One-cycle cancellation, customer SMTP trace, refusal of occupied slot, edited restore with fresh UID, replay protection, permanent local purge');
        $createHistory=fn($day)=>$this->appointments_model->save([
            'id_users_provider'=>$pid,'id_users_customer'=>$customer['id'],'id_services'=>$service['id'],
            'start_datetime'=>$this->day($day,'16:00:00'),'end_datetime'=>$this->day($day,'16:30:00')]);
        $without=$createHistory(24);
        $this->sync();
        $this->remove(rawurlencode($this->appointments_model->find($without)['id_caldav_calendar']).'.ics');
        Caldav_journal::review($this->provider,$this->appointments_model->find($without),'remote_cancelled_or_missing');
        $this->db->update('users',['email'=>''],['id'=>$customer['id']]);
        $this->sync();
        $this->verify(!$this->appointments_model->get(['id'=>$without]) && $historyRow($without)['mail']==='no_address' &&
            !$job($without),'Missing customer email or old conflict prevented cancellation.');
        $this->db->update('users',['email'=>$customer['email']],['id'=>$customer['id']]);
        $historyHtml=(string)($this->webGet)('deleted_appointments')->getBody();
        preg_match('/data-booking="'.$without.'" data-revision="([0-9a-f]{64})"/',$historyHtml,$match);
        $retry=['action'=>'notify','appointment_id'=>$without,'confirm'=>'notify-'.$without,'revision'=>$match[1]??''];
        $this->verify(str_contains($historyHtml,'id="notify-'.$without.'"'),'Corrected recipient action missing.');
        $post($historyUrl,$retry);
        $this->verify($historyRow($without)['mail']==='accepted' &&
            ($this->guardedPost)($historyUrl,$retry)->getStatusCode()===409,'Correction was not delivered once.');
        $this->passed('Explicit customer notification after address repair, no double send');
        $silentId=$createHistory(24);
        $this->sync();
        $this->remove(rawurlencode($this->appointments_model->find($silentId)['id_caldav_calendar']).'.ics');
        setting(['customer_notifications'=>'0']);
        $this->sync();
        $this->verify(!$this->appointments_model->get(['id'=>$silentId]) && $historyRow($silentId)['mail']==='disabled' &&
            !$job($silentId),'Notifications disabled should not block cancellation.');
        setting(['customer_notifications'=>'1']);
        $failedId=$createHistory(24);
        $this->sync();
        $this->remove(rawurlencode($this->appointments_model->find($failedId)['id_caldav_calendar']).'.ics');
        $this->sync();
        Appointment_notification_outbox::process($t+390);
        Appointment_notification_outbox::process($t+421,static function() {throw new RuntimeException('Simulated mail failure');});
        $this->verify(!$this->appointments_model->get(['id'=>$failedId]) && $job($failedId)['state']==='uncertain',
            'Failed delivery resurrected appointment.');
        $eraseHistory($failedId);
        $this->verify(!$historyRow($failedId) && !$job($failedId),'Uncertain mail blocked purge.');
        $this->passed('Old verified conflict automatically cleared with no email, disabled mail nonblocking, uncertain job purged');
        $this->passed('Named DAV mirror without invitations, remote move and two-read cancellation delivered verified SMTP once');

        // Isolated fixture: direct conflict cancellation, then a confirmed bulk action.
        $this->cache->delete('rate_limit_key_127.0.0.1');
        $this->cache->delete('rate_limit_tmp_127.0.0.1');
        $new = fn($day, $hour) => $this->appointments_model->save([
            'id_users_provider' => $pid, 'id_users_customer' => $customer['id'], 'id_services' => $service['id'],
            'start_datetime' => $this->day($day, $hour . ':00:00'), 'end_datetime' => $this->day($day, $hour . ':30:00'),
        ]);
        $conflictId = $new(29, '09');
        $this->sync();
        $conflictRecord = $this->appointments_model->find($conflictId);
        Caldav_journal::review($this->provider,$conflictRecord,'external_overlap');
        $conflictResult = ($this->webGet)('caldav/conflicts/' . $pid);
        $conflictRows = json_decode((string) $conflictResult->getBody(), true)['conflicts'];
        $this->verify(in_array($conflictId, array_column(array_filter($conflictRows, fn($r) => $r['can_cancel']), 'appointment_id'), true),
            'Owned conflict does not offer cancellation.');
        $post('calendar/delete_appointment', ['appointment_id' => $conflictId, 'notify_users' => '1', 'cancellation_reason' => '']);
        $this->verify(!$this->appointments_model->get(['id' => $conflictId]) && $job($conflictId)['kind'] === 'delete',
            'Direct owned conflict cancellation did not enqueue a notification.');
        $this->sync();
        $futureId = $new(30, '09');
        $pastId = $new(-1, '09');
        $this->put('maintenance-external.ics', $this->calendar('maintenance-external', $this->day(30,'11:00:00'), $this->day(30,'12:00:00')));
        $this->sync();
        $externalRevision = $this->remote->get('maintenance-external.ics')->getHeaderLine('ETag');
        $guard = ($this->guardedPost)('customers/destroy', ['customer_id'=>$customer['id']]);
        $this->verify($guard->getStatusCode() >= 400 && $this->customers_model->find($customer['id']) &&
            $this->appointments_model->find($futureId), 'Individual delete must reject linked customers.');
        $export = $post('data_maintenance/archive', ['action'=>'export']);
        $this->verify($export['customers'] > 0 && $export['appointments'] >= 2 &&
            $export['appointments'] === count($this->appointments_model->get()), 'Snapshot missed a booking.');
        $preview = $post('data_maintenance/archive', ['action'=>'preview', 'payload'=>$export['payload']]);
        $this->verify(!$preview['customers'] && !$preview['appointments'] && in_array('booking',$preview['reasons'],true),
            'Existing rows were not recognized or open booking was ignored.');
        if (getenv('EA_BROWSER_TEST') === '1') {
            passthru('node ' . escapeshellarg(FCPATH . 'tests/Integration/Baikal/browser-archive.cjs'), $exit);
            $this->verify($exit === 0, 'Encrypted import/export UI failed.');
        }
        $identity = ['provider_id'=>$pid];
        $this->verify(($this->guardedPost)('calendar/provider_agenda',['provider_id'=>0])->getStatusCode() === 403,
            'Invalid provider accepted by agenda.');
        $this->verify(($this->guardedPost)('calendar/provider_agenda',$identity+['action'=>'edit','appointment_id'=>0])->getStatusCode() >= 400,
            'Missing booking exposed by agenda.');
        $list = $post('calendar/provider_agenda',$identity);
        $futureList = $post('calendar/provider_agenda',$identity+['period'=>'future']);
        $pastList = $post('calendar/provider_agenda',$identity+['period'=>'past']);
        $this->verify($list['counts']['all'] === $export['appointments'] &&
            in_array($futureId,array_column($futureList['rows'],'id')) && in_array($pastId,array_column($pastList['rows'],'id'))
            && !str_contains(json_encode($list),'maintenance-external') && !isset($list['rows'][0]['hash']),
            'List missed bookings, contained external content, or disclosed a capability.');
        $detail = $post('calendar/provider_agenda',$identity+['action'=>'detail','appointment_id'=>$futureId]);
        $edit = $post('calendar/provider_agenda',$identity+['action'=>'edit','appointment_id'=>$futureId]);
        $this->verify($detail['detail']['email'] === $customer['email'] && (int) $edit['appointment']['id'] === $futureId &&
            !isset($edit['appointment']['hash']), 'Scoped detail and edit views failed.');
        $bulk = ['kind'=>'calendar']+$identity;
        $previewCalendar = fn() => $post('data_maintenance/preview',$bulk)['plan'];
        $executeCalendar = fn($preview) => $post('data_maintenance/execute',$bulk+[
            'fingerprint'=>$preview['fingerprint'],'confirmation'=>$preview['phrase']]);
        // Exercise local-only repair of a known owned mirror and reject any guess.
        $link = Caldav_journal::row($this->provider,$futureId);
        $linkKey = ['id'=>$link['id']];
        $pastLink=$this->appointments_model->find($pastId)['id_caldav_calendar'];
        $this->db->update('appointments',['id_caldav_calendar'=>$link['uid']],['id'=>$pastId]);
        $this->verify(array_column($previewCalendar()['details'],'problem','id')[$futureId]==='duplicate',
            'Duplicated calendar link allowed in bulk plan.');
        $this->db->update('appointments',['id_caldav_calendar'=>$pastLink],['id'=>$pastId]);
        $beforeRepair = $this->events();
        $mailBeforeRepair = count($messages());
        $originalJob = $job($futureId);
        $this->db->update('appointments',['id_caldav_calendar'=>null],['id'=>$futureId]);
        $this->db->update('caldav_journal',['ownership'=>'legacy','state'=>'held'],$linkKey);
        $attemptRepair = fn($preview,$phrase) => ($this->guardedPost)('data_maintenance/relink',$bulk+[
            'appointment_id'=>$futureId,'confirmation'=>$phrase,'fingerprint'=>$preview['fingerprint']]);
        $review = $previewCalendar();
        $this->verify($review['blocked']===1 && array_column($review['details'],'problem','id')[$futureId]==='unverified' &&
            $attemptRepair($review,'RELIER '.$futureId)->getStatusCode()===409,
            'Legacy ownership must never be promoted from the review dialog.');
        $this->db->update('caldav_journal',['ownership'=>'owned','remote_etag'=>'"wrong-etag"'],$linkKey);
        $review=$previewCalendar();
        $this->verify(array_column($review['details'],'problem','id')[$futureId]==='relink' &&
            $attemptRepair($review,'RELIER '.$futureId)->getStatusCode()===409,'Accepted an unverified DAV revision.');
        $this->db->update('caldav_journal',['remote_etag'=>$link['remote_etag']],$linkKey);
        $this->verify($attemptRepair($review,'RELIER '.$futureId)->getStatusCode()===409,'Stale repair accepted.');
        $review=$previewCalendar();
        $this->verify($attemptRepair($review,'')->getStatusCode()===409,'Repair did not require explicit confirmation.');
        $this->verify($attemptRepair($review,'RELIER '.$futureId)->getStatusCode()===200 &&
            $this->appointments_model->find($futureId)['id_caldav_calendar']===$link['uid'] &&
            Caldav_journal::row($this->provider,$futureId)['state']==='clean' &&
            $this->events()===$beforeRepair && count($messages())===$mailBeforeRepair && $job($futureId)===$originalJob,
            'Verified repair did not restore exactly one local link without mail or remote modifications.');
        $this->passed('Protected records: denied legacy, wrong ETag, expired scope and missing consent, restored verified owned link locally');
        setting(['customer_notifications'=>'0']);
        $disabledMail = $previewCalendar();
        $this->verify($disabledMail['reason']==='mail_disabled','Future cancellation allowed with client mail disabled.');
        setting(['customer_notifications'=>'1']);
        $email = $customer['email'];
        $this->db->update('users',['email'=>'broken'],['id'=>$customer['id']]);
        $bad=$previewCalendar();
        $this->verify($bad['missing']===1 && $bad['notify']===0 && $bad['selectedCount']===1 &&
            !$bad['includeMissing'] && array_column($bad['details'],'mail','id')[$futureId]==='invalid',
            'Invalid customer address was not excluded from the standard plan.');
        $this->db->update('users',['email'=>$email],['id'=>$customer['id']]);
        Appointment_notification_outbox::process($t+3400);
        Appointment_notification_outbox::process($t+3431);
        $mailBeforeClear = $customerCount();
        $this->cache->delete('rate_limit_key_127.0.0.1');
        $this->cache->delete('rate_limit_tmp_127.0.0.1');
        // Real SQL fixtures beyond the first batch. Deliberately local so no remote write is appropriate.
        $fixture = $this->db->get_where('appointments',['id'=>$pastId])->row_array();
        unset($fixture['id']);
        $fixture['id_caldav_calendar'] = null;
        $fixture['owavi_local_restore'] = 1;
        // A second real provider shares the same customer. Never scope on customer alone.
        $other = $this->db->get_where('users',['id'=>$pid])->row_array();
        unset($other['id']);
        $this->db->insert('users',array_replace($other,['first_name'=>'Second','email'=>'second-provider@example.org']));
        $otherProvider = (int) $this->db->insert_id();
        $this->db->insert('user_settings',['id_users'=>$otherProvider,'username'=>'second_provider_ci']);
        $this->db->insert('appointments',array_replace($fixture,[
            'hash'=>'other0000001','id_users_provider'=>$otherProvider,
            'start_datetime'=>$this->day(30,'09:00:00'),'end_datetime'=>$this->day(30,'09:30:00'),
        ]));
        $otherKey = ['id'=>(int) $this->db->insert_id()];
        $otherBefore = $this->db->get_where('appointments',$otherKey)->row_array();
        $otherList = $post('calendar/provider_agenda',['provider_id'=>$otherProvider]);
        $this->verify($otherList['counts']['all']===1 && (int)$otherList['rows'][0]['id']===$otherKey['id'],
            'Second agenda did not return its own appointment.');
        foreach (['detail','edit'] as $action) {
            $wrongAgenda=($this->guardedPost)('calendar/provider_agenda',$identity+[
                'action'=>$action,'appointment_id'=>$otherKey['id']]);
            $this->verify($wrongAgenda->getStatusCode()===422,'Cross-provider appointment returned.');
        }
        for ($i=0;$i<102;++$i) {
            $fixture['hash'] = sprintf('lab%09d',$i);
            $fixture['start_datetime']=$this->day(-10-$i,'11:00:00');
            $fixture['end_datetime']=$this->day(-10-$i,'11:30:00');
            $this->db->insert('appointments',$fixture);
        }
        $lastId = (int) $this->db->insert_id();
        // One future appointment in each batch, with different recipients and DAV states.
        $second = $this->db->get_where('users',['id'=>$customer['id']])->row_array();
        unset($second['id']);
        $second['email']='second-customer@example.org';
        $this->db->insert('users',$second);
        $secondCustomer=(int)$this->db->insert_id();
        $this->db->insert('appointments',array_replace($fixture,[
            'hash'=>'second000001','id_users_customer'=>$secondCustomer,
            'start_datetime'=>$this->day(31,'10:00:00'),'end_datetime'=>$this->day(31,'10:30:00'),
        ]));
        $secondId=(int)$this->db->insert_id();
        $secondCount=fn()=>count(array_filter($messages(),fn($m)=>in_array($second['email'],array_column($m['To']??[],'Address'),true)));
        $this->verify($secondCount()===0,'Second mailbox is not empty.');
        $this->verify(count($post('calendar/provider_agenda',$identity+['period'=>'past','page'=>2])['rows']) === 25,
            'Agenda pagination failed.');
        $plan = $previewCalendar();
        $this->verify($plan['batch'] === 100 && $plan['future'] === 2 && $plan['prior'] === 103 &&
            $this->appointments_model->find($futureId) && $this->appointments_model->find($pastId),
            'Calendar reset preview failed or mutated data.');
        $blockedCustomers = $post('data_maintenance/preview',['kind'=>'customers','provider_id'=>0])['plan'];
        $counts = array_column($blockedCustomers['providers'],'count','id');
        $this->verify($blockedCustomers['reason']==='appointments_remaining' && $blockedCustomers['phrase']===null &&
            $blockedCustomers['batch']===0 && $blockedCustomers['appointments']===106 && $counts[$pid]===105 &&
            $counts[$otherProvider]===1 && $blockedCustomers['blocked']===count($this->customers_model->get()),
            'Customer gate confused booking and customer counts or offered a blocked confirmation.');
        $this->passed('Customer erasure preview shows 105 + 1 bookings under the correct providers with confirmation suppressed');
        $invalid = ($this->guardedPost)('data_maintenance/execute',$bulk+['fingerprint'=>$plan['fingerprint'],'confirmation'=>'']);
        $this->db->update('appointments',['notes'=>'changed beyond batch one'],['id'=>$lastId]);
        $stale = ($this->guardedPost)('data_maintenance/execute',$bulk+['fingerprint'=>$plan['fingerprint'],'confirmation'=>$plan['phrase']]);
        $this->verify($invalid->getStatusCode()>=400 && $stale->getStatusCode()>=400 &&
            $this->appointments_model->find($futureId) && !$job($futureId),'Empty or stale confirmation allowed a delete.');
        $plan=$previewCalendar();
        if (getenv('EA_BROWSER_TEST') === '1') {
            $this->cache->delete('rate_limit_key_127.0.0.1');
            $this->cache->delete('rate_limit_tmp_127.0.0.1');
            passthru('node ' . escapeshellarg(FCPATH . 'tests/Integration/Baikal/browser-provider-agenda.cjs') .
                ' ' . (int)$pid . ' ' . (int)$futureId . ' ' . ($plan['prior']+$plan['future']) . ' ' . (int)$plan['future'],$exit);
            $this->verify($exit===0,'Provider agenda browser journey failed.');
        } else {
            $result=$executeCalendar($plan);
            $this->verify($result['processed']===100 && $result['plan']['batch']===5 && $result['queued']===1 &&
                $result['plan']['future']===1 && !$job($secondId),
                'First chunk did not stop safely or lost a notification.');
            $replay = ($this->guardedPost)('data_maintenance/execute',$bulk+['fingerprint'=>$plan['fingerprint'],'confirmation'=>$plan['phrase']]);
            $this->verify($replay->getStatusCode()>=400 && $this->appointments_model->find($lastId),'Repeated first batch processed another appointment.');
            $rest=$executeCalendar($result['plan']);
            $this->verify(!$rest['plan']['batch'] && $rest['queued']===1,'Last batch lost its notification or did not finish.');
        }
        $this->verify($this->db->get_where('appointments',$otherKey)->row_array()===$otherBefore &&
            !$job($otherKey['id']) && !$this->appointments_model->get(['id'=>$secondId]) &&
            $job($secondId)['kind']==='delete','Second provider changed or last customer missed.');
        $this->passed('Second provider preserved byte-for-byte, no notification, no cross-provider detail or edit');
        // Remove only the test control so the next scenario can exercise the customer-erasure guard.
        $this->db->delete('appointments',$otherKey);
        $this->db->delete('user_settings',['id_users'=>$otherProvider]);
        $this->db->delete('users',['id'=>$otherProvider]);
        $this->verify(!$this->appointments_model->get(['id'=>$lastId]) &&
            !$this->appointments_model->get(['id' => $futureId]) && !$this->appointments_model->get(['id' => $pastId]) &&
            $job($futureId)['kind'] === 'delete' && !$job($pastId) &&
            $this->remote->get('maintenance-external.ics')->getHeaderLine('ETag') === $externalRevision,
            'Bulk cancellation touched an external resource, missed a booking or notified past appointment.');
        $this->passed('All provider bookings: scoped detail, edit, pagination, missing email, disabled mail, stale last row, replay and two batches');
        $this->sync();
        $purge = $post('data_maintenance/preview', ['kind' => 'customers', 'provider_id' => 0])['plan'];
        $this->verify($purge['reason'] === 'notifications_remaining' && $purge['phrase']===null && $purge['notifications']>=2, 'Customer erasure not blocked by unsent cancellation.');
        Appointment_notification_outbox::process($t + 3600);
        Appointment_notification_outbox::process($t + 3630);
        Appointment_notification_outbox::process($t + 3661);
        $this->verify($job($futureId)['state']==='sent' && $job($secondId)['state']==='sent' &&
            $customerCount()===$mailBeforeClear+1 && $secondCount()===1,
            'Bulk cancellation must send exactly one customer email per future booking and none for the past.');
        $customersSent = $this->db->where_in('appointment_id',[$futureId,$secondId])
            ->where('kind','delete')->where('audience','customer')->where('state','accepted')
            ->where('staff_id',null)->get('mail_attempts')->result_array();
        $this->verify(count($customersSent)===2 && count(array_unique(array_column($customersSent,'appointment_id')))===2,
            'Recipient trace missing or duplicated on future cancellations.');
        $this->passed('Bulk cancellation via Mailpit: 105 bookings, 103 past, 2 future, one message per customer across two batches');
        setting(['disable_booking' => '1']);
        $purge = $post('data_maintenance/preview', ['kind' => 'customers', 'provider_id' => 0])['plan'];
        $this->verify(!$purge['reason'] && $purge['batch'] > 0, 'Customer erasure not ready after settled notifications: ' . json_encode($purge));
        $post('data_maintenance/execute', ['kind' => 'customers', 'provider_id' => 0,
            'fingerprint' => $purge['fingerprint'], 'confirmation' => $purge['phrase']]);
        $this->verify(!$this->customers_model->get() && $this->providers_model->find($pid) &&
            $this->remote->get('maintenance-external.ics')->getHeaderLine('ETag') === $externalRevision, 'Customer erasure affected non-customer data.');
        $preview = $post('data_maintenance/archive', ['action'=>'preview','payload'=>$export['payload']]);
        $this->verify(!$preview['reasons'] && $preview['customers'] === $export['customers'] &&
            $preview['appointments'] === $export['appointments'] && !$this->customers_model->get(),
            'Restore was not ready or preview mutated state: ' . json_encode($preview));
        $invalid = ($this->guardedPost)('data_maintenance/archive', ['action'=>'preview','payload'=>'00'.$export['payload']]);
        $refusal = ($this->guardedPost)('data_maintenance/archive', ['action'=>'restore','payload'=>$export['payload'],
            'fingerprint'=>$preview['fingerprint'], 'confirmation'=>'']);
        $changed = ($this->guardedPost)('data_maintenance/archive', ['action'=>'restore','payload'=>$export['payload'],
            'fingerprint'=>'outdated', 'confirmation'=>'RESTAURER']);
        $this->verify($invalid->getStatusCode()===422 && $refusal->getStatusCode()===422 && $changed->getStatusCode()===422 &&
            !$this->customers_model->get(), 'Invalid file, confirmation or outdated preview allowed a write.');
        $countJobs = $this->db->count_all('appointment_notification_outbox');
        $post('data_maintenance/archive', ['action'=>'restore','payload'=>$export['payload'],
            'fingerprint'=>$preview['fingerprint'], 'confirmation'=>'RESTAURER']);
        $restored = $this->appointments_model->get(['owavi_local_restore'=>1]);
        $this->verify(count($restored) === $export['appointments'] && count($this->customers_model->get()) === $export['customers'] &&
            $this->db->count_all('appointment_notification_outbox') === $countJobs, 'Restore wrote email jobs or lost customer records.');
        $repeat = $post('data_maintenance/archive', ['action'=>'preview','payload'=>$export['payload']]);
        $this->verify(!$repeat['appointments'] && !$repeat['customers'] && !$repeat['reasons'], 'Duplicate recovery was proposed.');
        $this->sync();
        foreach ($restored as $row) {
            $ics = $web->get('booking_confirmation/calendar/' . $row['hash']);
            $this->verify($ics->getStatusCode() === 200 && str_contains((string) $ics->getBody(), 'BEGIN:VEVENT'),
                'A restored booking must retain working ICS downloads via a fresh EA link.');
            $this->verify(!$row['id_caldav_calendar'] && !$row['id_google_calendar'] &&
                !Caldav_journal::row($this->provider, (int) $row['id']), 'Restored record was routed to a calendar.');
        }
        $this->verify($this->remote->get('maintenance-external.ics')->getHeaderLine('ETag') === $externalRevision,
            'Restore changed the external resource.');
        $this->db->delete('appointments', ['owavi_local_restore'=>1]);
        foreach ($this->customers_model->get() as $c) $post('customers/destroy', ['customer_id'=>$c['id']]);
        $this->verify(!$this->customers_model->get(), 'Individual customer removal failed after all appointments were cleared.');
        $this->passed('Customer archive: preview, restore all past/future EA appointments, no replay, no duplicate, no external write');
        $this->remove('maintenance-external.ics'); // disposable external resource only, to reset the fixture
        $this->sync();
        // Recovery stage needs one disposable customer; recreate it after testing erasure.
        unset($customer['id']); $this->customers_model->save($customer);
        setting(['disable_booking' => '0']);
        $this->passed('Explicit conflict cancellation, future/past bulk plan, customer erasure gates, remote external preserved');
        if (getenv('EA_BROWSER_TEST') === '1') {
            $this->cache->delete('rate_limit_key_127.0.0.1');
            $this->cache->delete('rate_limit_tmp_127.0.0.1');
            setting(['owavi_portal_enabled'=>'1','display_notes'=>'1','display_email'=>'1',
                'display_first_name'=>'1','display_last_name'=>'1','display_phone_number'=>'1',
                'owavi_mirotalk_enabled'=>'1','owavi_mirotalk_service_'.$service['id']=>'choice',
                'display_terms_and_conditions'=>'1','display_privacy_policy'=>'1']);
            passthru('node ' . escapeshellarg(FCPATH . 'tests/Integration/Baikal/browser-owavi.cjs'), $exit);
            $this->verify($exit === 0, 'OWAVI booking journey failed.');
            $booked = $this->appointments_model->get(['owavi_organisation'=>'OWAVI test']);
            $this->verify(count($booked) === 1 && $booked[0]['notes'] === 'Sujet conservé' &&
                str_starts_with($booked[0]['meeting_link'], 'https://video.example.invalid/join?room=') &&
                $job($booked[0]['id'])['kind'] === 'save', 'The OWAVI form lost data or notification intent.');
            $this->appointments_model->delete((int) $booked[0]['id']);
            $this->sync();
            setting(['owavi_portal_enabled'=>'0','owavi_mirotalk_enabled'=>'0','display_terms_and_conditions'=>'0','display_privacy_policy'=>'0']);
        }
        $this->cache->delete('rate_limit_key_127.0.0.1');
        $this->cache->delete('rate_limit_tmp_127.0.0.1');
        $adminID=(int)$this->db->get_where('user_settings',['username'=>'administrator'])->row()->id_users;
        $adminMail=$this->db->get_where('users',['id'=>$adminID])->row()->email;
        $inbox = fn()=>json_decode((string)$mail->get('api/v1/messages?limit=200')->getBody(),true)['messages'];
        $probes = fn()=>array_values(array_filter($inbox(),fn($msg)=>str_contains($msg['Subject'],'Test SMTP #')));
        $snapshot=fn()=>[$this->db->order_by('appointment_id')->get('appointment_notification_outbox')->result_array(),
            $this->db->count_all('appointments'),$this->events()];
        $beforeProbe=$snapshot();
        $response=($this->webGet)('mail_center',['appointment'=>$futureId]);
        $this->verify($response->getStatusCode()===200 && str_contains((string)$response->getBody(),'id="rdv-probe"'),
            'Admin mail page missing or test unavailable: '.substr(strip_tags((string)$response->getBody()),0,250));
        $this->verify(($this->webGet)('mail_center/probe')->getStatusCode()===405 &&
            ($this->guardedPost)('mail_center/probe',[])->getStatusCode()===400 && !$probes(),
            'GET or unconfirmed POST was allowed to send an email.');
        for ($i=0;$i<2;$i++) {
            $r=($this->guardedPost)('mail_center/probe',['confirm'=>'self','email'=>'unwanted@example.invalid']);
            $this->verify(in_array($r->getStatusCode(),[302,303],true),'Probe did not redirect: '.substr(strip_tags((string)$r->getBody()),0,250));
        }
        $testMails=$probes();
        $this->verify(count($testMails)===1 && array_column($testMails[0]['To'],'Address')===[$adminMail]
            && $beforeProbe===$snapshot() && $this->db->where('kind','test')->where('state','accepted')->count_all_results('mail_attempts')===1,
            'Probe sent to wrong address, sent twice or affected live jobs.');
        $fault=Mail_attempt::begin($futureId,'update','provider',(int)$pid);
        try {
            Mail_attempt::finish($fault,static function () { throw new RuntimeException('Simulated handoff failure'); });
        } catch (RuntimeException $exception) {
            $this->verify($exception->getMessage()==='Simulated handoff failure','Unexpected audit error');
        }
        $this->verify($this->db->get_where('mail_attempts',['id'=>$fault])->row()->state==='uncertain'
            && count($probes())===1 && $beforeProbe===$snapshot(), 'A failed handoff must remain uncertain without replay.');
        $this->passed('Mailpit admin probe, forced self-address, request guard, throttling, untouched outbox and calendars');
        // Disconnected restored appointments use only disposable local data and Mailpit.
        $this->cache->delete('rate_limit_key_127.0.0.1');
        $this->cache->delete('rate_limit_tmp_127.0.0.1');
        $newLocal = function(string $suffix,string $address) use ($fixture,$second): int {
            $this->db->insert('users',array_replace($second,['email'=>$address]));
            $cid=(int)$this->db->insert_id();
            $this->db->insert('appointments',array_replace($fixture,[
                'hash'=>'exempt00000'.$suffix,'id_users_customer'=>$cid,
                'start_datetime'=>$this->day(32,'10:00:00'),'end_datetime'=>$this->day(32,'10:30:00')]));
            return (int)$this->db->insert_id();
        };
        $a=$newLocal('1','');
        $b=$newLocal('2','malformed');
        $c=$newLocal('3','eligible@example.org');
        $none=$newLocal('4','protected@example.org');
        $this->db->update('appointments',['id_caldav_calendar'=>'untrusted-fixture'],['id'=>$none]);
        $davBefore=$this->events();
        if (getenv('EA_BROWSER_TEST') === '1') {
            passthru('node ' . escapeshellarg(FCPATH . 'tests/Integration/Baikal/browser-provider-agenda.cjs') .
                ' ' . (int)$pid . ' exception', $exit);
            $this->verify($exit===0,'Mobile exception preview failed.');
            $this->cache->delete('rate_limit_key_127.0.0.1');
            $this->cache->delete('rate_limit_tmp_127.0.0.1');
        }
        $standard=$previewCalendar();
        $this->verify($standard['batch']===1 && $standard['missing']===2 && $standard['blocked']===1 &&
            $standard['notify']===1 && count($standard['details'])===4 && !str_contains(json_encode($standard),'@') &&
            !str_contains(json_encode($standard),'untrusted-fixture'), 'Default mixed plan scope or privacy failure.');
        $pick=fn()=>$post('data_maintenance/preview',$bulk+['include_missing'=>'1'])['plan'];
        $except=$pick();
        $this->verify($except['batch']===3 && $except['phrase']!==$standard['phrase'] &&
            $except['fingerprint']!==$standard['fingerprint'] && $except['notify']===1,'Exception was not scoped.');
        $submit=fn($p,$ack,$phrase)=>($this->guardedPost)('data_maintenance/execute',$bulk+[
            'fingerprint'=>$p['fingerprint'],'confirmation'=>$phrase,'include_missing'=>'1','ack_missing'=>$ack]);
        $this->verify($submit($except,'0',$except['phrase'])->getStatusCode()>=400 &&
            $submit($except,'1',$standard['phrase'])->getStatusCode()>=400,'Missing or reused confirmation allowed a silent cancellation.');
        $cid=$this->appointments_model->find($b)['id_users_customer'];
        $this->db->update('users',['email'=>'fixed@example.org'],['id'=>$cid]);
        $this->verify($submit($except,'1',$except['phrase'])->getStatusCode()>=400 && $this->appointments_model->find($b),
            'Email correction did not invalidate the confirmation.');
        $this->db->update('users',['email'=>'malformed'],['id'=>$cid]);
        $except=$pick();
        $result=$post('data_maintenance/execute',$bulk+['fingerprint'=>$except['fingerprint'],
            'confirmation'=>$except['phrase'],'include_missing'=>'1','ack_missing'=>'1']);
        $this->verify($result['processed']===3 && $result['silent']===2 && $result['queued']===1 &&
            $result['plan']['blocked']===1 && !$job($a) && !$job($b) && $job($c)['kind']==='delete' &&
            $this->appointments_model->find($none) && $davBefore===$this->events() &&
            $this->db->where_in('appointment_id',[$a,$b])->where('state','waived')->count_all_results('mail_attempts')===2,
            'Exception modified protected data or suppressed a valid notification.');
        Appointment_notification_outbox::process($t+3900);
        Appointment_notification_outbox::process($t+3931);
        $this->verify($job($c)['state']==='sent' && count(array_filter($inbox(),fn($msg)=>
            in_array('eligible@example.org',array_column($msg['To'],'Address'),true)))===1 &&
            $this->db->where_in('appointment_id',[$a,$b])->where('state','accepted')->count_all_results('mail_attempts')===0,
            'Incorrect SMTP recipients after an exception.');
        $this->passed('Mixed batch: missing and invalid addresses waived explicitly, valid recipient gets one message, protected appointment retained');
        $this->cache->delete('rate_limit_key_127.0.0.1');
        $this->cache->delete('rate_limit_tmp_127.0.0.1');
        $specialPlan=fn($mode,$missing='0')=>$post('data_maintenance/preview',$bulk+[
            'clear_mode'=>$mode,'include_missing'=>$missing])['plan'];
        $consent=fn($plan)=>$bulk+['clear_mode'=>$plan['mode'],'include_missing'=>$plan['includeMissing']?'1':'0',
            'confirmation'=>$plan['phrase'],'fingerprint'=>$plan['fingerprint'],'ack_protected'=>'1','ack_missing'=>'1'];
        // Model a pending unverified mapping with a real, unrelated DAV resource.
        $this->put('untrusted-fixture.ics',$this->calendar('untrusted-fixture',$this->day(32,'10:00:00'),$this->day(32,'10:30:00')));
        $etag=$this->remote->get('untrusted-fixture.ics')->getHeaderLine('ETag');
        $this->db->update('appointments',['owavi_local_restore'=>0],['id'=>$none]);
        $this->db->insert('caldav_journal',[
            'provider_id'=>$pid, 'source_key'=>Caldav_journal::source($this->provider['settings']),
            'appointment_id'=>$none,'uid'=>'untrusted-fixture','record_kind'=>'appointment','ownership'=>'legacy',
            'state'=>'pending','action'=>'delete','updated_at'=>gmdate('Y-m-d H:i:s')]);
        $missingId=$newLocal('5','');
        $this->db->update('appointments',['id_caldav_calendar'=>'untrusted-fixture-2'],['id'=>$missingId]);
        $spare=$newLocal('6','spare@example.org');
        $protectedPlan=$specialPlan('protected','1');
        $this->verify($protectedPlan['selectedCount']===2 && $protectedPlan['chosenProtected']===2 &&
            $protectedPlan['notify']===1 && $protectedPlan['mirrors']===0 &&
            array_column($protectedPlan['details'],'problem','id')[$none]==='unverified',
            'Protected scope selected regular bookings or requested a remote deletion.');
        foreach ([['ack_protected'=>'0'],['ack_missing'=>'0'],['clear_mode'=>'all'],['confirmation'=>'VIDER '.$pid]] as $change) {
            $r=($this->guardedPost)('data_maintenance/execute',array_replace($consent($protectedPlan),$change));
            $this->verify($r->getStatusCode()>=400 && $this->appointments_model->find($none) &&
                $this->appointments_model->find($missingId),'Scope could be widened or consent bypassed.');
        }
        $r=$post('data_maintenance/execute',$consent($protectedPlan));
        $retired=Caldav_journal::row($this->provider,$none);
        $this->verify($r['processed']===2 && $r['queued']===1 && $r['silent']===1 &&
            $retired['reason']==='local_only_cancelled' && $retired['state']==='held' && $retired['action']===null &&
            !$job($missingId) && $this->appointments_model->find($spare),'Protected cancellation leaked a calendar intent.');
        $this->sync();
        $this->verify(count($this->busy('untrusted-fixture'))===1 &&
            $this->remote->get('untrusted-fixture.ics')->getHeaderLine('ETag')===$etag,'Unverified remote event was altered.');
        Appointment_notification_outbox::process($t+4100);
        Appointment_notification_outbox::process($t+4131);
        $this->verify($job($none)['state']==='sent' && count(array_filter($inbox(),fn($msg)=>
            in_array('protected@example.org',array_column($msg['To'],'Address'),true)))===1,
            'Local cancellation was not notified exactly once.');
        $this->passed('Protected-only mode: scoped consent, retired unsafe pending delete, unchanged real Baikal copy, one customer cancellation');
        $verified=$this->appointments_model->save(['id_users_provider'=>$pid,
            'id_users_customer'=>$this->appointments_model->find($spare)['id_users_customer'],'id_services'=>$service['id'],
            'start_datetime'=>$this->day(33,'14:00:00'),'end_datetime'=>$this->day(33,'14:30:00')]);
        $this->sync();
        $verifiedUid=$this->appointments_model->find($verified)['id_caldav_calendar'];
        $this->db->update('appointments',['start_datetime'=>$this->day(-2,'10:00:00'),'end_datetime'=>$this->day(-2,'10:30:00'),
            'id_caldav_calendar'=>'older-unverified-link'],['id'=>$spare]);
        $everything=$specialPlan('all');
        $this->verify($verifiedUid && $everything['mirrors']===1 && $everything['chosenProtected']===1 &&
            $everything['prior']===1 && $everything['notify']===1,'All mode did not distinguish trustworthy mirrors.');
        $cleared=$post('data_maintenance/execute',$consent($everything));
        $this->verify($cleared['processed']===2 && $cleared['queued']===1 && !$job($spare) &&
            Caldav_journal::row($this->provider,$verified)['action']==='bulk_delete' && !$this->appointments_model->get(),
            'Mixed plan left appointments or notified past records.');
        $this->sync();
        Appointment_notification_outbox::process($t+4200);
        Appointment_notification_outbox::process($t+4231);
        $this->verify(!$this->caldav_sync->get_event_revision($this->provider,$verifiedUid) &&
            $this->remote->get('untrusted-fixture.ics')->getHeaderLine('ETag')===$etag &&
            $job($verified)['state']==='sent' && count($this->busy('untrusted-fixture'))===1 &&
            count(array_filter($inbox(),fn($msg)=>in_array('spare@example.org',array_column($msg['To'],'Address'),true)))===1,
            'Verified removal, cancellation mail or external busy projection failed.');
        $this->passed('All mode: empty local booking list, verified mirror removed, past protected booking silent, unrelated external calendar event still busy');
        $this->cache->delete('rate_limit_key_127.0.0.1');
        $this->cache->delete('rate_limit_tmp_127.0.0.1');
        $reset='data_maintenance/clear_reservations';
        $global=fn()=>$post($reset,['action'=>'preview'])['result'];
        $this->verify($global()['count']===0 && ($this->webGet)($reset)->getStatusCode()===405,
            'No-op preview or method guard failed.');
        $this->db->insert('users',array_replace($other,['first_name'=>'Second','email'=>'second-provider@example.org']));
        $peer=(int)$this->db->insert_id();
        $this->db->insert('user_settings',['id_users'=>$peer,'username'=>'second_provider_ci']);
        $noMail=$newLocal('7','');
        $this->db->update('appointments',['id_users_provider'=>$peer],['id'=>$noMail]);
        $oldBooking=$newLocal('8','older-copy@example.org');
        $cid=(int)$this->appointments_model->find($oldBooking)['id_users_customer'];
        $newBooking=$this->appointments_model->save(['id_users_provider'=>$pid,
            'id_users_customer'=>$cid,'id_services'=>$service['id'],
            'start_datetime'=>$this->day(35,'09:00:00'),'end_datetime'=>$this->day(35,'09:30:00')]);
        $this->sync();
        $newUid=$this->appointments_model->find($newBooking)['id_caldav_calendar'];
        $oldUid='ea-'.md5((string)$oldBooking);
        $this->put($oldUid.'.ics',$this->calendar($oldUid,$this->day(34,'11:00:00'),$this->day(34,'11:30:00')));
        $this->db->update('appointments',['start_datetime'=>$this->day(34,'11:00:00'),
            'end_datetime'=>$this->day(34,'11:30:00'),'owavi_local_restore'=>0,'id_caldav_calendar'=>$oldUid],['id'=>$oldBooking]);
        Caldav_journal::ack($this->provider,$this->db->get_where('appointments',['id'=>$oldBooking])->row_array(),
            $this->remote->get($oldUid.'.ics')->getHeaderLine('ETag'),'owned');
        $blocked=$this->unavailabilities_model->save(['id_users_provider'=>$pid,
            'start_datetime'=>$this->day(34,'14:00:00'),'end_datetime'=>$this->day(34,'15:00:00'),'notes'=>'Internal block']);
        $forged='ea2-'.Caldav_journal::instanceId().'-'.str_repeat('f',32);
        $this->put($forged.'.ics',$this->calendar($forged,$this->day(34,'17:00:00'),$this->day(34,'17:30:00')));
        $beforeTag=$this->remote->get($forged.'.ics')->getHeaderLine('ETag');
        for ($i=0;$i<101;++$i) {
            $this->db->insert('appointments',array_replace($fixture,['id_users_customer'=>$cid,'hash'=>sprintf('old%09d',$i)]));
        }
        $usersBefore=$this->db->order_by('id')->get('users')->result_array();
        $providersBefore=$this->db->order_by('id_users')->get('user_settings')->result_array();
        $scope=$global();
        $this->verify($scope['legacy']===1 && $scope['mirrors']===2 && $scope['count']===104 &&
            $scope['notify']===2 && $scope['missing']===1 && count($scope['summary'])===2 &&
            !str_contains(json_encode($scope),'@') && !str_contains(json_encode($scope),$oldUid),
            'Wrong global scope or privacy: '.json_encode(array_diff_key($scope,['summary'=>1])));
        $payload=['action'=>'execute','confirmation'=>$scope['phrase'],'fingerprint'=>$scope['fingerprint'],'ack_missing'=>'1'];
        foreach ([['ack_missing'=>'0'],['confirmation'=>'VIDER 2'],['provider_id'=>$peer]] as $change) {
            $this->verify(($this->guardedPost)($reset,array_replace($payload,$change))->getStatusCode()>=400,
                'Global confirmation or scope could be bypassed.');
        }
        $this->db->update('appointments',['notes'=>'changed on second provider'],['id'=>$noMail]);
        $this->verify(($this->guardedPost)($reset,$payload)->getStatusCode()===409 &&
            count($this->appointments_model->get())===104,'Changed second provider allowed global removal.');
        $payload['fingerprint']=$global()['fingerprint'];
        $done=$post($reset,$payload)['result'];
        $this->verify($done['processed']===104 && $done['queued']===2 && $done['silent']===1 && $done['mirrors']===2 &&
            !$this->appointments_model->get() && $this->unavailabilities_model->find($blocked) &&
            $usersBefore===$this->db->order_by('id')->get('users')->result_array() &&
            $providersBefore===$this->db->order_by('id_users')->get('user_settings')->result_array() &&
            ($this->guardedPost)($reset,$payload)->getStatusCode()===409,'Global removal changed users/settings or was replayed.');
        $this->sync();
        $this->verify(!$this->caldav_sync->get_event_revision($this->provider,$newUid) &&
            !$this->caldav_sync->get_event_revision($this->provider,$oldUid) &&
            $this->remote->get($forged.'.ics')->getHeaderLine('ETag')===$beforeTag &&
            $this->remote->get('untrusted-fixture.ics')->getHeaderLine('ETag')===$etag &&
            count($this->busy($forged))===1 && $global()['count']===0,'External resource damaged or verified mirror left behind.');
        Appointment_notification_outbox::process($t+4300);
        Appointment_notification_outbox::process($t+4331);
        $this->verify($job($oldBooking)['state']==='sent' && $job($newBooking)['state']==='sent' &&
            !$job($noMail) && count(array_filter($inbox(),fn($msg)=>in_array('older-copy@example.org',array_column($msg['To'],'Address'),true)))===2,
            'Unexpected messages during all-provider cancellation.');
        $this->passed('Global clear: 104 bookings on 2 providers, new and verified legacy copies removed, forged UID preserved, settings, customers, internal block intact');
        // Reproduce an already empty agenda blocked by orphaned mail, including uncertain SMTP submissions.
        $this->cache->delete('rate_limit_key_127.0.0.1');
        $this->cache->delete('rate_limit_tmp_127.0.0.1');
        $route='data_maintenance/reset_data';
        $inspect=fn()=>$post($route,['action'=>'preview'])['result'];
        $approve=fn($p)=>['action'=>'execute','ticket'=>$p['ticket'],'confirmation'=>$p['phrase']];
        $reject=fn($body)=>($this->guardedPost)($route,$body)->getStatusCode()>=400;
        $mailBefore=count($inbox());
        $customersNow=$this->customers_model->get();
        foreach (array_slice($customersNow,17) as $extra) $this->customers_model->delete($extra['id']);
        for ($i=count($customersNow);$i<17;++$i) {
            $this->db->insert('users',array_replace($second,['email'=>"reset$i@example.org"]));
        }
        foreach (['waiting','verified','sending','uncertain','waiting','waiting','verified','uncertain'] as $i=>$state) {
            $this->db->insert('appointment_notification_outbox',[
                'appointment_id'=>800001+$i,'provider_id'=>$pid,'kind'=>'delete','state'=>$state,
                'revision'=>hash('sha256',"reset$i"),'snapshot'=>'{"notes":"private-test"}','manage_mode'=>1,
                'updated_at'=>gmdate('Y-m-d H:i:s')]);
        }
        $ordinary=$post('data_maintenance/preview',['kind'=>'customers','provider_id'=>0])['plan'];
        $this->verify($ordinary['reason']==='notifications_remaining' && $ordinary['blocked']===17 &&
            $ordinary['notifications']===8 && !$ordinary['phrase'],'Expected 17 customers and 8 unsettled messages: '.json_encode($ordinary));
        $this->verify(($this->webGet)($route)->getStatusCode()===405 && $reject(['action'=>'execute','confirmation'=>'TOUT EFFACER']),
            'Reset was not restricted to a confirmed POST.');
        $scope=$inspect();
        $this->verify($scope['customers']===17 && $scope['pending']===8 && $scope['uncertain']===3 &&
            !$scope['count'] && !str_contains(json_encode($scope),'private-test') && !str_contains(json_encode($scope),'@'),
            'Incorrect reset scope or private data in preview.');
        $request=$approve($scope);
        foreach (['confirmation'=>'VIDER LES RDV','ticket'=>'invalid','provider_id'=>$pid] as $key=>$value) {
            $this->verify($reject(array_replace($request,[$key=>$value])),'Invalid reset request accepted.');
        }
        $this->db->update('appointment_notification_outbox',['state'=>'uncertain'],['appointment_id'=>800001]);
        $this->verify($reject($request) && count($this->customers_model->get())===17,'Mail state change ignored.');
        $request=$approve($inspect());
        $this->db->update('users',['last_name'=>'Updated'],['id'=>$cid]);
        $this->verify($reject($request) && count($this->customers_model->get())===17,'Customer change ignored.');
        $request=$approve($inspect());
        $this->db->update('appointment_notification_outbox',['updated_at'=>gmdate('Y-m-d H:i:s',time()+10)],['appointment_id'=>800005]);
        $complete=$post($route,$request)['result'];
        Appointment_notification_outbox::process($t+4500);
        $this->verify($complete['customers']===17 && $complete['pending']===8 && !$this->customers_model->get() &&
            !$this->db->count_all('appointment_notification_outbox') && !$this->db->count_all('cancellation_history') && $reject($request) && !$inspect()['phrase'] &&
            count($inbox())===$mailBefore && $this->unavailabilities_model->find($blocked) && setting('disable_booking')==='0',
            'Pending jobs were sent, retained or replayed, booking or block changed.');
        $this->passed('Full reset: 17 customers, 8 unsettled notifications, no SMTP, stale preview and replay rejected');
        setting(['customer_notifications'=>'0']);
        $localId=$newLocal('9','');
        $this->db->update('appointments',['id_users_provider'=>$peer,'id_caldav_calendar'=>$forged],['id'=>$localId]);
        $newCid=$this->customers_model->save($customer);
        $ownedId=$this->appointments_model->save(['id_users_provider'=>$pid,
            'id_users_customer'=>$newCid,'id_services'=>$service['id'],
            'start_datetime'=>$this->day(36,'09:00:00'),'end_datetime'=>$this->day(36,'09:30:00')]);
        $this->sync();
        $ownedUid=$this->appointments_model->find($ownedId)['id_caldav_calendar'];
        $scope=$inspect();
        $this->verify($scope['count']===2 && $scope['customers']===2 && $scope['mirrors']===1 && $scope['preserved']===1 &&
            $scope['future']===2 && str_starts_with($ownedUid,'ea2-'),'Incorrect calendar scope for full reset: '.json_encode($scope));
        $this->db->update('appointments',['notes'=>'changed after preview'],['id'=>$localId]);
        $this->verify($reject($approve($scope)) && count($this->appointments_model->get())===2,'Newer booking removed.');
        $post($route,$approve($inspect()));
        $this->verify(!$this->appointments_model->get() && !$this->customers_model->get() &&
            !$this->db->count_all('appointment_notification_outbox') && $this->unavailabilities_model->find($blocked) &&
            $providersBefore===$this->db->order_by('id_users')->get('user_settings')->result_array() &&
            Caldav_journal::row($this->provider,$ownedId)['action']==='bulk_delete','Reset changed staff or lost the verified removal.');
        $this->sync();
        Appointment_notification_outbox::process($t+4600);
        Appointment_notification_outbox::process($t+4631);
        $this->verify(!$this->caldav_sync->get_event_revision($this->provider,$ownedUid) &&
            $this->remote->get($forged.'.ics')->getHeaderLine('ETag')===$beforeTag &&
            $this->remote->get('untrusted-fixture.ics')->getHeaderLine('ETag')===$etag && count($inbox())===$mailBefore,
            'External copy changed, owned copy left or unexpected emails.');
        $this->passed('Full reset: two providers, disabled mail, no address, protected and verified reservations, external copies preserved');
        setting(['customer_notifications'=>'1']);
        $this->cache->delete('rate_limit_key_127.0.0.1');
        $this->cache->delete('rate_limit_tmp_127.0.0.1');
        $single=$newLocal('a','erase-one@example.org');
        $other=$newLocal('b','');
        $oneId=(int)$this->appointments_model->find($single)['id_users_customer'];
        $this->db->insert('appointments',array_replace($fixture,['id_users_customer'=>$oneId,
            'id_users_provider'=>$peer,'hash'=>'cascadepast1','start_datetime'=>$this->day(-3,'09:00:00'),
            'end_datetime'=>$this->day(-3,'09:30:00')]));
        $route='data_maintenance/erase_customers';
        $one=['scope'=>'one','customer_id'=>$oneId];
        $all=['scope'=>'all'];
        $getPlan=fn($params)=>$post($route,$params+['action'=>'preview'])['result'];
        $execute=fn($params,$p)=>$params+['action'=>'execute','ticket'=>$p['ticket'],'confirm'=>'erase-'.($params['customer_id']??'all')];
        $this->verify(($this->webGet)($route)->getStatusCode()===405 &&
            ($this->guardedPost)($route,['scope'=>'one','customer_id'=>0,'action'=>'preview'])->getStatusCode()===400 &&
            ($this->guardedPost)($route,['scope'=>'all','customer_id'=>$oneId,'action'=>'preview'])->getStatusCode()===400,
            'Missing or mixed scope allowed.');
        $p=$getPlan($one);
        $this->verify($p['customers']===1 && $p['count']===2 && $p['eligible']===1 && $p['prior']===1 &&
            ($this->guardedPost)($route,$execute($all,$p))->getStatusCode()===409,'Single preview expanded to all.');
        $this->db->update('appointments',['notes'=>'changed after preview'],['id'=>$single]);
        $this->verify(($this->guardedPost)($route,$execute($one,$p))->getStatusCode()===409,'Stale cascade accepted.');
        $request=$execute($one,$getPlan($one))+['notify'=>'1'];
        $mailBefore=count($inbox());
        $done=$post($route,$request)['result'];
        $this->verify($done['accepted']===1 && count($inbox())===$mailBefore+1 &&
            !$this->db->where('id_users_customer',$oneId)->count_all_results('appointments') &&
            !$this->db->where('id',$oneId)->count_all_results('users') && $this->appointments_model->find($other) &&
            $this->unavailabilities_model->find($blocked) && ($this->guardedPost)($route,$request)->getStatusCode()===409,
            'Single cascade scope, replay, or customer email failed: '.json_encode($done));
        $this->passed('Customers: one action across two providers, upcoming customer email only, other client and block preserved');
        $newLocal('c','silent-all@example.org');
        $done=$post($route,$execute($all,$getPlan($all))+['notify'=>'0'])['result'];
        $this->verify($done['customers']===2 && $done['count']===2 && !$this->customers_model->get() &&
            !$this->db->where('is_unavailability',0)->count_all_results('appointments') &&
            count($inbox())===$mailBefore+1 && $this->unavailabilities_model->find($blocked) &&
            $this->remote->get('untrusted-fixture.ics')->getHeaderLine('ETag')===$etag,'Global customer deletion failed.');
        $this->passed('Customers: one confirmation for all, missing address, mail waived, external resource unchanged');
        $this->cache->delete('rate_limit_key_127.0.0.1');
        $this->cache->delete('rate_limit_tmp_127.0.0.1');
        require_once APPPATH.'libraries/Rdv_operations.php';
        $configure = 'mail_center/configure';
        $input = ['action'=>'activate','sender'=>'rdv-ci@example.org','sender_name'=>'Gestionnaire',
            'relay'=>'local','sync'=>'1','notifications'=>'1','outlook'=>'1','customers'=>'1','confirm'=>'self'];
        $this->verify(($this->webGet)($configure)->getStatusCode()===405 &&
            ($this->guardedPost)($configure,array_replace($input,['confirm'=>'']))->getStatusCode()===400,
            'Invalid method or missing activation confirmation accepted.');
        ($this->guardedPost)($configure,array_replace($input,['relay'=>'external','host'=>'127.0.0.1','security'=>'none']));
        $this->verify(!Rdv_operations::row()['profile'],'Unsafe settings persisted.');
        $ext=Rdv_operations::candidate(array_replace($input,['relay'=>'external','host'=>'smtp.example.org','security'=>'tls',
            'username'=>'rdv-ci','password'=>'fixture-password-only']));
        $blob=Rdv_operations::seal($ext);
        $this->verify($ext['smtp_crypto']==='tls' && $ext['smtp_port']===587 &&
            !str_contains($blob,'fixture-password-only') && Rdv_operations::read(['profile'=>$blob])===$ext,'External SMTP profile failed.');
        $this->db->where('kind','test')->update('mail_attempts',['created_at'=>gmdate('Y-m-d H:i:s',time()-120)]);
        $before=count($probes());
        $test=($this->guardedPost)($configure,$input+['email'=>'unwanted@example.invalid','host'=>'remote.example.org']);
        $saved=Rdv_operations::row();
        $profile=Rdv_operations::read($saved);
        $this->verify(in_array($test->getStatusCode(),[302,303],true) && $profile && $profile['smtp_host']==='127.0.0.1' &&
            $profile['smtp_port']===1025 && $profile['from_address']===$input['sender'] && !str_contains($saved['profile'],$input['sender']) &&
            $saved['sync'] && $saved['outlook'] && $saved['notifications'] && count($probes())===$before+1,
            'SMTP test/activation failed: '.(int)$test->getStatusCode().' / '.count($probes()));
        $mailFrom=array_values(array_filter($probes(),fn($msg)=>$msg['From']['Address']===$input['sender']));
        $this->verify(count($mailFrom)===1 && array_column($mailFrom[0]['To'],'Address')===[$adminMail],'Wrong sender or recipient.');
        ($this->guardedPost)($configure,['action'=>'workers','sync'=>'1']);
        $paused=Rdv_operations::row();
        $this->verify($paused['sync'] && !$paused['outlook'] && !$paused['notifications'] &&
            $paused['profile']===$saved['profile'],'Independent pause failed.');
        ($this->guardedPost)($configure,['action'=>'workers','sync'=>'1','outlook'=>'1','notifications'=>'1']);
        $this->verify(count($probes())===$before+1 && Rdv_operations::row()['notifications'],'Task change sent an extra probe.');
        $baseline=$snapshot();
        $this->db->where('kind','test')->update('mail_attempts',['created_at'=>gmdate('Y-m-d H:i:s',time()-120)]);
        $identity=array_replace($input,['scope'=>'identity','sender'=>'updated@example.org','sync'=>'0',
            'outlook'=>'0','notifications'=>'0','customers'=>'0']);
        ($this->guardedPost)($configure,$identity);
        $after=Rdv_operations::row();
        $this->verify(Rdv_operations::read($after)['from_address']==='updated@example.org' &&
            $after['sync'] && $after['notifications'] && $after['outlook'] && count($probes())===$before+2,
            'Saving sender alone altered worker choices.');
        $this->db->where('kind','test')->update('mail_attempts',['created_at'=>gmdate('Y-m-d H:i:s',time()-120)]);
        $externalTest=['confirm'=>'external','test_recipient'=>'only-test@example.org'];
        $this->verify(($this->guardedPost)('mail_center/probe',array_replace($externalTest,['test_recipient'=>'invalid']))->getStatusCode()===400,
            'Invalid external mailbox accepted.');
        ($this->guardedPost)('mail_center/probe',$externalTest);
        ($this->guardedPost)('mail_center/probe',$externalTest);
        $outside=array_filter($probes(),fn($msg)=>array_column($msg['To'],'Address')===['only-test@example.org'] &&
            $msg['From']['Address']==='updated@example.org');
        $this->verify(count($outside)===1 && count($probes())===$before+3 && $baseline===$snapshot()
            && $after===Rdv_operations::row(),'One-off SMTP test modified jobs, sender or calendar.');
        $this->passed('Sender-only settings and one external test via isolated Mailpit without touching workers or bookings');
        $this->passed('SMTP activation: encrypted settings, local Mailpit self-probe, dedicated sender and independent worker controls');
        // A paused scheduler still permits a targeted, explicitly confirmed resend.
        $this->cache->delete('rate_limit_key_127.0.0.1');
        $this->cache->delete('rate_limit_tmp_127.0.0.1');
        $manualId=$newLocal('r','before-resend@example.org');
        $manual=$this->appointments_model->find($manualId);
        $manualKey=['id'=>$manualId];
        $cid=(int)$manual['id_users_customer'];
        $this->providers_model->set_setting((int)$pid,'notifications','1');
        setting(['customer_notifications'=>'1']);
        Rdv_operations::write(['notifications'=>0]);
        Appointment_notification_outbox::enqueue($manual,'save',false);
        $resend='calendar/resend_confirmation';
        $previewMail=fn()=>$post($resend,['action'=>'preview','appointment_id'=>$manualId]);
        $sendMail=fn($plan,$role)=>['action'=>'send','appointment_id'=>$manualId,'token'=>$plan['token'],'audience'=>$role,
            'email'=>'ignored@example.org'];
        $startIn=count($inbox());
        $originalCalendar=$this->events();
        $plan=$previewMail();
        $listMail=fn()=>$post('calendar/provider_agenda',['provider_id'=>$pid,'search'=>(string)$manualId])['rows'][0];
        $line=$listMail();
        $this->verify($plan['pending'] && $plan['targets']['customer']['state']==='paused' &&
            $line['delivery']['provider']['state']==='paused' && !str_contains(json_encode($line),'@') &&
            ($this->webGet)($resend)->getStatusCode()===405 &&
            ($this->guardedPost)($resend,['action'=>'preview','appointment_id'=>$blocked])->getStatusCode()===403,
            'Resend preview, privacy, method or unavailability restriction failed.');
        $this->db->update('users',['email'=>'after-resend@example.org'],['id'=>$cid]);
        $this->verify(($this->guardedPost)($resend,$sendMail($plan,'customer'))->getStatusCode()===409 &&
            count($inbox())===$startIn,'Stale customer address was used.');
        $plan=$previewMail();
        $this->db->update('appointments',['start_datetime'=>$this->day(32,'11:00:00'),'end_datetime'=>$this->day(32,'11:30:00')],$manualKey);
        $this->verify(($this->guardedPost)($resend,$sendMail($plan,'both'))->getStatusCode()===409,'Stale time accepted.');
        Appointment_notification_outbox::enqueue($this->appointments_model->find($manualId),'save',true);
        $plan=$previewMail();
        $payload=$sendMail($plan,'customer');
        $sent=$post($resend,$payload);
        $this->verify($sent['result']===['customer'=>'accepted'] &&
            ($this->guardedPost)($resend,$payload)->getStatusCode()===409 && count($inbox())===$startIn+1 &&
            array_column($inbox()[0]['To'],'Address')===['after-resend@example.org'] &&
            $listMail()['delivery']['customer']['state']==='accepted','Wrong destination, replay or missing accepted badge.');
        $plan=$previewMail();
        $this->verify($plan['targets']['customer']['eligibility']==='recent' &&
            $post($resend,$sendMail($plan,'provider'))['result']===['provider'=>'accepted'] &&
            count($inbox())===$startIn+2,'Provider-only resend expanded its audience or failed.');
        $this->verify(!$this->db->get_where('rdv_operations',['id'=>1])->row()->notifications &&
            !str_contains($job($manualId)['snapshot'],'@') && $originalCalendar===$this->events(),
            'Resend changed a task, stored contact details or touched Baikal.');
        Rdv_operations::write(['notifications'=>1]);
        $tick=time();
        Appointment_notification_outbox::process($tick);
        Appointment_notification_outbox::process($tick+31);
        $this->verify($job($manualId)['state']==='sent' && $this->db->where('appointment_id',$manualId)
            ->where_in('audience',['provider','customer'])->count_all_results('mail_attempts')===2,
            'Resumed queue repeated manually submitted envelopes.');
        $bothId=$newLocal('w','both-resend@example.org');
        $pack=$post($resend,['appointment_id'=>$bothId,'action'=>'preview']);
        $res=$post($resend,['appointment_id'=>$bothId,'action'=>'send','token'=>$pack['token'],'audience'=>'both']);
        $this->verify($res['result']===['customer'=>'accepted','provider'=>'accepted'],'Dual resend failed.');
        // A partial manual resend leaves the other recipient for the automatic worker.
        $partialId=$newLocal('z','partial-resend@example.org');
        Appointment_notification_outbox::enqueue($this->appointments_model->find($partialId),'save',false);
        $pack=$post($resend,['appointment_id'=>$partialId,'action'=>'preview']);
        $res=$post($resend,['appointment_id'=>$partialId,'action'=>'send','token'=>$pack['token'],'audience'=>'customer']);
        $this->verify($res['result']===['customer'=>'accepted'],'Single resend failed.');
        $tick=time();
        Appointment_notification_outbox::process($tick);
        Appointment_notification_outbox::process($tick+31);
        $history=$this->db->select('audience,kind,state')->where('appointment_id',$partialId)
            ->where_in('audience',['provider','customer'])->order_by('id','ASC')->get('mail_attempts')->result_array();
        $this->verify($history===[
            ['audience'=>'customer','kind'=>'resend','state'=>'accepted'],
            ['audience'=>'provider','kind'=>'create','state'=>'accepted'],
        ],'Resuming a partial resend must only send the missing confirmation.');
        // Independent, real SMTP to the disposable Mailpit process. No changes to the host clock.
        $schedule=$job($partialId);
        $due=strtotime($schedule['reminder_at'].' UTC');
        $localRow=$this->appointments_model->find($partialId);
        $localZone=new DateTimeZone($this->providers_model->find($pid)['timezone']);
        $start=(new DateTimeImmutable($localRow['start_datetime'],$localZone))->getTimestamp();
        $this->verify($due===$start-86400 && !empty(Rdv_operations::row()['reminders']),'Missing reminder or incorrect UTC due time.');
        $attemptsBefore=count($inbox());
        Appointment_reminder::process($due-1);
        Rdv_operations::write(['reminders'=>0]);
        Appointment_reminder::process($due);
        Rdv_operations::write(['reminders'=>1,'notifications'=>0]);
        Appointment_reminder::process($due);
        Rdv_operations::write(['notifications'=>1]);
        setting(['customer_notifications'=>'0']);
        Appointment_reminder::process($due);
        setting(['customer_notifications'=>'1']);
        $this->verify(count($inbox())===$attemptsBefore && $job($partialId)['reminder_at'],'A disabled or premature reminder was sent.');
        Appointment_reminder::process($due);
        Appointment_reminder::process($due+15);
        $notice=json_decode((string)$mail->get('api/v1/message/'.$inbox()[0]['ID'])->getBody(),true);
        $this->verify(count($inbox())===$attemptsBefore+1 && !$job($partialId)['reminder_at'] &&
            array_column($inbox()[0]['To'],'Address')===['partial-resend@example.org'] && empty($notice['Attachments']) &&
            str_contains($notice['Text'],'booking/reschedule/'.$localRow['hash']) &&
            $this->db->where(['appointment_id'=>$partialId,'kind'=>'reminder','state'=>'accepted'])->count_all_results('mail_attempts')===1,
            'Reminder repeated, incorrectly addressed or missing its link.');
        $this->passed('24h reminder: exact UTC time, pause, opt-out, single customer, no duplicate ICS or second handoff');
        $later=['start_datetime'=>$this->day(34,'11:00:00'),'end_datetime'=>$this->day(34,'11:30:00')];
        $this->db->update('appointments',$later,['id'=>$partialId]);
        $newRow=$this->appointments_model->find($partialId);
        Appointment_notification_outbox::enqueue($newRow,'save',true,'',$localRow);
        $tick=time();
        Appointment_notification_outbox::process($tick);
        Appointment_notification_outbox::process($tick+31);
        $changed=$job($partialId);
        $newDue=strtotime($changed['reminder_at'].' UTC');
        $this->verify($newDue===(new DateTimeImmutable($later['start_datetime'],$localZone))->getTimestamp()-86400 &&
            $newDue>$due,'Changed appointment did not reschedule the reminder.');
        $changedMail=array_values(array_filter($inbox(),fn($m)=>array_column($m['To'],'Address')===['partial-resend@example.org']))[0];
        $received=json_decode((string)$mail->get('api/v1/message/'.$changedMail['ID'])->getBody(),true);
        $this->verify(str_contains($received['HTML'],'<del ') && str_contains($received['Text'],'booking/reschedule/'),
            'Missing previous slot on local reschedule.');
        $this->db->update('users',['email'=>'another@example.org'],['id'=>$localRow['id_users_customer']]);
        $beforeStale=count($inbox());
        Appointment_reminder::process($newDue);
        $this->verify(count($inbox())===$beforeStale && !$job($partialId)['reminder_at'] && !$job($manualId)['reminder_at'],
            'Changed recipient or expired reminder was sent.');
        $this->passed('Local update with comparison, reminder replan, changed address and late wake-up ignored');
        // Exercise the new administration surface without changing real calendars or sending mail.
        $this->cache->delete('rate_limit_key_127.0.0.1');
        $this->cache->delete('rate_limit_tmp_127.0.0.1');
        $preConsole=$snapshot();
        $messagesBefore=count($inbox());
        $gallery=($this->webGet)('mail_center/visuals');
        $body=(string)$gallery->getBody();
        $this->verify($gallery->getStatusCode()===200 && substr_count($body,'data-letter="')===9 &&
            str_contains($body,'provider-date') && str_contains($body,'customer-reminder') &&
            !str_contains($body,'provider-reminder') && !str_contains($body,'partial-resend@example.org'),
            'Unexpected gallery: '.substr(trim(strip_tags($body)),0,230));
        $this->verify(($this->webGet)('integrations')->getStatusCode()===200 &&
            ($this->webGet)('mirotalk_settings')->getStatusCode()===200 &&
            ($this->webGet)('mirotalk_settings/save')->getStatusCode()===405,'Integration routes failed.');
        $cfg=['complete'=>'1','base'=>'https://video.example.invalid','enabled'=>'1'];
        $restoreCfg=['complete'=>'1','base'=>setting('owavi_mirotalk_base'),'enabled'=>setting('owavi_mirotalk_enabled')];
        foreach ($this->db->get('services')->result_array() as $item) {
            $sid=$item['id'];
            $cfg['modes'][$sid]='choice';
            $restoreCfg['modes'][$sid]=setting('owavi_mirotalk_service_'.$sid,'onsite');
        }
        ($this->guardedPost)('mirotalk_settings/save',array_replace($cfg,['base'=>'http://example.invalid']));
        $this->verify(setting('owavi_mirotalk_enabled')===$restoreCfg['enabled'] && setting('owavi_mirotalk_base')===$restoreCfg['base'],'Invalid URL changed MiroTalk settings.');
        $saved=($this->guardedPost)('mirotalk_settings/save',$cfg);
        $this->verify($saved->getStatusCode()===303 && setting('owavi_mirotalk_enabled')==='1' &&
            setting('owavi_mirotalk_service_'.$sid)==='choice','MiroTalk per-service save failed.');
        ($this->guardedPost)('mirotalk_settings/save',$restoreCfg);
        $this->passed('Nine email previews, MiroTalk HTTP validation and persistent per-service configuration');
        $logUrl='mail_center/clear_history';
        $this->verify(($this->webGet)($logUrl)->getStatusCode()===405 &&
            ($this->guardedPost)($logUrl,[])->getStatusCode()===400,'Unsafe log clearing request.');
        $claim=function($id) {
            $page=(string)($this->webGet)('mail_center',['appointment'=>$id])->getBody();
            preg_match('/name="last" value="([0-9]+)"/',$page,$last);
            preg_match('/name="token" value="([a-f0-9]{64})"/',$page,$token);
            return ['last'=>$last[1]??0,'token'=>$token[1]??'','appointment'=>$id,'confirm'=>'clear'];
        };
        $plan=$claim($partialId);
        $this->verify(($this->guardedPost)($logUrl,array_replace($plan,['appointment'=>0]))->getStatusCode()===400,'Journal scope tampering.');
        $started=Mail_attempt::begin($partialId,'update','customer',null);
        $otherCount=$this->db->where('appointment_id',$manualId)->count_all_results('mail_attempts');
        $this->verify(($this->guardedPost)($logUrl,$plan)->getStatusCode()===303 &&
            !$this->db->where(['appointment_id'=>$partialId,'kind'=>'reminder'])->count_all_results('mail_attempts') &&
            $this->db->where('appointment_id',$manualId)->count_all_results('mail_attempts')===$otherCount && $otherCount>0,
            'Filtered purge scope failed.');
        $all=$claim(0);
        Mail_attempt::skipped($partialId,'update','customer',null,'disabled');
        $later=(int)$this->db->insert_id();
        $this->verify(($this->guardedPost)($logUrl,$all)->getStatusCode()===303 &&
            $this->db->where_in('id',[$started,$later])->count_all_results('mail_attempts')===2 &&
            !$this->db->where('appointment_id',$manualId)->where('kind','update')->count_all_results('mail_attempts') &&
            $this->db->where('appointment_id',$partialId)->where('kind','resend')->count_all_results('mail_attempts')>0 &&
            $snapshot()===$preConsole && count($inbox())===$messagesBefore,'Clearing mail journal changed jobs, new entries, throttle or appointments.');
        $this->passed('Journal purge: POST, scoped confirmation, preserved started attempts, later messages, resend throttle and outbox');
        // Isolate the subsequent offline recovery exercise from these disposable local fixtures.
        $ids=[$manualId,$bothId,$partialId];
        $clients=array_column($this->db->where_in('id',$ids)->get('appointments')->result_array(),'id_users_customer');
        foreach (['mail_attempts','appointment_notification_outbox'] as $table) {
            $this->db->where_in('appointment_id',$ids)->delete($table);
        }
        $this->db->where_in('id',$ids)->where('owavi_local_restore',1)->delete('appointments');
        $this->db->where_in('id',$clients)->delete('users');
        $this->passed('Resend: paused queue, saved email and time, separate audiences, both, no replay, no duplicate on resume, private list and no DAV write');
        $this->customers_model->save($customer);
        $this->remove($forged.'.ics');
        $this->unavailabilities_model->delete($blocked);
        $this->db->delete('user_settings',['id_users'=>$peer]);
        $this->db->delete('users',['id'=>$peer]);
        $this->remove('untrusted-fixture.ics'); // disposable fixture teardown after preservation assertions
        $this->sync();
    }

    private function recoverySetup(): void
    {
        $this->today = new DateTimeImmutable('today', new DateTimeZone('Europe/Paris'));
        $this->provider = $this->providers_model->get()[0];
        $this->remote = new Client(['base_uri' => self::URL, 'auth' => [self::USER, self::PASSWORD, strtolower(getenv('EA_BAIKAL_AUTH_TYPE') ?: 'Basic')]]);
    }

    private function recoveryRecords(): array
    {
        $records = $this->appointments_model->get(null, null, null, 'id ASC');
        $this->verify(count($records) === 2, 'Expected exactly two recovery records.');
        return $records;
    }

    public function recovery_prepare(): void
    {
        try {
            $this->recoverySetup();
            $customer = $this->customers_model->get()[0];
            $service = $this->services_model->get()[0];
            foreach ([20, 21] as $day) {
                $this->appointments_model->save([
                    'start_datetime' => $this->day($day, '10:00:00'), 'end_datetime' => $this->day($day, '10:30:00'),
                    'id_users_provider' => $this->provider['id'], 'id_users_customer' => $customer['id'],
                    'id_services' => $service['id'], 'notes' => 'Recovery fixture',
                ]);
            }
            $this->sync();
            $this->recoveryRecords();
            fwrite(STDERR, "RECOVERY PREPARED\n");
            exit(0);
        } catch (Throwable $e) { fwrite(STDERR, (string) $e . "\n"); exit(1); }
    }

    public function recovery_offline(): void
    {
        try {
            $this->recoverySetup();
            [$edit, $delete] = $this->recoveryRecords();
            $edit['start_datetime'] = $this->day(20, '14:00:00');
            $edit['end_datetime'] = $this->day(20, '14:30:00');
            $this->appointments_model->save($edit);
            $this->synchronization->sync_appointment_saved($edit, $this->services_model->get()[0], $this->provider,
                $this->customers_model->get()[0], []);
            $this->appointments_model->delete($delete['id']);
            $this->synchronization->sync_appointment_deleted($delete, $this->provider);
            // A brand new record committed without calling the synchronization hook must likewise be recovered.
            $this->appointments_model->save([
                'start_datetime' => $this->day(22, '10:00:00'), 'end_datetime' => $this->day(22, '10:30:00'),
                'id_users_provider' => $this->provider['id'], 'id_users_customer' => $this->customers_model->get()[0]['id'],
                'id_services' => $this->services_model->get()[0]['id'], 'notes' => 'Offline create',
            ]);
            $rows = array_values(array_filter(Caldav_journal::entries($this->provider), fn($r) => $r['state'] === 'pending'));
            $this->verify(count($rows) === 3 && count(array_filter($rows, fn($r) => $r['action'] === 'delete')) === 1,
                'Save/create/delete intents were not durably recorded.');
            foreach ($rows as $row) {
                if ($row['appointment_id'] == $edit['id'] || $row['appointment_id'] == $delete['id']) {
                    $this->verify((int) $row['attempts'] === 1 && $row['retry_at'] > gmdate('Y-m-d H:i:s'), 'No retry backoff persisted.');
                }
            }
            fwrite(STDERR, "RECOVERY OFFLINE PERSISTED\n");
            exit(0);
        } catch (Throwable $e) { fwrite(STDERR, (string) $e . "\n"); exit(1); }
    }

    public function recovery_check(): void
    {
        try {
            $this->recoverySetup();
            $rows = Caldav_journal::entries($this->provider);
            $this->verify(!Caldav_journal::hasUnsettled($this->provider), 'Retry did not clear the journal.');
            [$edited, $created] = $this->recoveryRecords();
            $this->verify($edited['start_datetime'] === $this->day(20, '14:00:00') &&
                $this->caldav_sync->get_event($this->provider, $edited['id_caldav_calendar'])['start_datetime'] === $edited['start_datetime'],
                'Recovering the queued update failed.');
            $this->verify(!empty($created['id_caldav_calendar']) &&
                $this->caldav_sync->get_event($this->provider, $created['id_caldav_calendar'])['start_datetime'] === $created['start_datetime'],
                'Recovering the queued create failed.');
            $deleted = array_values(array_filter($rows, fn($r) => $r['state'] === 'deleted' &&
                $r['appointment_id'] == $edited['id'] + 1));
            $this->verify(count($deleted) === 1 && $this->caldav_sync->get_event($this->provider, $deleted[0]['uid']) === null &&
                $this->busy($deleted[0]['uid']) === [], 'Recovering the queued deletion failed.');
            $this->sync();
            $this->recoveryRecords();
            fwrite(STDERR, "RECOVERY PASSED\n");
            exit(0);
        } catch (Throwable $e) { fwrite(STDERR, (string) $e . "\n"); exit(1); }
    }

}
