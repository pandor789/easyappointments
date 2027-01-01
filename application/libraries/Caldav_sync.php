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

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\CurlHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Jsvrcek\ICS\Exception\CalendarEventException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;
use Sabre\VObject\Component\VEvent;
use Sabre\VObject\Reader;

/**
 * Caldav sync library.
 *
 * Handles CalDAV related operations using Guzzle.
 *
 * @package Libraries
 */
require_once APPPATH . 'libraries/Caldav_journal.php';

class Caldav_revision_conflict extends RuntimeException {}

class Caldav_sync
{
    private ?string $last_write_etag = null;
    private ?array $last_write_projection = null;

    public function last_write_etag(): ?string
    {
        return $this->last_write_etag;
    }

    public function last_write_projection(): ?array
    {
        return $this->last_write_projection;
    }

    /**
     * Host that the administrator confirmed for the current request, before it is stored.
     */
    private ?string $pending_allowed_host = null;

    /**
     * @var EA_Controller|CI_Controller
     */
    protected EA_Controller|CI_Controller $CI;

    /**
     * Caldav_sync constructor.
     *
     * This method initializes the Caldav client class and the Calendar service class so that they can be used by the
     * other methods.
     *
     * @throws Exception If there is an issue with the initialization.
     */
    public function __construct()
    {
        $this->CI = &get_instance();

        $this->CI->load->model('appointments_model');
        $this->CI->load->model('customers_model');
        $this->CI->load->model('providers_model');
        $this->CI->load->model('services_model');

        $this->CI->load->library('ics_file');
    }

    /**
     * Add an appointment record to the connected CalDAV calendar.
     *
     * @param array $appointment Appointment record.
     * @param array $service Service record.
     * @param array $provider Provider record.
     * @param array $customer Customer record.
     *
     * @return string|null Returns the event ID
     *
     * @throws CalendarEventException If there's an issue generating the ICS file.
     */
    public function save_appointment(array $appointment, array $service, array $provider, array $customer, ?string $expected_etag = null): ?string
    {
        // Defense in depth: even a direct invocation cannot export local blocks.
        if (!empty($appointment['is_unavailability']) || empty($appointment['id_users_customer']) ||
            empty($appointment['id_services'])) {
            throw new RuntimeException('Only customer appointments may be exported to CalDAV.');
        }
        try {
            // Reuse the journal UID even on a retry before the local mapping was acknowledged.
            $entry = Caldav_journal::row($provider, (int)$appointment['id']);
            $caldav_event_id = $appointment['id_caldav_calendar'] ?: ($entry['uid'] ?? '');
            if (!$caldav_event_id) throw new RuntimeException('No durable mirror identity.');
            Caldav_journal::assertOwned($provider, $caldav_event_id, (int) $appointment['id']);
            $copy = $appointment;
            $copy['id_caldav_calendar'] = $caldav_event_id;
            $ics_file = $this->get_appointment_ics_file($copy,$service,$provider,$customer);
            $client = $this->get_http_client_for_provider($provider);

            $this->put_event(
                $client,
                $provider['settings']['caldav_url'],
                $caldav_event_id,
                $ics_file,
                !empty($appointment['id_caldav_calendar']),
                new DateTimeZone($provider['timezone']),
                $expected_etag,
            );

            return $caldav_event_id;
        } catch (GuzzleException $e) {
            $this->handle_guzzle_exception($e, 'Failed to save CalDAV appointment event');

            // Propagate so the controller can report the failure to the user.
            throw $e;
        }
    }

    /**
     * Add an unavailability record to the connected CalDAV calendar.
     *
     * @param array $unavailability Appointment record.
     * @param array $provider Provider record.
     *
     * @return string|null Returns the event ID
     *
     * @throws CalendarEventException If there's an issue generating the ICS file.
     */
    public function save_unavailability(array $unavailability, array $provider, ?string $expected_etag = null): ?string
    {
        throw new RuntimeException('Internal booking restrictions must not be exported to CalDAV.');
    }

    /**
     * Delete an existing appointment from Caldav Calendar.
     *
     * @param array $provider Provider data.
     * @param string $caldav_event_id The Caldav Calendar event ID to be removed.
     */
    public function delete_event(array $provider, string $caldav_event_id, ?string $expected_etag = null): void
    {
        Caldav_journal::assertOwned($provider, $caldav_event_id);
        if (str_contains($caldav_event_id, '-RECURRENCE-')) {
            throw new RuntimeException('An occurrence of a recurring CalDAV event cannot be deleted independently.');
        }

        try {
            $client = $this->get_http_client_for_provider($provider);
            $this->delete_event_resource($client, $provider['settings']['caldav_url'], $caldav_event_id, $expected_etag);
        } catch (GuzzleException $e) {
            $this->handle_guzzle_exception($e, 'Failed to delete CalDAV event');
            throw $e;
        }
    }

    private function delete_event_resource(Client $client, string $calendar_url, string $uid, ?string $expected_etag = null): void
    {
        $resource = $this->read_event_resource($client, $calendar_url, $uid);

        if ($resource === null) {
            return; // A successful UID lookup confirmed that the event is already gone.
        }

        if ($expected_etag !== null && $resource['etag'] !== $expected_etag) {
            throw new Caldav_revision_conflict('Remote revision changed before deletion.');
        }

        // Do not delete a resource that changed between the read and the deletion.
        if ($resource['etag'] === '' || $resource['recurring']) {
            throw new RuntimeException('Cannot delete an unversioned CalDAV event or a recurring series.');
        }

        $client->request('DELETE', $resource['uri'], [
            'headers' => ['If-Match' => $resource['etag']],
        ]);
    }

    /**
     * Get a Caldav Calendar event.
     *
     * @param array $provider Provider Data.
     * @param string $caldav_event_id CalDAV calendar event ID.
     *
     * @return array|null
     * @throws Exception If there’s an issue parsing the ICS data.
     */
    public function get_event(array $provider, string $caldav_event_id): ?array
    {
        try {
            $client = $this->get_http_client_for_provider($provider);
            $resource = $this->read_event_resource($client, $provider['settings']['caldav_url'], $caldav_event_id);

            if ($resource === null) {
                return null;
            }

            return $this->convert_caldav_event_to_array_event(
                $resource['event'],
                new DateTimeZone($provider['timezone']),
            );
        } catch (GuzzleException $e) {
            $this->handle_guzzle_exception($e, 'Failed to get CalDAV event');
            throw $e;
        }
    }

    /** Read the actual server revision; absence is valid only on a readable calendar. */
    public function get_event_revision(array $provider, string $uid): ?array
    {
        $client = $this->get_http_client_for_provider($provider);
        $this->assert_caldav_calendar_collection($client);
        $resource = $this->read_event_resource($client, $provider['settings']['caldav_url'], $uid);
        if ($resource === null) {
            return null;
        }
        if (!$resource['etag']) {
            throw new RuntimeException('Calendar resource is missing an ETag.');
        }
        return [
            'etag' => $resource['etag'],
            'instance' => (string)($resource['event']->{'X-EA-INSTANCE'} ?? ''),
            'recurring' => $resource['recurring'],
            'event' => $this->convert_caldav_event_to_array_event($resource['event'], new DateTimeZone($provider['timezone'])),
        ];
    }

    /**
     * Return NULL only after a successful calendar query proves that the UID is absent.
     * A 404 for a guessed resource URI, a missing calendar, an invalid response or a failed
     * request is not proof that the event was deleted.
     *
     * @return array{uri: string, etag: string, event: VEvent, recurring: bool}|null
     */
    private function read_event_resource(Client $client, string $calendar_url, string $uid): ?array
    {
        $uri = $this->get_caldav_event_uri($calendar_url, $uid);

        try {
            $response = $client->request('GET', $uri);
        } catch (RequestException $e) {
            if (!$e->hasResponse() || $e->getResponse()->getStatusCode() !== 404) {
                throw $e;
            }

            $uri = $this->find_event_uri($client, $uid);

            if ($uri === null) {
                return null;
            }

            // A second 404, after the query found the UID, indicates a race or inconsistent server.
            // Propagate it, rather than deleting the local record.
            $response = $client->request('GET', $uri);
        }

        $calendar = Reader::read((string) $response->getBody());

        if (!isset($calendar->VEVENT) || (string) $calendar->VEVENT->UID !== $uid) {
            throw new RuntimeException('CalDAV returned an unexpected event UID.');
        }

        return [
            'uri' => $uri,
            'etag' => $response->getHeaderLine('ETag'),
            'event' => $calendar->VEVENT,
            'recurring' => count($calendar->select('VEVENT')) > 1 ||
                isset($calendar->VEVENT->RRULE) || isset($calendar->VEVENT->RDATE) ||
                isset($calendar->VEVENT->{'RECURRENCE-ID'}) || isset($calendar->VEVENT->EXDATE),
        ];
    }

    /**
     * Get all the events between the sync period.
     *
     * @param array $provider Provider data.
     * @param string $start_date_time The start date of sync period.
     * @param string $end_date_time The end date of sync period.
     *
     * @return array
     * @throws Exception If there's an issue with event fetching or parsing.
     */
    public function get_sync_events(array $provider, string $start_date_time, string $end_date_time): array
    {
        try {
            $client = $this->get_http_client_for_provider($provider);
            $timezone = new DateTimeZone($provider['timezone']);
            // Some CalDAV servers can return an empty REPORT at a parent collection.
            // Verify that this is the specific readable calendar before accepting an empty snapshot.
            $this->assert_caldav_calendar_collection($client);
            $response = $this->fetch_events($client, $start_date_time, $end_date_time, $timezone);

            return $this->parse_calendar_report($response, $start_date_time, $end_date_time, $timezone);
        } catch (GuzzleException $e) {
            $this->handle_guzzle_exception($e, 'Failed to get CalDAV sync events');
            throw $e;
        }
    }

    /**
     * Read a complete DAV multistatus response. An empty successful report is valid, but
     * a failed propstat, missing calendar-data or malformed XML must never become an empty
     * calendar. Use namespace URIs instead of the server's arbitrary namespace prefixes.
     *
     * @return array<string, string> Resource href => iCalendar data.
     */
    private function read_calendar_report(ResponseInterface $response): array
    {
        if ($response->getStatusCode() !== 207) {
            throw new RuntimeException('Expected a CalDAV 207 Multi-Status response.');
        }

        $previous_setting = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string((string) $response->getBody(), SimpleXMLElement::class, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous_setting);
        }

        if ($xml === false) {
            throw new RuntimeException('Invalid CalDAV multistatus XML.');
        }

        $xml->registerXPathNamespace('dav', 'DAV:');
        if (!$xml->xpath('/dav:multistatus')) {
            throw new RuntimeException('Invalid CalDAV multistatus root.');
        }

        $resources = [];
        foreach ($xml->children('DAV:')->response as $element) {
            $dav = $element->children('DAV:');
            $href = trim((string) $dav->href);

            if ($href === '' || array_key_exists($href, $resources)) {
                throw new RuntimeException('Missing or duplicate CalDAV resource href.');
            }

            if (isset($dav->status) && !$this->is_successful_dav_status((string) $dav->status)) {
                throw new RuntimeException('CalDAV reported a failed resource status.');
            }

            $calendar_data = null;
            foreach ($dav->propstat as $propstat) {
                $properties = $propstat->children('DAV:');
                $caldav = $properties->prop->children('urn:ietf:params:xml:ns:caldav');

                if (isset($caldav->{'calendar-data'})) {
                    if (!$this->is_successful_dav_status((string) $properties->status)) {
                        throw new RuntimeException('CalDAV reported failed calendar-data access.');
                    }
                    $calendar_data = (string) $caldav->{'calendar-data'};
                }
            }

            if ($calendar_data === null || trim($calendar_data) === '') {
                throw new RuntimeException('CalDAV report did not include complete calendar data.');
            }

            $resources[$href] = $calendar_data;
        }

        return $resources;
    }

    private function is_successful_dav_status(string $status): bool
    {
        return preg_match('/^HTTP\/\S+\s+2\d{2}(?:\s|$)/i', trim($status)) === 1;
    }

    private function parse_calendar_report(
        ResponseInterface $response,
        string $start_date_time,
        string $end_date_time,
        DateTimeZone $timezone,
    ): array {
        $events = [];

        foreach ($this->read_calendar_report($response) as $ics_contents) {
            $events = array_merge(
                $events,
                $this->expand_ics_content($ics_contents, $start_date_time, $end_date_time, $timezone),
            );
        }

        return $events;
    }

    private function expand_ics_content(
        string $ics_contents,
        string $start_date_time,
        string $end_date_time,
        DateTimeZone $timezone_object,
    ): array {
        $vcalendar = Reader::read($ics_contents);

        if (!isset($vcalendar->VEVENT)) {
            throw new RuntimeException('CalDAV calendar data does not contain a VEVENT.');
        }

        // Expansion strips RRULE/RDATE and may omit RECURRENCE-ID on the first instance.
        // Remember the series UIDs so every projected instance can be refreshed safely.
        $recurring_uids = [];
        foreach ($vcalendar->VEVENT as $event) {
            if (isset($event->RRULE) || isset($event->RDATE) || isset($event->{'RECURRENCE-ID'}) || isset($event->EXDATE)) {
                $recurring_uids[(string) $event->UID] = true;
            }
        }

        $expanded_vcalendar = $vcalendar->expand(
            new DateTime($start_date_time, $timezone_object),
            new DateTime($end_date_time, $timezone_object),
            $timezone_object,
        );

        $events = [];
        if (isset($expanded_vcalendar->VEVENT)) {
            foreach ($expanded_vcalendar->VEVENT as $event) {
                $converted = $this->convert_caldav_event_to_array_event($event, $timezone_object);
                $uid = (string) $event->UID;
                if (isset($recurring_uids[$uid])) {
                    $converted['id'] = $uid . '-RECURRENCE-' . (string) $event->DTSTART;
                }
                $events[] = $converted;
            }
        }

        return $events;
    }

    /**
     * Common error handling for the CalDAV requests.
     *
     * @param GuzzleException $e
     * @param string $message
     *
     * @return void
     */
    private function handle_guzzle_exception(GuzzleException $e, string $message): void
    {
        // Guzzle throws a RequestException for HTTP errors

        if ($e instanceof RequestException && $e->hasResponse()) {
            // Handle HTTP error response

            $response = $e->getResponse();

            $status_code = $response->getStatusCode();

            $guzzle_info = '(Status Code: ' . $status_code . '): ' . $response->getBody()->getContents() . PHP_EOL;
        } else {
            // Handle other request errors

            $guzzle_info = $e->getMessage();
        }

        log_message('error', $message . ' ' . $guzzle_info);
    }

    /**
     * @throws Exception If there is an invalid CalDAV URL or credentials.
     * @throws GuzzleException If there’s an issue with the HTTP request.
     */
    private function get_http_client(string $caldav_url, string $caldav_username, string $caldav_password): Client
    {
        $pinned_ip = $this->assert_safe_caldav_url($caldav_url);

        if (!$caldav_username) {
            throw new InvalidArgumentException('Missing CalDAV username');
        }

        if (!$caldav_password) {
            throw new InvalidArgumentException('Missing CalDAV password');
        }

        $base_uri = new Uri(rtrim($caldav_url, '/') . '/');

        // The cURL handler supports server-driven Basic/Digest negotiation for every DAV
        // method, including conditional PUT/DELETE. The same-origin middleware still
        // validates each request before the credentials can be sent.
        $handler_stack = HandlerStack::create(new CurlHandler());

        // Pushed last, this runs after the redirect middleware, so it also sees the requests that a redirect or an
        // absolute href in a server response leads to. Neither may leave the server that was checked above.
        $handler_stack->push(
            Middleware::mapRequest(function (RequestInterface $request) use ($base_uri) {
                if (!$this->is_same_origin($request->getUri(), $base_uri)) {
                    throw new RequestException(
                        'CalDAV request to another server is not allowed: ' . $request->getUri(),
                        $request,
                    );
                }

                return $request;
            }),
        );

        $options = [
            'base_uri' => $base_uri,
            'connect_timeout' => 15,
            'timeout' => 30,
            'headers' => [
                'Content-Type' => 'text/xml',
            ],
            'handler' => $handler_stack,
            'allow_redirects' => ['strict' => true, 'max' => 5],
            'curl' => [
                CURLOPT_HTTPAUTH => CURLAUTH_BASIC | CURLAUTH_DIGEST,
                CURLOPT_USERPWD => $caldav_username . ':' . $caldav_password,
            ],
        ];

        // Connect to the address that was checked, instead of letting cURL resolve the host again, as a second lookup
        // may return a private address (DNS rebinding).
        if ($pinned_ip) {
            $port = $base_uri->getPort() ?? ($base_uri->getScheme() === 'https' ? 443 : 80);

            $address = str_contains($pinned_ip, ':') ? '[' . $pinned_ip . ']' : $pinned_ip;

            $options['curl'][CURLOPT_RESOLVE] = [$base_uri->getHost() . ':' . $port . ':' . $address];
        }

        return new Client($options);
    }

    /**
     * Check whether both URIs point to the same scheme, host and port.
     */
    private function is_same_origin(UriInterface $uri, UriInterface $base_uri): bool
    {
        return strtolower($uri->getScheme()) === strtolower($base_uri->getScheme()) &&
            strtolower($uri->getHost()) === strtolower($base_uri->getHost()) &&
            $uri->getPort() === $base_uri->getPort();
    }

    /**
     * Ensure CalDAV URLs are valid and point to public network destinations.
     *
     * @return string|null The checked address to connect to, or NULL when the host needs no resolving (an IP address
     * or a host allowed by the administrator).
     */
    private function assert_safe_caldav_url(string $caldav_url): ?string
    {
        if (!filter_var($caldav_url, FILTER_VALIDATE_URL)) {
            throw new InvalidArgumentException('Invalid CalDAV URL provided.');
        }

        $scheme = strtolower((string) parse_url($caldav_url, PHP_URL_SCHEME));
        $host = trim((string) parse_url($caldav_url, PHP_URL_HOST), '[]');

        if (!in_array($scheme, ['http', 'https'], true) || empty($host) ||
            parse_url($caldav_url, PHP_URL_USER) !== null || parse_url($caldav_url, PHP_URL_PASS) !== null ||
            parse_url($caldav_url, PHP_URL_QUERY) !== null || parse_url($caldav_url, PHP_URL_FRAGMENT) !== null) {
            throw new InvalidArgumentException('Invalid CalDAV URL provided.');
        }

        // Hosts that an administrator allowed in the CalDAV integration settings are trusted as they are, so that
        // installations with a CalDAV server on the local network can still reach it.
        if (in_array(strtolower($host), $this->get_allowed_hosts(), true)) {
            return null;
        }

        $resolved_ips = $this->resolve_host_ips($host);

        // Name the host in both messages: it is the value the administrator has to add to the allowed connection
        // URLs, and the calendar page shows the message as it is.
        if (empty($resolved_ips)) {
            throw new InvalidArgumentException('CalDAV URL host cannot be resolved: ' . $host);
        }

        foreach ($resolved_ips as $resolved_ip) {
            if (!$this->is_public_ip($resolved_ip)) {
                throw new InvalidArgumentException('CalDAV URL host is not allowed: ' . $host);
            }
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return null;
        }

        // Prefer IPv4, as servers without IPv6 connectivity would otherwise fail to connect to hosts that have both.
        $ipv4_ips = array_filter($resolved_ips, fn($ip) => filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4));

        return reset($ipv4_ips) ?: $resolved_ips[0];
    }

    /**
     * Check whether the IP address belongs to the public network.
     */
    private function is_public_ip(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }

        $binary = inet_pton($ip);

        if (strlen($binary) === 4) {
            // Shared address space (100.64.0.0/10), used by carrier-grade NAT and some cloud metadata services.
            return !(ord($binary[0]) === 100 && (ord($binary[1]) & 0xc0) === 64);
        }

        // Check the IPv4 address that these IPv6 addresses carry: IPv4-compatible (::/96), IPv4-mapped
        // (::ffff:0:0/96), NAT64 (64:ff9b::/96) and 6to4 (2002::/16). The PHP filter does not look into all of them.
        $embedded_ipv4 = match (true) {
            str_starts_with($binary, str_repeat("\0", 12)),
            str_starts_with($binary, str_repeat("\0", 10) . "\xff\xff"),
            str_starts_with($binary, "\x00\x64\xff\x9b" . str_repeat("\0", 8))
                => substr($binary, 12, 4),
            str_starts_with($binary, "\x20\x02") => substr($binary, 2, 4),
            default => null,
        };

        if ($embedded_ipv4 !== null) {
            return $this->is_public_ip(inet_ntop($embedded_ipv4));
        }

        // Local-use NAT64 (64:ff9b:1::/48), Teredo (2001::/32), documentation (2001:db8::/32) and discard (100::/64)
        // addresses either tunnel into other networks or are never public.
        foreach (
            ["\x00\x64\xff\x9b\x00\x01", "\x20\x01\x00\x00", "\x20\x01\x0d\xb8", "\x01\x00" . str_repeat("\0", 6)]
            as $prefix
        ) {
            if (str_starts_with($binary, $prefix)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Get the host of the provided CalDAV URL when it may not be reached as things stand.
     *
     * Returns NULL when the URL is fine, so that the caller can offer to allow the host instead of only reporting a
     * failure.
     */
    public function get_blocked_host(string $caldav_url): ?string
    {
        try {
            $this->assert_safe_caldav_url($caldav_url);
        } catch (InvalidArgumentException) {
            return strtolower(trim((string) parse_url($caldav_url, PHP_URL_HOST), '[]')) ?: null;
        }

        return null;
    }

    /**
     * Add the host of the provided CalDAV URL to the allowed connection URLs.
     *
     * Only call this once the administrator has confirmed the host, as it lifts the private address check for it.
     */
    public function allow_host(string $caldav_url): void
    {
        $host = strtolower(trim((string) parse_url($caldav_url, PHP_URL_HOST), '[]'));

        if (!$host || in_array($host, $this->get_allowed_hosts(), true)) {
            return;
        }

        // Only allow the host for the request at hand, so that a connection attempt that turns out to be wrong does
        // not leave it permanently allowed. Call persist_allowed_host() once the connection actually worked.
        $this->pending_allowed_host = $host;
    }

    /**
     * Store the host that allow_host() confirmed for the current request.
     *
     * Only call this after the connection test succeeded, otherwise a failed attempt would widen the allowed
     * connection URLs for good.
     */
    public function persist_allowed_host(): void
    {
        if (!$this->pending_allowed_host) {
            return;
        }

        $allowed_hosts = trim((string) setting('caldav_allowed_hosts', ''));

        setting([
            'caldav_allowed_hosts' =>
                $allowed_hosts === ''
                    ? $this->pending_allowed_host
                    : $allowed_hosts . "\n" . $this->pending_allowed_host,
        ]);

        $this->pending_allowed_host = null;
    }

    /**
     * Get the hosts that are allowed to resolve to a private or reserved address.
     *
     * Administrators maintain the list in the CalDAV integration settings, where every line holds either a full
     * connection URL or a bare host name.
     */
    private function get_allowed_hosts(): array
    {
        $allowed_hosts = [];

        foreach (preg_split('/[\s,]+/', (string) setting('caldav_allowed_hosts', '')) as $entry) {
            if ($entry === '') {
                continue;
            }

            $host = parse_url($entry, PHP_URL_HOST) ?: $entry;

            $allowed_hosts[] = strtolower(trim((string) $host, '[]'));
        }

        if ($this->pending_allowed_host) {
            $allowed_hosts[] = $this->pending_allowed_host;
        }

        return $allowed_hosts;
    }

    /**
     * Resolve all reachable IPv4/IPv6 addresses for the provided host.
     */
    private function resolve_host_ips(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }

        $resolved_ips = [];

        $dns_records = dns_get_record($host, DNS_A + DNS_AAAA);

        if ($dns_records !== false) {
            foreach ($dns_records as $dns_record) {
                if (!empty($dns_record['ip'])) {
                    $resolved_ips[] = $dns_record['ip'];
                }

                if (!empty($dns_record['ipv6'])) {
                    $resolved_ips[] = $dns_record['ipv6'];
                }
            }
        }

        if (empty($resolved_ips)) {
            $ipv4_hosts = gethostbynamel($host);

            if (is_array($ipv4_hosts)) {
                $resolved_ips = array_merge($resolved_ips, $ipv4_hosts);
            }
        }

        return array_values(array_unique($resolved_ips));
    }

    /**
     * @throws Exception
     * @throws GuzzleException
     */
    public function test_connection(string $caldav_url, string $caldav_username, string $caldav_password): void
    {
        try {
            $client = $this->get_http_client($caldav_url, $caldav_username, $caldav_password);

            // A PROPFIND on the provided URL is the only request that always requires the read
            // privilege on that exact resource, which makes it the reliable credential check.
            // Calendar queries (REPORT) are answered with an empty multistatus by some servers
            // (e.g. SabreDAV/Baikal) when the URL points to a parent collection, even if the
            // credentials are wrong - the authentication error would then only surface later,
            // during the synchronization.
            $this->assert_caldav_calendar_collection($client);

            // Fetch some events to see if the calendar queries work as expected as well.
            $start_date_time = date('Y-m-d 00:00:00');
            $end_date_time = date('Y-m-d 23:59:59');

            $server_timezone_object = new DateTimeZone(date_default_timezone_get());

            $response = $this->fetch_events($client, $start_date_time, $end_date_time, $server_timezone_object);
            $this->read_calendar_report($response);
        } catch (GuzzleException $e) {
            $this->handle_guzzle_exception($e, 'Failed to test CalDAV connection');
            throw $e;
        }
    }

    /**
     * Discover VEVENT calendars without writing a resource or persisting credentials.
     * Follow only same-origin DAV hrefs using the existing authenticated, SSRF-checked client.
     */
    public function discover_calendars(string $url, string $username, string $password): array
    {
        $url = trim($url);
        $client = $this->get_http_client($url, $username, $password);
        $base = $client->getConfig('base_uri');
        $path = rtrim($base->getPath(), '/');
        if ($path === '') {
            $entry = $base->withPath('/.well-known/caldav');
        } elseif (str_ends_with($path, '/baikal')) {
            $entry = $base->withPath($path . '/dav.php/');
        } else {
            $entry = $base;
        }

        return $this->discover_with_client($client, $entry);
    }

    /**
     * Inspect an already selected calendar. No PUT/DELETE is performed.
     */
    public function inspect_calendar(string $url, string $username, string $password): array
    {
        $this->test_connection($url, $username, $password);
        $client = $this->get_http_client($url, $username, $password);
        $records = $this->discovery_propfind($client, $client->getConfig('base_uri'), 0);
        if (count($records) !== 1 || !$records[0]['calendar'] || !$records[0]['events']) {
            throw new InvalidArgumentException('The chosen resource is not a VEVENT calendar.');
        }

        return $this->calendar_choice($records[0]);
    }

    private function discovery_uri(Client $client, UriInterface $from, string $href): UriInterface
    {
        if (trim($href) === '') {
            throw new InvalidArgumentException('CalDAV discovery returned an empty resource URL.');
        }

        $uri = UriResolver::resolve($from, new Uri(trim($href)));
        if (!$this->is_same_origin($uri, $client->getConfig('base_uri')) ||
            $uri->getUserInfo() !== '' || $uri->getQuery() !== '' || $uri->getFragment() !== '') {
            throw new InvalidArgumentException('CalDAV discovery returned an invalid or cross-origin resource URL.');
        }

        return $uri;
    }

    private function calendar_choice(array $record): array
    {
        $url = rtrim((string) $record['uri'], '/') . '/';

        return [
            'url' => $url,
            'name' => $record['name'] ?: rawurldecode(basename(rtrim($record['uri']->getPath(), '/'))),
            'writable' => $record['writable'],
        ];
    }

    private function discover_with_client(Client $client, UriInterface $entry): array
    {
        $records = $this->discovery_propfind($client, $entry, 0);
        if (count($records) !== 1) {
            throw new InvalidArgumentException('CalDAV discovery expected one entry resource.');
        }
        $record = $records[0];

        if ($record['calendar']) {
            return $record['events'] ? [$this->calendar_choice($record)] : [];
        }

        // A server entry point can expose the calendar home directly or through its principal.
        if (!$record['homes'] && $record['principal']) {
            $principal_records = $this->discovery_propfind($client, $record['principal'], 0);
            if (count($principal_records) !== 1) {
                throw new InvalidArgumentException('CalDAV discovery expected one authenticated principal.');
            }
            $record['homes'] = $principal_records[0]['homes'];
        }

        // Also accept a user-supplied calendar home collection.
        $homes = $record['homes'] ?: [$record['uri']];
        if (count($homes) > 10) {
            throw new InvalidArgumentException('Too many calendar homes returned by the CalDAV server.');
        }

        $calendars = [];
        foreach ($homes as $home) {
            foreach ($this->discovery_propfind($client, $home, 1) as $candidate) {
                if ($candidate['calendar'] && $candidate['events']) {
                    $choice = $this->calendar_choice($candidate);
                    $calendars[$choice['url']] = $choice;
                }
            }
        }

        return array_values($calendars);
    }

    private function discovery_propfind(Client $client, UriInterface $uri, int $depth): array
    {
        $response = $client->request('PROPFIND', (string) $uri, [
            'headers' => ['Content-Type' => 'application/xml', 'Depth' => (string) $depth],
            'body' => '<d:propfind xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav"><d:prop>' .
                '<d:resourcetype/><d:displayname/><d:current-user-principal/><c:calendar-home-set/>' .
                '<d:current-user-privilege-set/><c:supported-calendar-component-set/></d:prop></d:propfind>',
        ]);
        if ($response->getStatusCode() !== 207) {
            throw new InvalidArgumentException('Expected a CalDAV 207 Multi-Status discovery response.');
        }

        $body = (string) $response->getBody();
        if (strlen($body) > 2000000 || stripos($body, '<!DOCTYPE') !== false) {
            throw new InvalidArgumentException('Invalid or excessively large CalDAV discovery response.');
        }
        $previous_setting = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument();
            $loaded = $document->loadXML($body, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous_setting);
        }
        if (!$loaded) {
            throw new InvalidArgumentException('Invalid CalDAV discovery XML.');
        }

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('d', 'DAV:');
        $xpath->registerNamespace('c', 'urn:ietf:params:xml:ns:caldav');
        if ($xpath->query('/d:multistatus')->length !== 1) {
            throw new InvalidArgumentException('Invalid CalDAV discovery multistatus root.');
        }

        $records = [];
        foreach ($xpath->query('/d:multistatus/d:response') as $node) {
            $status = trim($xpath->evaluate('string(d:status)', $node));
            if ($status !== '' && !$this->is_successful_dav_status($status)) {
                continue;
            }

            $resource_uri = $this->discovery_uri($client, $uri, $xpath->evaluate('string(d:href)', $node));
            $record = ['uri' => $resource_uri, 'calendar' => false, 'events' => true,
                'name' => '', 'principal' => null, 'homes' => [], 'writable' => null];

            foreach ($xpath->query('d:propstat', $node) as $propstat) {
                if (!$this->is_successful_dav_status($xpath->evaluate('string(d:status)', $propstat))) {
                    continue;
                }
                $prop = $xpath->query('d:prop', $propstat)->item(0);
                if (!$prop) {
                    continue;
                }
                if ($xpath->query('d:resourcetype/c:calendar', $prop)->length) {
                    $record['calendar'] = true;
                }
                if ($xpath->query('d:displayname', $prop)->length) {
                    $record['name'] = trim($xpath->evaluate('string(d:displayname)', $prop));
                }
                $principal = trim($xpath->evaluate('string(d:current-user-principal/d:href)', $prop));
                if ($principal !== '') {
                    $record['principal'] = $this->discovery_uri($client, $resource_uri, $principal);
                }
                foreach ($xpath->query('c:calendar-home-set/d:href', $prop) as $home) {
                    $record['homes'][] = $this->discovery_uri($client, $resource_uri, $home->textContent);
                }
                if ($xpath->query('c:supported-calendar-component-set', $prop)->length) {
                    $record['events'] = $xpath->query('c:supported-calendar-component-set/c:comp[@name="VEVENT"]', $prop)->length > 0;
                }
                if ($xpath->query('d:current-user-privilege-set', $prop)->length) {
                    $privileges = [];
                    foreach ($xpath->query('d:current-user-privilege-set/d:privilege/*', $prop) as $privilege) {
                        if ($privilege->namespaceURI === 'DAV:') {
                            $privileges[] = $privilege->localName;
                        }
                    }
                    $record['writable'] = (bool) array_intersect(['all', 'write'], $privileges) ||
                        !array_diff(['write-content', 'bind', 'unbind'], $privileges);
                }
            }
            $records[] = $record;
        }

        return $records;
    }

    /**
     * Make sure the client base URL points to a CalDAV calendar collection.
     *
     * @throws GuzzleException If there's an issue with the HTTP request (401 for invalid credentials).
     * @throws InvalidArgumentException If the URL is not a calendar collection.
     */
    private function assert_caldav_calendar_collection(Client $client): void
    {
        $response = $client->request('PROPFIND', '', [
            'headers' => [
                'Content-Type' => 'application/xml',
                'Depth' => '0',
            ],
            'body' => '<d:propfind xmlns:d="DAV:"><d:prop><d:resourcetype /></d:prop></d:propfind>',
        ]);

        if ($response->getStatusCode() !== 207) {
            throw new InvalidArgumentException('Expected a CalDAV 207 Multi-Status response to PROPFIND.');
        }

        $previous_setting = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string((string) $response->getBody(), SimpleXMLElement::class, LIBXML_NONET);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous_setting);
        }

        if ($xml === false) {
            throw new InvalidArgumentException('Invalid CalDAV PROPFIND XML.');
        }

        $xml->registerXPathNamespace('dav', 'DAV:');
        $responses = $xml->xpath('/dav:multistatus/dav:response');
        if (!$responses || count($responses) !== 1) {
            throw new InvalidArgumentException('Expected exactly one resource in the Depth: 0 PROPFIND response.');
        }

        $dav = $responses[0]->children('DAV:');
        if (trim((string) $dav->href) === '' ||
            (isset($dav->status) && !$this->is_successful_dav_status((string) $dav->status))) {
            throw new InvalidArgumentException('CalDAV calendar resource was not accessible.');
        }

        $is_calendar = false;
        foreach ($dav->propstat as $propstat) {
            $properties = $propstat->children('DAV:');
            if (!$this->is_successful_dav_status((string) $properties->status)) {
                continue;
            }

            $resource_type = $properties->prop->children('DAV:')->resourcetype;
            if (isset($resource_type) &&
                isset($resource_type->children('urn:ietf:params:xml:ns:caldav')->calendar)) {
                $is_calendar = true;
                break;
            }
        }

        if (!$is_calendar) {
            throw new InvalidArgumentException(
                'The provided URL is not a readable CalDAV calendar, please use the URL of a specific calendar.',
            );
        }
    }

    /**
     * @throws GuzzleException
     */
    private function get_http_client_for_provider(array $provider): Client
    {

        if (!$provider['settings']['caldav_sync']) {
            throw new RuntimeException('The selected provider does not have the CalDAV sync enabled: ' . $provider['id']);
        }

        $caldav_url = $provider['settings']['caldav_url'];
        $caldav_username = $provider['settings']['caldav_username'];
        $caldav_password = $provider['settings']['caldav_password'];

        return $this->get_http_client($caldav_url, $caldav_username, $caldav_password);
    }

    /**
     * Conditional writes prevent replacing an unrelated resource or overwriting a change
     * made between our read and PUT. They are not a substitute for tracking the last
     * common revision across synchronization cycles.
     */
    private function put_event(
        Client $client,
        string $calendar_url,
        string $uid,
        string $ics_contents,
        bool $already_synced,
        DateTimeZone $timezone,
        ?string $expected_etag = null,
    ): void {
        $this->last_write_etag = null;
        $desired_calendar = Reader::read($ics_contents);
        $this->last_write_projection = $this->convert_caldav_event_to_array_event($desired_calendar->VEVENT, $timezone);
        $headers = ['Content-Type' => 'text/calendar'];

        if ($already_synced) {
            $resource = $this->read_event_resource($client, $calendar_url, $uid);

            if ($resource === null || $resource['etag'] === '' || $resource['recurring']) {
                throw new RuntimeException('Cannot update a missing, unversioned or recurring CalDAV event.');
            }

            if ($expected_etag !== null && $resource['etag'] !== $expected_etag) {
                throw new Caldav_revision_conflict('Remote revision changed before update.');
            }
            $uri = $resource['uri'];
            $headers['If-Match'] = $resource['etag'];
        } else {
            $uri = $this->get_caldav_event_uri($calendar_url, $uid);
            $headers['If-None-Match'] = '*';
        }

        try {
            $response = $client->request('PUT', $uri, ['headers' => $headers, 'body' => $ics_contents]);
            $this->last_write_etag = $response->getHeaderLine('ETag') ?: null;
        } catch (RequestException $e) {
            if ($already_synced || !$e->hasResponse() || $e->getResponse()->getStatusCode() !== 412) {
                throw $e;
            }

            // The first PUT might have succeeded before the connection failed or the local
            // mapping was saved. Recover idempotently only if the existing event is equivalent.
            $resource = $this->read_event_resource($client, $calendar_url, $uid);
            $desired = Reader::read($ics_contents);

            if (
                $resource === null ||
                !isset($desired->VEVENT) ||
                $this->convert_caldav_event_to_array_event($resource['event'], $timezone) !==
                    $this->convert_caldav_event_to_array_event($desired->VEVENT, $timezone)
            ) {
                throw $e;
            }
            $this->last_write_etag = $resource['etag'] ?: null;
        }
    }

    /**
     * Look up the URI of an event on the CalDAV server, based on its UID.
     *
     * Servers are free to store an event under any URI and the ones created in a calendar client (Nextcloud, Apple
     * Calendar, ...) rarely use "<uid>.ics", so the URI of an imported event has to be requested before the event can
     * be fetched, updated or removed. Without this the requests answer with a "not found" and the local record is
     * removed and imported again on every synchronization.
     *
     * @param Client $client CalDAV HTTP client.
     * @param string $caldav_event_id CalDAV calendar event ID.
     *
     * @return string|null Returns the event URI or NULL if the server does not report one.
     */
    private function find_event_uri(Client $client, string $caldav_event_id): ?string
    {
        if (str_contains($caldav_event_id, '-RECURRENCE-')) {
            throw new RuntimeException('A recurring event occurrence has no independent CalDAV resource.');
        }

        $response = $client->request('REPORT', '', [
            'headers' => [
                'Content-Type' => 'application/xml',
                'Depth' => '1',
            ],
            'body' =>
                '<c:calendar-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">
                    <d:prop><c:calendar-data /></d:prop>
                    <c:filter>
                        <c:comp-filter name="VCALENDAR">
                            <c:comp-filter name="VEVENT">
                                <c:prop-filter name="UID">
                                    <c:text-match collation="i;octet">' .
                htmlspecialchars($caldav_event_id, ENT_QUOTES | ENT_XML1, 'UTF-8') .
                '</c:text-match>
                                </c:prop-filter>
                            </c:comp-filter>
                        </c:comp-filter>
                    </c:filter>
                </c:calendar-query>',
        ]);

        // The text-match filter may match a substring of another UID. Verify the actual UID
        // using the returned calendar data before using the href for a read or a write.
        $matching_uri = null;
        foreach ($this->read_calendar_report($response) as $href => $ics_contents) {
            $calendar = Reader::read($ics_contents);
            if (!isset($calendar->VEVENT)) {
                throw new RuntimeException('CalDAV UID report did not contain a VEVENT.');
            }

            foreach ($calendar->VEVENT as $event) {
                if ((string) $event->UID !== $caldav_event_id) {
                    continue;
                }

                if ($matching_uri !== null && $matching_uri !== $href) {
                    throw new RuntimeException('Multiple CalDAV resources have the same UID.');
                }
                $matching_uri = $href;
            }
        }

        return $matching_uri;
    }

    /**
     * Generate the event URI, used in various requests.
     *
     * @param string $caldav_calendar
     * @param string|null $caldav_event_id
     *
     * @return string
     */
    private function get_caldav_event_uri(string $caldav_calendar, ?string $caldav_event_id = null): string
    {
        return $caldav_event_id ? rtrim($caldav_calendar, '/') . '/' . rawurlencode($caldav_event_id) . '.ics' : '';
    }

    /**
     * @throws CalendarEventException
     */
    private function get_appointment_ics_file(
        array $appointment,
        array $service,
        array $provider,
        array $customer,
    ): string {
        $ics_file = $this->CI->ics_file->get_stream($appointment, $service, $provider, $customer);

        // Baïkal receives a calendar mirror, never an iTIP invitation.
        // Customer notifications are owned by the EA outbox, not Thunderbird.
        $calendar = Reader::read($ics_file);
        unset($calendar->METHOD);
        $event = $calendar->VEVENT;
        $instance = Caldav_journal::instanceId();
        if (Caldav_journal::identityKind((string)$event->UID,(int)$appointment['id'],$instance)==='instance') {
            $event->add('X-EA-INSTANCE',$instance);
            $event->add('X-EA-ORIGIN','EasyAppointments');
        }
        require_once APPPATH . 'libraries/Calendar_identity.php';
        $event->SUMMARY = Calendar_identity::appointmentTitle(Calendar_identity::preferences($provider), $service, $customer);
        unset($event->ATTENDEE, $event->ORGANIZER, $event->VALARM);
        return $calendar->serialize();
    }

    /**
     * @throws CalendarEventException
     */
    private function get_unavailability_ics_file(array $unavailability, array $provider): string
    {
        $ics_file = $this->CI->ics_file->get_unavailability_stream($unavailability, $provider);

        return str_replace('METHOD:REQUEST', '', $ics_file);
    }

    /**
     * Convert the VEvent object to an associative array
     *
     * @link https://sabre.io/vobject/icalendar
     *
     * @param VEvent $vevent Holds the VEVENT information
     * @param DateTimeZone $timezone_object The date timezone values
     *
     * @return array
     *
     * @throws Throwable
     */
    private function convert_caldav_event_to_array_event(VEvent $vevent, DateTimeZone $timezone_object): array
    {
        if (!isset($vevent->DTSTART) || !isset($vevent->UID) || (string) $vevent->UID === '') {
            throw new RuntimeException('CalDAV event has no DTSTART or UID.');
        }

        $caldav_start_date_time = (string) $vevent->DTSTART;
        $start = $vevent->DTSTART->getDateTime($timezone_object);
        if (!$start) {
            throw new RuntimeException('Invalid CalDAV DTSTART.');
        }

        if (isset($vevent->DTEND)) {
            $end = $vevent->DTEND->getDateTime($timezone_object);
        } elseif (isset($vevent->DURATION)) {
            $end = (clone $start)->add(new DateInterval(ltrim((string) $vevent->DURATION, '+')));
        } elseif (preg_match('/^\d{8}$/', $caldav_start_date_time)) {
            // An all-day event without an explicit end occupies one local calendar day.
            $end = (clone $start)->modify('+1 day');
        } else {
            // A timed event without an end has zero duration and is not book-blocking.
            $end = clone $start;
        }

        if (!$end || $end < $start) {
            throw new RuntimeException('CalDAV event ends before it starts.');
        }

        $start = $start->setTimezone($timezone_object);
        $end = $end->setTimezone($timezone_object);

        $is_recurring_event =
            isset($vevent->RRULE) ||
            isset($vevent->RDATE) ||
            isset($vevent->{'RECURRENCE-ID'}) ||
            isset($vevent->EXDATE);

        $event_id = (string) $vevent->UID;
        if ($is_recurring_event) {
            $event_id .= '-RECURRENCE-' . $caldav_start_date_time;
        }

        return [
            'id' => $event_id,
            'summary' => (string) ($vevent->SUMMARY ?? ''),
            'start_datetime' => $start->format('Y-m-d H:i:s'),
            'end_datetime' => $end->format('Y-m-d H:i:s'),
            'description' => (string) ($vevent->DESCRIPTION ?? ''),
            'status' => strtoupper((string) ($vevent->STATUS ?? 'CONFIRMED')),
            'transparency' => strtoupper((string) ($vevent->TRANSP ?? 'OPAQUE')),
            'location' => (string) ($vevent->LOCATION ?? ''),
        ];
    }

    /**
     * @throws GuzzleException
     * @throws Exception
     */
    private function fetch_events(
        Client $client,
        string $start_date_time,
        string $end_date_time,
        DateTimeZone $timezone_object,
    ): ResponseInterface {
        // The provided values are naive date-times of the given timezone, while the CalDAV time-range filter is
        // always in UTC, so they have to be converted first. Formatting them with a "Z" suffix as they are would
        // shift the requested period by the timezone offset and leave out the events at its edges.
        $utc_timezone_object = new DateTimeZone('UTC');

        $start_date_time_object = new DateTime($start_date_time, $timezone_object);
        $start_date_time_object->setTimezone($utc_timezone_object);
        $formatted_start_date_time = $start_date_time_object->format('Ymd\THis\Z');

        $end_date_time_object = new DateTime($end_date_time, $timezone_object);
        $end_date_time_object->setTimezone($utc_timezone_object);
        $formatted_end_date_time = $end_date_time_object->format('Ymd\THis\Z');

        return $client->request('REPORT', '', [
            'headers' => [
                'Content-Type' => 'application/xml',
                'Depth' => '1',
            ],
            'body' =>
                '
                <c:calendar-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">
                    <d:prop>
                        <d:getetag />
                        <c:calendar-data />
                    </d:prop>
                    <c:filter>
                        <c:comp-filter name="VCALENDAR">
                            <c:comp-filter name="VEVENT">
                                <c:time-range start="' .
                $formatted_start_date_time .
                '" end="' .
                $formatted_end_date_time .
                '"/>	
                            </c:comp-filter>
                        </c:comp-filter>
                    </c:filter>
                </c:calendar-query>
            ',
        ]);
    }
}
