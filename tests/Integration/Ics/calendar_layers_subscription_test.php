<?php
define('BASEPATH', __DIR__);
define('APPPATH', dirname(__DIR__, 3) . '/application/');
require dirname(__DIR__, 3) . '/vendor/autoload.php';
require APPPATH . 'libraries/Calendar_subscription.php';
require APPPATH . 'libraries/Calendar_layers.php';
$check = function ($ok, $label) { if (!$ok) throw new RuntimeException($label); };
$provider = ['id' => 3, 'timezone' => 'Europe/Paris'];
$row = ['id' => 19, 'id_users_provider' => 3, 'start_datetime' => '2027-01-03 10:00:00',
    'end_datetime' => '2027-01-03 11:00:00', 'update_datetime' => '2027-01-02 12:00:00',
    'is_unavailability' => 0, 'id_caldav_calendar' => 'own', 'notes' => 'Private notes', 'id_users_customer' => 42];
$ics = Calendar_subscription::serialize($provider, [$row, array_replace($row, ['id' => 20, 'is_unavailability' => 1]),
    array_replace($row, ['id' => 21, 'id_users_provider' => 4])], str_repeat('k', 32));
$c = \Sabre\VObject\Reader::read($ics);
$events = $c->select('VEVENT');
$check(count($events) === 1 && (string) $events[0]->DTSTART === '20270103T090000Z' &&
    (string) $events[0]->DTEND === '20270103T100000Z' && !str_contains($ics, 'Private notes') &&
    !str_contains($ics, 'ATTENDEE') && !str_contains($ics, 'VALARM'), 'Private export scope or timezone failed.');
$summer = Calendar_subscription::serialize($provider, [array_replace($row, ['start_datetime' => '2027-07-03 10:00:00',
    'end_datetime' => '2027-07-03 11:00:00'])], str_repeat('k', 32));
$event = \Sabre\VObject\Reader::read($summer)->VEVENT;
$check((string) $event->DTSTART === '20270703T080000Z' && (string) $event->UID === (string) $events[0]->UID,
    'Summer timezone or stable UID failed.');
$journal = ['uid' => 'own', 'record_kind' => 'appointment', 'ownership' => 'owned', 'state' => 'clean',
    'remote_etag' => '"etag"', 'local_hash' => Caldav_journal::localHash($row)];
$check(Calendar_layers::isKnownMirror($row, $journal), 'Known mirror incorrectly rejected.');
$check(!Calendar_layers::isKnownMirror(array_replace($row, ['notes' => 'Changed']), $journal) &&
    !Calendar_layers::isKnownMirror($row, array_replace($journal, ['state' => 'pending'])) &&
    !Calendar_layers::isKnownMirror($row, array_replace($journal, ['remote_etag' => null])),
    'Unverified mirror shown as synced.');
echo "PASS calendar subscription scope, stable UID, winter/summer timezone, verified mirror classification\n";
