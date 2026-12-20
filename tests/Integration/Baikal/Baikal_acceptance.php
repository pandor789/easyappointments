<?php defined('BASEPATH') or exit('No direct script access allowed');

/**
 * CLI-only acceptance harness copied into application/controllers by the CI workflow.
 * Real EA models, synchronization controller, MySQL and Baikal HTTP. No mocks.
 */
use GuzzleHttp\Client;
use Sabre\VObject\Reader;

require_once APPPATH . 'controllers/Caldav.php';

class Baikal_acceptance extends EA_Controller
{
    private const URL = 'http://127.0.0.1:8100/dav.php/calendars/ea-ci/default/';
    private const USER = 'ea-ci';
    private const PASSWORD = 'ea-ci-disposable-password';

    private Client $remote;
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
        return $this->today->modify("+$days days")->format('Y-m-d') . ' ' . $time;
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
            'Unexpected controller response: ' . json_encode($result));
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
        $calendar->VEVENT->DTSTART->setDateTime(new DateTimeImmutable($start, $this->today->getTimezone())->setTimezone(new DateTimeZone('UTC')));
        $calendar->VEVENT->DTEND->setDateTime(new DateTimeImmutable($end, $this->today->getTimezone())->setTimezone(new DateTimeZone('UTC')));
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

    private function exercise(): void
    {
        $this->today = new DateTimeImmutable('today', new DateTimeZone('Europe/Paris'));
        $this->remote = new Client([
            'base_uri' => self::URL, 'auth' => [self::USER, self::PASSWORD],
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

        // Remote client appointment cancellation and disappearance never delete the local business record.
        $remote = $this->remote->get($href);
        $cancelled = Reader::read((string) $remote->getBody());
        $cancelled->VEVENT->STATUS = 'CANCELLED';
        $this->put($href, $cancelled->serialize(), $remote->getHeaderLine('ETag'));
        $this->sync(false, 'manual review');
        $this->verify($this->appointments_model->find($id)['id_caldav_calendar'] === $uid, 'Remote cancellation lost appointment.');
        $this->remove($href);
        $this->sync(false, 'manual review');
        $this->verify($this->appointments_model->find($id)['id_caldav_calendar'] === $uid, 'Remote removal lost appointment.');
        $this->passed('Remote cancellation and deletion preserve customer appointment for manual review');

        // Restore the remote event with the same UID and exercise the real EA deletion hook.
        $restored = $this->appointments_model->find($id);
        $restored['id_caldav_calendar'] = null;
        $this->verify($this->caldav_sync->save_appointment($restored, $service, $this->provider, $customer) === $uid,
            'Could not restore isolated event.');
        $this->sync();
        $appointment = $this->appointments_model->find($id);
        $this->synchronization->sync_appointment_deleted($appointment, $this->provider);
        $this->appointments_model->delete($id);
        $this->verify($this->remote->get($href, ['http_errors' => false])->getStatusCode() === 404,
            'EA deletion hook did not delete remote appointment.');
        $this->sync();
        $this->verify($this->appointments_model->get() === [], 'Deleted appointment reappeared.');
        $this->passed('EA deletion removes remote appointment and does not recreate it');
    }
}
