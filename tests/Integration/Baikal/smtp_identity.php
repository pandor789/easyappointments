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
$service=(new ReflectionClass(Email_messages::class))->newInstanceWithoutConstructor();
try {
    $service->send_admin_probe('recipient@example.org',21,Rdv_operations::read($row));
} catch (Throwable $e) {
    if ($argv[1]==='ok') throw $e;
    exit("REFUSED_SMTP\n");
}
checkIdentity($argv[1]==='ok');
echo "ACCEPTED_SMTP\n";
