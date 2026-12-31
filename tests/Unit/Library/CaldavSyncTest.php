<?php

namespace Tests\Unit\Library;

use Caldav_sync;
use DateTimeZone;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use RuntimeException;
use Sabre\VObject\Reader;
use Tests\TestCase;

class CaldavSyncTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['ea_test_settings'] = [];
    }

    private const CALENDAR_RESPONSE = '<?xml version="1.0"?>
        <d:multistatus xmlns:d="DAV:" xmlns:cal="urn:ietf:params:xml:ns:caldav">
            <d:response><d:href>/dav.php/calendars/testuser/default/</d:href><d:propstat><d:prop>
                <d:resourcetype><d:collection/><cal:calendar/></d:resourcetype>
            </d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response>
        </d:multistatus>';

    private const COLLECTION_RESPONSE = '<?xml version="1.0"?>
        <d:multistatus xmlns:d="DAV:" xmlns:cal="urn:ietf:params:xml:ns:caldav">
            <d:response><d:href>/dav.php/calendars/testuser/</d:href><d:propstat><d:prop>
                <d:resourcetype><d:collection/></d:resourcetype>
            </d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response>
        </d:multistatus>';

    private const PRINCIPAL_RESPONSE = '<?xml version="1.0"?>
        <d:multistatus xmlns:d="DAV:" xmlns:cal="urn:ietf:params:xml:ns:caldav">
            <d:response><d:href>/dav.php/principals/testuser/</d:href><d:propstat><d:prop>
                <d:resourcetype><d:collection/><d:principal/></d:resourcetype>
                <cal:calendar-home-set><d:href>/dav.php/calendars/testuser/</d:href></cal:calendar-home-set>
            </d:prop><d:status>HTTP/1.1 200 OK</d:status></d:propstat></d:response>
        </d:multistatus>';

    private function assert_calendar_collection(string $body, int $status = 207): void
    {
        require_once APPPATH . 'libraries/Caldav_sync.php';

        $handler = HandlerStack::create(new MockHandler([new Response($status, [], $body)]));

        $client = new Client(['base_uri' => 'https://example.org/dav/', 'handler' => $handler]);

        // The constructor only loads CodeIgniter dependencies that this check does not need.
        $caldav_sync = (new ReflectionClass(Caldav_sync::class))->newInstanceWithoutConstructor();

        $method = (new ReflectionClass(Caldav_sync::class))->getMethod('assert_caldav_calendar_collection');
        $method->setAccessible(true);
        $method->invoke($caldav_sync, $client);
    }

    private function assert_safe_caldav_url(string $caldav_url): void
    {
        require_once APPPATH . 'libraries/Caldav_sync.php';

        // The constructor only loads CodeIgniter dependencies that this check does not need.
        $caldav_sync = (new ReflectionClass(Caldav_sync::class))->newInstanceWithoutConstructor();

        $method = (new ReflectionClass(Caldav_sync::class))->getMethod('assert_safe_caldav_url');
        $method->setAccessible(true);
        $method->invoke($caldav_sync, $caldav_url);
    }

    public function testPublicHostIsAccepted()
    {
        $this->assert_safe_caldav_url('https://93.184.216.34/dav.php/calendars/testuser/default/');

        $this->assertTrue(true); // No exception thrown.
    }

    public function testPrivateHostIsRejected()
    {
        $this->expectException(InvalidArgumentException::class);

        // The rejected host belongs in the message, so that the administrator knows what to allow.
        $this->expectExceptionMessage('127.0.0.1');

        $this->assert_safe_caldav_url('http://127.0.0.1/dav.php/calendars/testuser/default/');
    }

    public function testLinkLocalMetadataHostIsRejected()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('169.254.169.254');

        $this->assert_safe_caldav_url('http://169.254.169.254/latest/meta-data/');
    }

    public function testAllowedHostIsAccepted()
    {
        $GLOBALS['ea_test_settings']['caldav_allowed_hosts'] = "baikal\ncaldav.internal";

        $this->assert_safe_caldav_url('http://baikal/dav.php/calendars/testuser/default/');

        $this->assertTrue(true); // No exception thrown.
    }

    public function testAllowedConnectionUrlIsAccepted()
    {
        // Administrators paste the connection URL they use, so the host has to be read out of it.
        $GLOBALS['ea_test_settings']['caldav_allowed_hosts'] = 'http://baikal/dav.php/calendars/testuser/default/';

        $this->assert_safe_caldav_url('http://baikal/dav.php/calendars/testuser/default/');

        $this->assertTrue(true); // No exception thrown.
    }

    public function testHostOutsideTheAllowlistIsStillRejected()
    {
        $GLOBALS['ea_test_settings']['caldav_allowed_hosts'] = 'baikal';

        $this->expectException(InvalidArgumentException::class);

        $this->assert_safe_caldav_url('http://169.254.169.254/latest/meta-data/');
    }

    #[DataProvider('transitionAddressProvider')]
    public function testPrivateAddressInsideATransitionAddressIsRejected(string $caldav_url)
    {
        $this->expectException(InvalidArgumentException::class);

        $this->assert_safe_caldav_url($caldav_url);
    }

    public static function transitionAddressProvider(): array
    {
        return [
            'IPv4-mapped' => ['http://[::ffff:127.0.0.1]/dav.php/'],
            'IPv4-compatible' => ['http://[::7f00:1]/dav.php/'],
            'NAT64' => ['http://[64:ff9b::a9fe:a9fe]/latest/meta-data/'],
            'local-use NAT64' => ['http://[64:ff9b:1::a00:1]/dav.php/'],
            '6to4' => ['http://[2002:a00:1::]/dav.php/'],
            'Teredo' => ['http://[2001:0:4136:e378:8000:63bf:80ff:fffe]/dav.php/'],
            'shared address space' => ['http://100.100.100.200/latest/meta-data/'],
        ];
    }

    public function testPublicAddressInsideATransitionAddressIsAccepted()
    {
        $this->assert_safe_caldav_url('http://[64:ff9b::5db8:d822]/dav.php/calendars/testuser/default/');

        $this->assertTrue(true); // No exception thrown.
    }

    private function mocked_http_client(array $responses, array &$history = []): Client
    {
        $method = (new ReflectionClass(Caldav_sync::class))->getMethod('get_http_client');
        $method->setAccessible(true);

        $client = $method->invoke($this->caldav_sync(), 'https://93.184.216.34/dav.php/', 'user', 'secret');

        $handler_stack = $client->getConfig('handler');
        $handler_stack->setHandler(new MockHandler($responses));
        $handler_stack->push(Middleware::history($history));

        return $client;
    }

    public function testRedirectToAnotherServerIsNotFollowed()
    {
        $history = [];

        $client = $this->mocked_http_client(
            [new Response(302, ['Location' => 'http://169.254.169.254/latest/meta-data/']), new Response(200)],
            $history,
        );

        try {
            $client->request('PROPFIND', '');
            $this->fail('The redirect to another server was followed.');
        } catch (RequestException $e) {
            $this->assertStringContainsString('169.254.169.254', $e->getMessage());
        }

        $this->assertCount(1, $history);
    }

    public function testRedirectOnTheSameServerIsFollowed()
    {
        $client = $this->mocked_http_client([
            new Response(301, ['Location' => '/dav.php/calendars/user/']),
            new Response(207, [], 'ok'),
        ]);

        $this->assertSame('ok', (string) $client->request('PROPFIND', '')->getBody());
    }

    public function testAbsoluteHrefOfAnotherServerIsNotRequested()
    {
        $client = $this->mocked_http_client([new Response(200)]);

        $this->expectException(RequestException::class);

        $client->request('GET', 'http://127.0.0.1:8080/calendars/user/event.ics');
    }

    private function caldav_sync(): Caldav_sync
    {
        require_once APPPATH . 'libraries/Caldav_sync.php';

        // The constructor only loads CodeIgniter dependencies that these checks do not need.
        return (new ReflectionClass(Caldav_sync::class))->newInstanceWithoutConstructor();
    }

    public function testBlockedHostIsReportedForAPrivateAddress()
    {
        $this->assertSame(
            '192.168.1.50',
            $this->caldav_sync()->get_blocked_host('http://192.168.1.50/dav.php/calendars/testuser/default/'),
        );
    }

    public function testBlockedHostIsNullForAPublicAddress()
    {
        $this->assertNull($this->caldav_sync()->get_blocked_host('https://93.184.216.34/dav.php/'));
    }

    public function testAllowHostUnblocksTheUrlWithoutStoringItYet()
    {
        $caldav_url = 'http://192.168.1.50/dav.php/calendars/testuser/default/';

        $caldav_sync = $this->caldav_sync();

        $caldav_sync->allow_host($caldav_url);

        $this->assertNull($caldav_sync->get_blocked_host($caldav_url));
        $this->assertArrayNotHasKey('caldav_allowed_hosts', $GLOBALS['ea_test_settings']);
    }

    public function testAllowedHostIsOnlyStoredOncePersisted()
    {
        $caldav_url = 'http://192.168.1.50/dav.php/calendars/testuser/default/';

        $caldav_sync = $this->caldav_sync();

        $caldav_sync->allow_host($caldav_url);
        $caldav_sync->persist_allowed_host();

        $this->assertSame('192.168.1.50', $GLOBALS['ea_test_settings']['caldav_allowed_hosts']);
    }

    public function testAllowHostAppendsWithoutDuplicating()
    {
        $GLOBALS['ea_test_settings']['caldav_allowed_hosts'] = 'baikal';

        $caldav_sync = $this->caldav_sync();

        $caldav_sync->allow_host('http://192.168.1.50/dav.php/');
        $caldav_sync->allow_host('http://192.168.1.50/dav.php/');
        $caldav_sync->allow_host('http://BAIKAL/dav.php/');
        $caldav_sync->persist_allowed_host();

        $this->assertSame("baikal\n192.168.1.50", $GLOBALS['ea_test_settings']['caldav_allowed_hosts']);
    }

    public function testHttpClientNegotiatesBasicAndDigestWithoutPreemptiveBasicHeader(): void
    {
        $client = $this->mocked_http_client([new Response(207)]);
        $curl = $client->getConfig('curl');

        $this->assertSame(CURLAUTH_BASIC | CURLAUTH_DIGEST, $curl[CURLOPT_HTTPAUTH]);
        $this->assertSame('user:secret', $curl[CURLOPT_USERPWD]);
        $this->assertNull($client->getConfig('auth'));
        $this->assertTrue($client->getConfig('allow_redirects')['strict']);
    }

    public function testCalendarWithoutMultiStatusIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->assert_calendar_collection(self::CALENDAR_RESPONSE, 200);
    }

    public function testFailedResourceTypePropstatIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->assert_calendar_collection(str_replace('200 OK', '403 Forbidden', self::CALENDAR_RESPONSE));
    }

    public function testCalendarMarkerOutsideResourceTypeIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->assert_calendar_collection(str_replace(
            '<d:resourcetype><d:collection/><cal:calendar/></d:resourcetype>',
            '<d:resourcetype><d:collection/></d:resourcetype><cal:calendar/>',
            self::CALENDAR_RESPONSE,
        ));
    }

    public function testCalendarCollectionIsAccepted()
    {
        $this->assert_calendar_collection(self::CALENDAR_RESPONSE);

        $this->assertTrue(true); // No exception thrown.
    }

    private function caldav_client(MockHandler $handler): Client
    {
        return new Client([
            'base_uri' => 'https://example.org/dav.php/calendars/testuser/default/',
            'handler' => HandlerStack::create($handler),
        ]);
    }

    private function invoke_caldav_sync_method(string $method, array $arguments)
    {
        require_once APPPATH . 'libraries/Caldav_sync.php';

        $reflection_method = (new ReflectionClass(Caldav_sync::class))->getMethod($method);
        $reflection_method->setAccessible(true);

        return $reflection_method->invoke($this->caldav_sync(), ...$arguments);
    }

    public function testFetchEventsRequestsTheTimeRangeInUtc()
    {
        $handler = new MockHandler([new Response(207, [], self::CALENDAR_RESPONSE)]);

        $this->invoke_caldav_sync_method('fetch_events', [
            $this->caldav_client($handler),
            '2026-09-07 00:00:00',
            '2026-09-07 23:59:59',
            new DateTimeZone('Europe/Athens'), // UTC+3 in September
        ]);

        $body = (string) $handler->getLastRequest()->getBody();

        $this->assertStringContainsString('start="20260906T210000Z"', $body);
        $this->assertStringContainsString('end="20260907T205959Z"', $body);
    }

    private function ics(string $uid = 'remote-uid', string $date_properties = "DTSTART:20260907T090000Z\r\nDTEND:20260907T100000Z"): string
    {
        return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Test//CalDAV//EN\r\nBEGIN:VEVENT\r\n" .
            "UID:$uid\r\nDTSTAMP:20260901T000000Z\r\n$date_properties\r\nSUMMARY:Busy\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
    }

    private function report(array $resources): Response
    {
        $xml = '<x:multistatus xmlns:x="DAV:" xmlns:z="urn:ietf:params:xml:ns:caldav">';

        foreach ($resources as $href => $calendar_data) {
            $xml .= '<x:response><x:href>' . htmlspecialchars($href, ENT_XML1, 'UTF-8') .
                '</x:href><x:propstat><x:prop><z:calendar-data><![CDATA[' . $calendar_data .
                ']]></z:calendar-data></x:prop><x:status>HTTP/1.1 200 OK</x:status></x:propstat></x:response>';
        }

        return new Response(207, [], $xml . '</x:multistatus>');
    }

    public function testFindEventUriReadsTheHrefOfTheServerResponse()
    {
        $href = '/dav.php/calendars/testuser/default/1a2b3c.ics';
        $handler = new MockHandler([$this->report([$href => $this->ics()])]);

        $this->assertSame(
            $href,
            $this->invoke_caldav_sync_method('find_event_uri', [$this->caldav_client($handler), 'remote-uid']),
        );
    }

    public function testUidLookupRejectsSubstringMatches()
    {
        $handler = new MockHandler([$this->report(['/wrong.ics' => $this->ics('remote-uid-suffix')])]);

        $this->assertNull(
            $this->invoke_caldav_sync_method('find_event_uri', [$this->caldav_client($handler), 'remote-uid']),
        );
    }

    public function testUidLookupRejectsMultipleMatchingResources()
    {
        $handler = new MockHandler([$this->report(['/one.ics' => $this->ics(), '/two.ics' => $this->ics()])]);

        $this->expectException(RuntimeException::class);
        $this->invoke_caldav_sync_method('find_event_uri', [$this->caldav_client($handler), 'remote-uid']);
    }

    public function testFindEventUriIsNullWhenTheServerReportsNoHref()
    {
        $handler = new MockHandler([$this->report([])]);

        $this->assertNull(
            $this->invoke_caldav_sync_method('find_event_uri', [$this->caldav_client($handler), 'remote-uid']),
        );
    }

    public function testMissingResourceIsNotConfirmedWhenTheCalendarQueryFails()
    {
        $handler = new MockHandler([new Response(404), new Response(503)]);

        $this->expectException(RequestException::class);
        $this->invoke_caldav_sync_method('read_event_resource', [
            $this->caldav_client($handler),
            'https://example.org/dav.php/calendars/testuser/default/',
            'remote-uid',
        ]);
    }

    public function testMissingResourceIsConfirmedBySuccessfulEmptyReport()
    {
        $handler = new MockHandler([new Response(404), $this->report([])]);

        $this->assertNull($this->invoke_caldav_sync_method('read_event_resource', [
            $this->caldav_client($handler),
            'https://example.org/dav.php/calendars/testuser/default/',
            'remote-uid',
        ]));
    }

    public function testResourceAtGuessedUriMustHaveTheExpectedUid()
    {
        $handler = new MockHandler([new Response(200, ['ETag' => '"one"'], $this->ics('different-uid'))]);

        $this->expectException(RuntimeException::class);
        $this->invoke_caldav_sync_method('read_event_resource', [
            $this->caldav_client($handler),
            'https://example.org/dav.php/calendars/testuser/default/',
            'remote-uid',
        ]);
    }

    public function testSecondNotFoundAfterUidLookupIsNotAConfirmedDeletion()
    {
        $handler = new MockHandler([
            new Response(404),
            $this->report(['/different-uri.ics' => $this->ics()]),
            new Response(404),
        ]);

        $this->expectException(RequestException::class);
        $this->invoke_caldav_sync_method('read_event_resource', [
            $this->caldav_client($handler),
            'https://example.org/dav.php/calendars/testuser/default/',
            'remote-uid',
        ]);
    }

    public function testSuccessfulEmptySnapshotIsDifferentFromAnInvalidSnapshot()
    {
        $this->assertSame([], $this->invoke_caldav_sync_method('read_calendar_report', [$this->report([])]));

        $this->expectException(RuntimeException::class);
        $this->invoke_caldav_sync_method('read_calendar_report', [new Response(207, [], '<html>error</html>')]);
    }

    public function testFailedPropstatIsNotSilentlyIgnored()
    {
        $response = new Response(207, [], '<d:multistatus xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">
            <d:response><d:href>/event.ics</d:href>
            <d:propstat><d:prop><c:calendar-data/></d:prop><d:status>HTTP/1.1 403 Forbidden</d:status></d:propstat>
            </d:response></d:multistatus>');

        $this->expectException(RuntimeException::class);
        $this->invoke_caldav_sync_method('read_calendar_report', [$response]);
    }

    public function testIncompleteResourceIsNotSilentlyIgnored()
    {
        $this->expectException(RuntimeException::class);
        $this->invoke_caldav_sync_method('read_calendar_report', [
            new Response(207, [], '<multistatus xmlns="DAV:"><response><href>/event.ics</href></response></multistatus>'),
        ]);
    }

    public function testDefaultDavNamespaceAndArbitraryCaldavPrefix()
    {
        $response = new Response(207, [], '<multistatus xmlns="DAV:" xmlns:x="urn:ietf:params:xml:ns:caldav">
            <response><href>/event.ics</href><propstat><prop><x:calendar-data>icalendar</x:calendar-data></prop>
            <status>HTTP/1.1 200 OK</status></propstat></response></multistatus>');

        $this->assertSame(['/event.ics' => 'icalendar'], $this->invoke_caldav_sync_method('read_calendar_report', [$response]));
    }

    public function testParseCalendarReportUsesTheProviderTimezone()
    {
        $events = $this->invoke_caldav_sync_method('parse_calendar_report', [
            $this->report(['/event.ics' => $this->ics()]),
            '2026-09-07 00:00:00',
            '2026-09-08 00:00:00',
            new DateTimeZone('Europe/Paris'),
        ]);

        $this->assertCount(1, $events);
        $this->assertSame('2026-09-07 11:00:00', $events[0]['start_datetime']);
        $this->assertSame('2026-09-07 12:00:00', $events[0]['end_datetime']);
    }

    public function testAllDayWithoutEndUsesOneCalendarDay()
    {
        $event = Reader::read($this->ics('all-day', 'DTSTART;VALUE=DATE:20261025'))->VEVENT;
        $converted = $this->invoke_caldav_sync_method('convert_caldav_event_to_array_event', [
            $event, new DateTimeZone('Europe/Paris'),
        ]);

        $this->assertSame('2026-10-25 00:00:00', $converted['start_datetime']);
        $this->assertSame('2026-10-26 00:00:00', $converted['end_datetime']);
    }

    public function testDurationAndTzidAreRespected()
    {
        $event = Reader::read($this->ics('duration', "DTSTART;TZID=America/New_York:20260907T090000\r\nDURATION:PT1H"))->VEVENT;
        $converted = $this->invoke_caldav_sync_method('convert_caldav_event_to_array_event', [
            $event, new DateTimeZone('Europe/Paris'),
        ]);

        $this->assertSame('2026-09-07 15:00:00', $converted['start_datetime']);
        $this->assertSame('2026-09-07 16:00:00', $converted['end_datetime']);
    }

    public function testRecurringProjectionIncludesEveryOccurrenceIdentity()
    {
        $events = $this->invoke_caldav_sync_method('parse_calendar_report', [
            $this->report(['/series.ics' => $this->ics('series', "DTSTART:20260907T090000Z\r\nDTEND:20260907T100000Z\r\nRRULE:FREQ=DAILY;COUNT=3")]),
            '2026-09-07 00:00:00',
            '2026-09-10 00:00:00',
            new DateTimeZone('Europe/Paris'),
        ]);

        $this->assertCount(3, $events);
        foreach ($events as $event) {
            $this->assertStringStartsWith('series-RECURRENCE-', $event['id']);
        }
        $this->assertCount(3, array_unique(array_column($events, 'id')));
    }

    private function put_event(MockHandler $handler, bool $already_synced): void
    {
        $this->invoke_caldav_sync_method('put_event', [
            $this->caldav_client($handler),
            'https://example.org/dav.php/calendars/testuser/default/',
            'remote-uid',
            $this->ics(),
            $already_synced,
            new DateTimeZone('Europe/Paris'),
        ]);
    }

    public function testNewEventUsesConditionalCreate()
    {
        $handler = new MockHandler([new Response(201)]);
        $this->put_event($handler, false);

        $this->assertSame('*', $handler->getLastRequest()->getHeaderLine('If-None-Match'));
    }

    public function testExistingEventUsesTheObservedEtag()
    {
        $handler = new MockHandler([new Response(200, ['ETag' => '"v1"'], $this->ics()), new Response(204)]);
        $this->put_event($handler, true);

        $this->assertSame('"v1"', $handler->getLastRequest()->getHeaderLine('If-Match'));
    }

    public function testUpdateRejectsARevisionChangedSinceLastCommonSync(): void
    {
        $handler = new MockHandler([new Response(200, ['ETag' => '"new"'], $this->ics()), new Response(204)]);
        try {
            $this->invoke_caldav_sync_method('put_event', [
                $this->caldav_client($handler), 'https://example.org/dav.php/calendars/testuser/default/',
                'remote-uid', $this->ics(), true, new DateTimeZone('Europe/Paris'), '"old"',
            ]);
            $this->fail('A stale common revision must not authorize a write.');
        } catch (\Caldav_revision_conflict) {
            $this->assertSame('GET', $handler->getLastRequest()->getMethod());
            $this->assertCount(1, $handler);
        }
    }

    public function testDeleteRejectsARevisionChangedSinceLastCommonSync(): void
    {
        $handler = new MockHandler([new Response(200, ['ETag' => '"new"'], $this->ics()), new Response(204)]);
        try {
            $this->invoke_caldav_sync_method('delete_event_resource', [
                $this->caldav_client($handler), 'https://example.org/dav.php/calendars/testuser/default/', 'remote-uid', '"old"',
            ]);
            $this->fail('A stale common revision must not authorize deletion.');
        } catch (\Caldav_revision_conflict) {
            $this->assertSame('GET', $handler->getLastRequest()->getMethod());
            $this->assertCount(1, $handler);
        }
    }

    public function testExistingEventWithNoEtagIsNotOverwritten()
    {
        $handler = new MockHandler([new Response(200, [], $this->ics())]);
        $this->expectException(RuntimeException::class);
        $this->put_event($handler, true);
    }

    public function testConcurrentUpdateIsNotRetriedUnconditionally()
    {
        $handler = new MockHandler([new Response(200, ['ETag' => '"v1"'], $this->ics()), new Response(412)]);
        $this->expectException(RequestException::class);
        $this->put_event($handler, true);
    }

    public function testRetryOfAlreadyCreatedIdenticalEventIsIdempotent()
    {
        $handler = new MockHandler([new Response(412), new Response(200, ['ETag' => '"v1"'], $this->ics())]);
        $this->put_event($handler, false);

        $this->assertSame('GET', $handler->getLastRequest()->getMethod());
    }

    public function testRetryOfCreateDoesNotOverwriteADifferentEvent()
    {
        $handler = new MockHandler([
            new Response(412),
            new Response(200, ['ETag' => '"v1"'], $this->ics('remote-uid', "DTSTART:20260907T110000Z\r\nDTEND:20260907T120000Z")),
        ]);

        $this->expectException(RequestException::class);
        $this->put_event($handler, false);
    }

    public function testDeleteUsesTheObservedEtag()
    {
        $handler = new MockHandler([new Response(200, ['ETag' => '"v1"'], $this->ics()), new Response(204)]);
        $this->invoke_caldav_sync_method('delete_event_resource', [
            $this->caldav_client($handler), 'https://example.org/dav.php/calendars/testuser/default/', 'remote-uid',
        ]);

        $this->assertSame('DELETE', $handler->getLastRequest()->getMethod());
        $this->assertSame('"v1"', $handler->getLastRequest()->getHeaderLine('If-Match'));
    }

    public function testConfirmedMissingDeleteIsIdempotent()
    {
        $handler = new MockHandler([new Response(404), $this->report([])]);
        $this->invoke_caldav_sync_method('delete_event_resource', [
            $this->caldav_client($handler), 'https://example.org/dav.php/calendars/testuser/default/', 'remote-uid',
        ]);

        $this->assertSame('REPORT', $handler->getLastRequest()->getMethod());
    }

    public function testDeleteDoesNotRemoveRecurringSeries()
    {
        $handler = new MockHandler([
            new Response(200, ['ETag' => '"v1"'], $this->ics('series', "DTSTART:20260907T090000Z\r\nDTEND:20260907T100000Z\r\nRRULE:FREQ=DAILY;COUNT=3")),
        ]);
        $this->expectException(RuntimeException::class);
        $this->invoke_caldav_sync_method('delete_event_resource', [
            $this->caldav_client($handler), 'https://example.org/dav.php/calendars/testuser/default/', 'series',
        ]);
    }

    public function testPlainCollectionIsRejected()
    {
        $this->expectException(InvalidArgumentException::class);

        $this->assert_calendar_collection(self::COLLECTION_RESPONSE);
    }

    public function testPrincipalWithCalendarHomeSetIsRejected()
    {
        $this->expectException(InvalidArgumentException::class);

        $this->assert_calendar_collection(self::PRINCIPAL_RESPONSE);
    }
}
