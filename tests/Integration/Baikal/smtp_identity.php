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
$mode=$argv[1];
$from=match($mode) {
    'custom'=>'agenda@owavi.com',
    'technical'=>'easyappointments-lab@rdv-test.owavi.com',
    default=>'rdv@owavi.com',
};
$ok=in_array($mode,['ok','custom','technical','legacy'],true);
try {
    $profile=Rdv_operations::candidate(['relay'=>'yunohost','sender'=>$from,'reply'=>'rdv@owavi.com',
        'envelope'=>'untrusted@example.org','smtp_user'=>'wrong',
        'host'=>'example.org','password'=>'ignored','username'=>'olivier','security'=>'ssl']);
} catch (RuntimeException $error) {
    if ($argv[1]!=='missing') throw $error;
    exit("REFUSED_MISSING\n");
}
checkIdentity($argv[1]!=='missing');
checkIdentity($profile['from_address']===$from &&
    $profile['reply_to']==='rdv@owavi.com' && $profile['smtp_auth'] &&
    $profile['smtp_port']===587 && $profile['smtp_host']==='127.0.0.1' &&
    !isset($profile['smtp_pass']) && $profile['smtp_user']==='easyappointments-lab');
try {Rdv_operations::candidate(['relay'=>'local','sender'=>'user@example.org']); checkIdentity(false);}
catch (DomainException $e) {checkIdentity($e->getMessage()==='relay');}
$row=['profile'=>Rdv_operations::seal($profile)];
$unseal=new ReflectionMethod(Rdv_operations::class,'unseal');
checkIdentity(array_keys($unseal->invoke(null,$row))===['relay','from_address','from_name','reply_to']);
checkIdentity(!Rdv_operations::verified([]) && Rdv_operations::verified($row) && Rdv_operations::read($row)===$profile);
$legacy=['profile'=>Rdv_operations::seal(['smtp_auth'=>false,'smtp_host'=>'127.0.0.1'])];
checkIdentity(!Rdv_operations::verified($legacy) && Rdv_operations::read($legacy)['from_address']==='rdv@owavi.com');
$old=['profile'=>Rdv_operations::seal(['relay'=>'yunohost','from_name'=>'Gestionnaire de RDV','reply_to'=>'rdv@owavi.com'])];
checkIdentity(Rdv_operations::read($old)['from_address']==='rdv@owavi.com');
if ($mode==='legacy') $row=$old;
foreach ([['sender'=>'support@foreign.example'],['sender'=>'rdv@owavi.com.example.org'],['sender'=>"rdv@owavi.com\r\nBcc: other@example.org"],
          ['sender_name'=>"bad\nname"],['reply'=>"bad\r\n"],['sender'=>['bad']]] as $bad) {
    try {Rdv_operations::candidate($bad+['relay'=>'yunohost','sender'=>'rdv@owavi.com']); checkIdentity(false);}
    catch (DomainException $e) {checkIdentity(in_array($e->getMessage(),['sender','sender_domain'],true));}
}
checkIdentity(Rdv_operations::read([])['from_address']==='rdv@owavi.com');
// Render the setup panel with mixed existing choices. Testing mail must not opt in to work.
function setting($name) {return 'Sample';}
function e($s) {return htmlspecialchars($s);}
function site_url($path) {return $path;}
function vars($key) {return 'fixture';}
$t=static fn($fr,$en)=>$fr;
$m=['enabled'=>false,'workers'=>Rdv_operations::status(['outlook'=>1])];
$smtp=['managed'=>true,'configured'=>false,'local'=>true,'identity_sender'=>Ynh_mail::visibleSender(),'envelope'=>Ynh_mail::address(),
    'identity_reply'=>$profile['reply_to'],'sender'=>$profile['from_address'],'reply'=>$profile['reply_to'],
    'security'=>'STARTTLS','name'=>$profile['from_name'],'recipient'=>'r…@example.org'];
ob_start();
require APPPATH.'views/components/rdv_operations.php';
$html=ob_get_clean();
checkIdentity(str_contains($html,'value="yunohost" selected') && !str_contains($html,'value="local"') &&
    str_contains($html,'id="rdv-sender-preview"') && str_contains($html,'value="identity"') &&
    !str_contains($html,'name="sender" readonly') && str_contains($html,'name="sender" maxlength="254" required') && !str_contains($html,'olivier'));
foreach (['sync'=>0,'outlook'=>2,'notifications'=>0,'customers'=>0] as $task=>$expected) {
    checkIdentity(preg_match_all('/name="'. $task .'"[^>]*checked/',$html)===$expected);
}
$service=(new ReflectionClass(Email_messages::class))->newInstanceWithoutConstructor();
try {
    $service->send_admin_probe('recipient@example.org',21,Rdv_operations::read($row));
} catch (Throwable $e) {
    if ($ok) throw $e;
    exit("REFUSED_SMTP\n");
}
checkIdentity($ok);
echo "ACCEPTED_SMTP\n";
