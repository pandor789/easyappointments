<?php
if (PHP_SAPI!=='cli') exit;
define('BASEPATH', __DIR__);
define('FCPATH', dirname(__DIR__,3).'/');
define('APPPATH',FCPATH.'application/');
require FCPATH.'vendor/autoload.php';
require APPPATH.'libraries/Email_messages.php';
class Config {
    const BASE_URL='https://rdv-test.owavi.com';
    const DB_PASSWORD='disposable-database-test';
}
function config($key) {return ['language'=>'french','mailtype'=>'html'][$key]??null;}
function checkIdentity($condition) {if (!$condition) throw new RuntimeException('Identity check failed');}
try {
    $profile=Rdv_operations::candidate(['relay'=>'yunohost','sender'=>'forged@example.org',
        'host'=>'example.org','password'=>'ignored','username'=>'olivier','security'=>'ssl']);
} catch (RuntimeException $error) {
    if ($argv[1]!=='missing') throw $error;
    exit("REFUSED_MISSING\n");
}
checkIdentity($argv[1]!=='missing');
checkIdentity($profile['from_address']==='easyappointments-lab@rdv-test.owavi.com' &&
    $profile['reply_to']==='rdv@owavi.com' && $profile['smtp_auth'] &&
    $profile['smtp_port']===587 && $profile['smtp_host']==='127.0.0.1' &&
    !isset($profile['smtp_pass']) && $profile['smtp_user']==='easyappointments-lab');
try {Rdv_operations::candidate(['relay'=>'local','sender'=>'user@example.org']); checkIdentity(false);}
catch (DomainException $e) {checkIdentity($e->getMessage()==='relay');}
$row=['profile'=>Rdv_operations::seal($profile)];
$unseal=new ReflectionMethod(Rdv_operations::class,'unseal');
checkIdentity(array_keys($unseal->invoke(null,$row))===['relay','from_name','reply_to']);
checkIdentity(!Rdv_operations::verified([]) && Rdv_operations::verified($row) && Rdv_operations::read($row)===$profile);
$legacy=['profile'=>Rdv_operations::seal(['smtp_auth'=>false,'smtp_host'=>'127.0.0.1'])];
checkIdentity(!Rdv_operations::verified($legacy) && Rdv_operations::read($legacy)===$profile);
// Render the setup panel with mixed existing choices. Testing mail must not opt in to work.
function setting($name) {return 'Sample';}
function e($s) {return htmlspecialchars($s);}
function site_url($path) {return $path;}
function vars($key) {return 'fixture';}
$t=static fn($fr,$en)=>$fr;
$m=['enabled'=>false,'workers'=>Rdv_operations::status(['outlook'=>1])];
$smtp=['managed'=>true,'configured'=>false,'local'=>true,'identity_sender'=>$profile['from_address'],
    'identity_reply'=>$profile['reply_to'],'sender'=>$profile['from_address'],'reply'=>$profile['reply_to'],
    'security'=>'STARTTLS','name'=>$profile['from_name'],'recipient'=>'r…@example.org'];
ob_start();
require APPPATH.'views/components/rdv_operations.php';
$html=ob_get_clean();
checkIdentity(str_contains($html,'value="yunohost" selected') && !str_contains($html,'value="local"') &&
    str_contains($html,'name="sender" readonly') && !str_contains($html,'olivier'));
foreach (['sync'=>0,'outlook'=>2,'notifications'=>0,'customers'=>0] as $task=>$expected) {
    checkIdentity(preg_match_all('/name="'. $task .'"[^>]*checked/',$html)===$expected);
}
$service=(new ReflectionClass(Email_messages::class))->newInstanceWithoutConstructor();
try {
    $service->send_admin_probe('recipient@example.org',21,Rdv_operations::read($row));
} catch (Throwable $e) {
    if ($argv[1]==='ok') throw $e;
    exit("REFUSED_SMTP\n");
}
checkIdentity($argv[1]==='ok');
echo "ACCEPTED_SMTP\n";
