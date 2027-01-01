<?php
define('BASEPATH', __DIR__);
define('APPPATH', dirname(__DIR__, 3) . '/application/');
require APPPATH . 'libraries/Calendar_identity.php';
$check = function ($ok, $label) { if (!$ok) throw new RuntimeException($label); };
$service = ['name'=>'Entretien'];
$customer = ['first_name'=>'Client', 'last_name'=>'CI'];
$prefs = ['ea_name'=>'OWAVI', 'format'=>'service'];
$check(Calendar_identity::appointmentTitle($prefs, $service, $customer) === 'Easy!Appointments · OWAVI · Entretien', 'Source name missing.');
$prefs['format'] = 'client_service';
$check(Calendar_identity::appointmentTitle($prefs, $service, $customer) === 'Easy!Appointments · OWAVI · Client CI · Entretien', 'Preset incorrect.');
$prefs['format'] = 'private';
$check(!str_contains(Calendar_identity::appointmentTitle($prefs, $service, $customer), 'Client'), 'Private title leaked customer.');
foreach (["<script>", str_repeat('a', 61), "foo\nbar"] as $invalid) {
    $rejected = false;
    try { Calendar_identity::name($invalid, 'Default'); } catch (InvalidArgumentException $e) { $rejected = true; }
    $check($rejected, 'Invalid name accepted.');
}
$check(Calendar_identity::name(' Équipe – Paris ', 'Default') === 'Équipe – Paris', 'Unicode labels failed.');
echo "PASS calendar labels, presets and name validation\n";
