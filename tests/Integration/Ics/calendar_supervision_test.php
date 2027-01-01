<?php
define('BASEPATH', __DIR__);
define('APPPATH', dirname(__DIR__, 3) . '/application/');
require APPPATH . 'libraries/Calendar_supervision.php';
$slot = fn($kind, $uid = null, $start = '2027-01-03 10:00:00', $end = '2027-01-03 11:00:00') => compact('kind','uid','start','end') + ['id' => null];
$check = function ($ok, $label) {
    if (!$ok) throw new RuntimeException($label);
};
$mirror = Calendar_supervision::compare([$slot('appointments', 'own'), $slot('baikal', 'own')]);
$check($mirror['pair_counts']['expected_mirror'] === 1 && $mirror['findings'] === [], 'Normal mirror incorrectly flagged.');
$d = Calendar_supervision::compare([$slot('baikal','first'), $slot('baikal','second'), $slot('outlook'), $slot('internal')]);
$check($d['pair_counts']['same_slot'] === 3 && $d['pair_counts']['outlook_overlap'] === 3 &&
    !str_contains(json_encode($d), '"uid"'), 'Co-incidence and merged Outlook intervals confused or UID exposed.');
$collision = Calendar_supervision::compare([$slot('baikal','dup'), $slot('baikal','dup'), $slot('appointments','dup')]);
$check($collision['pair_counts']['uid_collision'] === 1 && $collision['pair_counts']['expected_mirror'] === 0,
    'Ambiguous UID treated as verified mirror.');
$overlap = Calendar_supervision::compare([$slot('appointments'), $slot('internal', null, '2027-01-03 10:30:00','2027-01-03 11:30:00'),
    $slot('internal', null, '2027-01-03 11:30:00','2027-01-03 12:00:00')]);
$check($overlap['pair_counts']['booking_overlap'] === 1 && $overlap['pair_counts']['same_slot'] === 0, 'Half open interval comparison wrong.');
$limited = Calendar_supervision::compare(array_fill(0, 1000, $slot('internal')));
$check(!$limited['comparisons_complete'] && $limited['findings_truncated'] && count($limited['findings']) === 100,
    'Safety limit not surfaced.');
echo "SUPERVISION_COMPARISON_OK\n";
