<?php
// Standalone fixture tests. No network, no database, no user's calendar.
define('BASEPATH', __DIR__);
require dirname(__DIR__, 3) . '/vendor/autoload.php';
require dirname(__DIR__, 3) . '/application/libraries/Ics_busy_source.php';

function check(bool $ok, string $label): void {
    if (!$ok) {
        throw new RuntimeException('FAIL: ' . $label);
    }
    echo "PASS: $label\n";
}
function rejected(callable $fn, string $label): void {
    try {
        $fn();
    } catch (InvalidArgumentException | RuntimeException $e) {
        check(true, $label);
        return;
    }
    throw new RuntimeException('FAIL: ' . $label);
}
function calendar(array $events = []): string {
    return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//OWAVI LAB//Fixtures//EN\r\n" .
        implode('', $events) . "END:VCALENDAR\r\n";
}
function event(string $uid, array $fields): string {
    return "BEGIN:VEVENT\r\nUID:$uid\r\nDTSTAMP:20261001T000000Z\r\n" .
        implode("\r\n", $fields) . "\r\nEND:VEVENT\r\n";
}
function interval(string $begin, string $end): array {
    return ['start_utc' => $begin, 'end_utc' => $end];
}
$z = new DateTimeZone('Europe/Paris');
$from = new DateTimeImmutable('2026-10-24T00:00:00Z');
$to = new DateTimeImmutable('2026-11-02T00:00:00Z');
$parse = static fn(string $ics): array => Ics_busy_source::parse($ics, $from, $to, $z);

check($parse(calendar()) === [], 'Complete empty calendar is valid');
check($parse(calendar([
    event('first', ['DTSTART:20261027T090000Z', 'DTEND:20261027T100000Z', 'SUMMARY:Never stored']),
    event('overlap', ['DTSTART:20261027T093000Z', 'DTEND:20261027T110000Z', 'DESCRIPTION:Never stored']),
    event('free', ['DTSTART:20261027T120000Z', 'DTEND:20261027T130000Z', 'TRANSP:TRANSPARENT']),
    event('outlook-free', ['DTSTART:20261027T140000Z', 'DTEND:20261027T150000Z', 'X-MICROSOFT-CDO-BUSYSTATUS:FREE']),
    event('cancelled', ['DTSTART:20261027T150000Z', 'DTEND:20261027T160000Z', 'STATUS:CANCELLED']),
    event('tentative', ['DTSTART:20261027T160000Z', 'DURATION:PT30M', 'STATUS:TENTATIVE']),
])) === [
    interval('2026-10-27T09:00:00Z', '2026-10-27T11:00:00Z'),
    interval('2026-10-27T16:00:00Z', '2026-10-27T16:30:00Z'),
], 'Overlap union, free/cancelled ignored, tentative blocked, no private details');

check($parse(calendar([
    event('all-day', ['DTSTART;VALUE=DATE:20261025', 'DTEND;VALUE=DATE:20261026']),
])) === [
    interval('2026-10-24T22:00:00Z', '2026-10-25T23:00:00Z'),
], 'All-day event over daylight-saving transition (25 hours)');

check($parse(calendar([
    event('floating', ['DTSTART:20261028T100000', 'DTEND:20261028T110000']),
])) === [
    interval('2026-10-28T09:00:00Z', '2026-10-28T10:00:00Z'),
], 'Floating local times interpreted in provider timezone');

check($parse(calendar([
    event('series', [
        'DTSTART:20261027T080000Z', 'DTEND:20261027T090000Z', 'RRULE:FREQ=DAILY;COUNT=4',
        'EXDATE:20261028T080000Z',
    ]),
    event('series', [
        'RECURRENCE-ID:20261029T080000Z',
        'DTSTART:20261029T100000Z', 'DTEND:20261029T110000Z',
    ]),
])) === [
    interval('2026-10-27T08:00:00Z', '2026-10-27T09:00:00Z'),
    interval('2026-10-29T10:00:00Z', '2026-10-29T11:00:00Z'),
    interval('2026-10-30T08:00:00Z', '2026-10-30T09:00:00Z'),
], 'Recurring occurrences, EXDATE and moved exception');

check($parse(calendar([
    event('boundary', ['DTSTART:20261023T220000Z','DTEND:20261024T020000Z']),
    event('end-boundary', ['DTSTART:20261101T230000Z','DTEND:20261102T030000Z']),
])) === [
    interval('2026-10-24T00:00:00Z', '2026-10-24T02:00:00Z'),
    interval('2026-11-01T23:00:00Z', '2026-11-02T00:00:00Z'),
], 'Snapshot intervals clipped to exact window');

rejected(fn() => $parse('<html>sign in</html>'), 'HTML login page rejected');
rejected(fn() => $parse("BEGIN:VCALENDAR\r\nVERSION:2.0\r\n"), 'Truncated feed rejected');
rejected(fn() => $parse(str_repeat('x', 2 * 1024 * 1024 + 1)), 'Payload cap');
rejected(fn() => $parse(calendar([event('invalid', ['DTSTART:20261027T090000Z','RRULE:FREQ=SECONDLY'])])),
    'Unsupported explosive recurrence rejected');
rejected(fn() => $parse(calendar([event('missing', ['SUMMARY:Missing dates'])])), 'Missing dates rejected');
rejected(fn() => $parse(calendar([
    event('duplicate', ['DTSTART:20261027T090000Z','DTEND:20261027T100000Z']),
    event('duplicate', ['DTSTART:20261028T090000Z','DTEND:20261028T100000Z']),
])), 'Ambiguous duplicate masters rejected');
rejected(fn() => Ics_busy_source::parse(calendar(), $from, $from->modify('+120 days'), $z), 'Window cap');
check(Ics_busy_source::validateUrl('https://outlook.office365.com/owa/calendar/test/calendar.ics') ===
    'outlook.office365.com', 'Microsoft HTTPS publishing host admitted');
check(Ics_busy_source::validateUrl('https://outlook.live.com/owa/calendar/test/calendar.ics') ===
    'outlook.live.com', 'Personal Outlook publication host admitted');
foreach ([
    'http://outlook.live.com/owa/calendar/test/calendar.ics',
    'https://outlook.office365.com.evil.example/calendar.ics',
    'https://127.0.0.1/calendar.ics',
    'https://outlook.live.com@127.0.0.1/calendar.ics',
    'https://user:pass@outlook.live.com/calendar.ics',
    'https://outlook.live.com:8443/calendar.ics',
    'https://outlook.live.com/calendar.ics#secret',
    'https://outlook.live.com\\@127.0.0.1/calendar.ics',
    'https://outlook.live.com/login.php',
] as $i => $url) {
    rejected(fn() => Ics_busy_source::validateUrl($url), 'Invalid URL case ' . ($i + 1));
}
// Outlook publishes UTC or local time with Windows/canonical TZID.
foreach ([['20270105', '13'], ['20270705', '12']] as [$ymd, $utcHour]) {
    $day = DateTimeImmutable::createFromFormat('!Ymd', $ymd, $z);
    $expected = $day->format('Y-m-d') . 'T' . $utcHour . ':00:00Z';
    foreach ([
        'UTC' => ['DTSTART:' . $ymd . 'T' . $utcHour . '0000Z', 'DURATION:PT1H'],
        'IANA' => ['DTSTART;TZID=Europe/Paris:' . $ymd . 'T140000', 'DURATION:PT1H'],
        'Windows Outlook' => ['DTSTART;TZID=Romance Standard Time:' . $ymd . 'T140000', 'DURATION:PT1H'],
        'floating' => ['DTSTART:' . $ymd . 'T140000', 'DURATION:PT1H'],
    ] as $form => $fields) {
        $busy = Ics_busy_source::parse(calendar([event('office', $fields)]), $day, $day->modify('+1 day'), $z);
        $local = (new DateTimeImmutable($busy[0]['start_utc']))->setTimezone($z)->format('H:i');
        check(count($busy) === 1 && $busy[0]['start_utc'] === $expected && $local === '14:00',
            "Outlook $form $ymd: 14:00 Paris -> correct UTC -> 14:00 Paris");
    }
}
echo "ICS FIXTURES PASSED\n";
