<?php
declare(strict_types=1);
define('BASEPATH', __DIR__);
$root=dirname(__DIR__,3);
require $root.'/vendor/autoload.php';
require $root.'/application/libraries/Appointment_letter.php';
require $root.'/application/libraries/Ics_file.php';
function verifyLetter(bool $pass, string $reason): void { if (!$pass) throw new RuntimeException($reason); }
$booking = ['id'=>37,'start_datetime'=>'2027-01-19 13:15:00','end_datetime'=>'2027-01-19 13:45:00',
    'status'=>'Booked','location'=>'12, rue des Jardins, Bordeaux','id_caldav_calendar'=>'fixture-37@example.invalid','update_datetime'=>'2027-01-02 12:00:00'];
$host=['first_name'=>'Alex','last_name'=>'Martin','email'=>'alex@example.invalid','timezone'=>'UTC','phone_number'=>'+1 (000) 000-0000'];
$guest=['first_name'=>'Camille','last_name'=>'Durand','email'=>'camille@example.invalid','address'=>'','phone_number'=>''];
$service=['name'=>'Entretien'];
$profile=['company_name'=>'Atelier Horizon','company_link'=>'https://example.invalid'];
$room='https://example.invalid/meeting';
$via='https://example.invalid/';
$samples=[];
foreach (['french','english'] as $language) {
    foreach (['customer','provider','secretary','admin'] as $role) {
        foreach (['create','update','cancel','reminder'] as $action) {
            if ($action==='reminder' && $role!=='customer') continue;
            $link=$via.($role==='customer'?'booking':'calendar').'/reschedule/demo';
            $a=$booking;
            if ($action==='update') $a['meeting_link']=$room;
            $params=$profile;
            if ($action==='update') $params['previous_slots']=['original'=>[strtotime('2027-01-18 09:00 UTC'),strtotime('2027-01-18 09:30 UTC')]];
            [$subject,$html,$text]=Appointment_letter::compose($a,$host,$service,$guest,$params,$language,$role,$action,
                'Europe/Paris',$link,'Indisponibilité exceptionnelle');
            verifyLetter(str_contains($html,'<del ')===($action==='update'),'Old time formatting');
            if ($action==='reminder') verifyLetter(str_contains($subject,$language==='french'?'Rappel':'reminder'),'Reminder subject');
            foreach ([$html,$text] as $body) {
                if ($action==='update') verifyLetter(str_contains($body,'10:00 – 10:30') &&
                    str_contains($body,$language==='french'?'Nouvelle date':'New date'),'Previous date in local timezone');
                verifyLetter(str_contains($body,'14:15 – 14:45') && str_contains($body,'Europe/Paris (UTC+01:00)'), 'Winter timezone');
                verifyLetter(str_contains($body,$role==='customer'?'Alex Martin':'Camille Durand'), 'Audience');
                verifyLetter(str_contains($body,$guest['email'])===($role!=='customer'),'Contact privacy');
                verifyLetter(str_contains($body,$link)===($action!=='cancel'),'Wrong management URL');
                verifyLetter(str_contains($body,$room)===($action==='update'),'Wrong video URL');
                verifyLetter(str_contains($body,'Indisponibilité exceptionnelle')===($action==='cancel'),'Cancellation reason');
                verifyLetter(!preg_match('/Booked|cid:logo|000-0000|Exécutant|Prestataire|\bProvider\b/i',$body), 'Old fields');
            }
            verifyLetter(!str_contains($text,'<style') && !str_contains($text,'@media') && !str_contains($subject,'Camille'),'Plain text and subject privacy');
            if ($language==='french' && ($role==='customer' || ($role==='provider' && $action==='create'))) {
                $samples[$role.'-'.$action]=$html;
            }
        }
    }
}
foreach ([
    ['2027-07-14 08:00:00','2027-07-14 08:30:00','10:00 – 10:30'],
    ['2027-01-19 03:15:00','2027-01-19 03:45:00','04:15 – 04:45'],
    ['2027-01-19 22:45:00','2027-01-19 23:15:00','23:45 – Mercredi 20 janvier 2027 00:15'],
    ['2027-10-31 00:45:00','2027-10-31 01:15:00','02:45 UTC+02:00 – 02:15 UTC+01:00'],
] as [$start,$end,$expected]) {
    $test=array_replace($booking,['start_datetime'=>$start,'end_datetime'=>$end,'meeting_link'=>'javascript:bad','notes'=>'<em>Échange</em>']);
    [$subject,$html,$text]=Appointment_letter::compose($test,$host,$service,$guest,$profile,'french','customer','update','Europe/Paris','javascript:bad');
    verifyLetter(str_contains($html,$expected) && str_contains($text,$expected),'Clock change '.$expected);
    verifyLetter(!str_contains($html,'javascript:') && str_contains($html,'&lt;em&gt;'),'Escaping');
}
$ics=(new ReflectionClass(Ics_file::class))->newInstanceWithoutConstructor();
$raw=$ics->get_stream($booking+['meeting_link'=>$room,'notes'=>'PRIVATE-NOTE'],$service,$host,$guest,true);
$event=Sabre\VObject\Reader::read($raw)->VEVENT;
verifyLetter((string)$event->UID===$booking['id_caldav_calendar'] && (string)$event->DTSTART==='20270119T131500Z'
    && isset($event->ORGANIZER,$event->ATTENDEE) && str_contains((string)$event->DESCRIPTION,$room)
    && !preg_match('/PRIVATE-NOTE|000-0000|@/i',(string)$event->DESCRIPTION),'ICS');
$params=$profile+['previous_slots'=>['customer'=>[strtotime('2027-01-19 08:00 UTC'),strtotime('2027-01-19 08:30 UTC')]]];
[, $html,$text]=Appointment_letter::compose($booking,$host,$service,$guest,$params,'french','customer','update','Europe/Paris',$via.'booking/reschedule/demo');
verifyLetter(str_contains($html,'Nouvel horaire') && str_contains($text,'09:00 – 09:30'),'Same-day move');
$samples['customer-same-day']=$html;
$params['previous_slots']['customer']=[strtotime('2027-01-19 13:15 UTC'),strtotime('2027-01-19 13:45 UTC')];
[, $html,$text]=Appointment_letter::compose($booking,$host,$service,$guest,$params,'french','customer','update','Europe/Paris');
verifyLetter(!str_contains($html,'<del ') && !str_contains($text,'Ancien créneau'),'Non-time edit');
echo "LETTER_OK 26 audience/language/action combinations, clocks, calendar, escaping and privacy\n";
if (getenv('LETTER_SAMPLE')==='1') {
    foreach ($samples as $name=>$html) {
        foreach (str_split(base64_encode($html),2400) as $part) echo "SAMPLE $name $part\n";
    }
}

require_once $root.'/application/libraries/Letter_gallery.php';
foreach (['french','english'] as $language) {
    $items=Letter_gallery::examples($language,'Atelier Horizon');
    verifyLetter(count($items)===9 && count(array_unique(array_column($items,'key')))===9,'Missing gallery variants');
    foreach ($items as $item) {
        $key=str_replace(['-date','-time'],['-update','-same-day'],$item['key']);
        verifyLetter(!str_contains($item['html'],'href=') && str_contains($item['html'],'<title>'.$item['subject'].'</title>'),'Inert email preview');
        if ($language==='french' && isset($samples[$key])) {
            verifyLetter(preg_replace('~\s+href="[^"]*"~i',' aria-disabled="true"',$samples[$key])===$item['html'],'Gallery drift '.$key);
        }
    }
}
echo "PREVIEWS_OK 18 FR/EN examples, original six HTML messages identical except disabled links\n";
