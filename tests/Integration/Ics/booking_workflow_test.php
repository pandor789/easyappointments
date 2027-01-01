<?php
define('BASEPATH', __DIR__);
define('APPPATH', dirname(__DIR__, 3) . '/application/');
require dirname(__DIR__, 3) . '/vendor/autoload.php';
require APPPATH . 'libraries/Mirotalk_booking.php';
require APPPATH . 'libraries/Ics_file.php';
// The isolated ICS test has no database or application bootstrap. Use two known installation IDs.
$GLOBALS['fixture_instance'] = str_repeat('a',24);
function setting(string $key, mixed $default=null): mixed {
    if ($key !== 'rdv_calendar_instance_v2') throw new RuntimeException('Unexpected settings read');
    return $GLOBALS['fixture_instance'];
}
function check($ok, $label): void { if (!$ok) throw new RuntimeException($label); echo "PASS: $label\n"; }
$base = Mirotalk_booking::base('https://video.example.invalid/');
$a = Mirotalk_booking::room($base); $b = Mirotalk_booking::room($base);
check($a !== $b && Mirotalk_booking::isRoom($a, $base) && !Mirotalk_booking::isRoom($a, 'https://other.invalid'), 'Distinct opaque MiroTalk rooms scoped to configured origin');
check(!Mirotalk_booking::selection('onsite', null) && Mirotalk_booking::selection('video', null) &&
    Mirotalk_booking::selection('choice', 'video') && !Mirotalk_booking::selection('choice', 'onsite'), 'Three meeting format policies');
foreach ([fn() => Mirotalk_booking::selection('onsite', 'video'), fn() => Mirotalk_booking::selection('video', 'onsite'),
    fn() => Mirotalk_booking::base('http://video.invalid'), fn() => Mirotalk_booking::base('https://user:pass@video.invalid'),
    fn() => Mirotalk_booking::base('https://video.invalid/path')] as $f) {
    $rejected = false; try { $f(); } catch (InvalidArgumentException $e) { $rejected = true; }
    check($rejected, 'Invalid video setting or choice rejected');
}
$ics = (new ReflectionClass(Ics_file::class))->newInstanceWithoutConstructor();
$provider = ['timezone' => 'Europe/Paris'];
$service = ['name' => 'CI test'];
$row = ['id' => 999, 'create_datetime'=>'2027-01-01 09:00:00', 'id_caldav_calendar' => null, 'start_datetime' => '2027-01-05 14:00:00',
    'end_datetime' => '2027-01-05 15:00:00', 'update_datetime' => '2027-01-01 10:00:00',
    'meeting_link' => $a, 'notes' => 'PRIVATE-FIXTURE', 'location' => 'PRIVATE-LOCATION'];
$winter = $ics->download_stream($row, $service, $provider);
$event = \Sabre\VObject\Reader::read($winter)->VEVENT;
check((string)$event->DTSTART === '20270105T130000Z' && (string)$event->URL === $a &&
    !str_contains($winter, 'PRIVATE-') && !str_contains($winter, 'ATTENDEE') &&
    !str_contains($winter, 'VALARM'), 'Single appointment ICS: winter, private, no duplicate invitation');
$summer = $ics->download_stream(array_replace($row, ['start_datetime' => '2027-07-05 14:00:00',
    'end_datetime' => '2027-07-05 15:00:00']), $service, $provider);
$event2 = \Sabre\VObject\Reader::read($summer)->VEVENT;
check((string)$event2->DTSTART === '20270705T120000Z' && (string)$event2->UID === (string)$event->UID, 'Summer and stable download UID');

$GLOBALS['fixture_instance'] = str_repeat('b',24);
$other = \Sabre\VObject\Reader::read($ics->download_stream($row,$service,$provider))->VEVENT;
check(str_starts_with((string)$event->UID,'ea2-'.str_repeat('a',24).'-') &&
    str_starts_with((string)$other->UID,'ea2-'.str_repeat('b',24).'-') &&
    (string)$event->UID !== (string)$other->UID, 'Same number in different installations has different UID');
$row['id_caldav_calendar']='ea-'.md5('999');
$legacy = \Sabre\VObject\Reader::read($ics->download_stream($row,$service,$provider))->VEVENT;
check((string)$legacy->UID === $row['id_caldav_calendar'], 'Existing mirror UID survives without rewriting');
