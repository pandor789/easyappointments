<?php defined('BASEPATH') or exit('No direct script access allowed');

require_once __DIR__.'/Appointment_letter.php';

/** Synthetic, side-effect-free examples. Never read a real booking or call a transport. */
final class Letter_gallery
{
    public static function examples(string $language, string $company, bool $showSite=true): array
    {
        $fr=$language==='french';
        $t=static fn($f,$e)=>$fr?$f:$e;
        $host=['first_name'=>'Alex','last_name'=>'Martin','timezone'=>'UTC','email'=>'alex@example.invalid'];
        $guest=['first_name'=>'Camille','last_name'=>'Durand','email'=>'camille@example.invalid'];
        $labels=[
            'date'=>$t('Nouvelle date','New date'), 'time'=>$t('Nouvel horaire','New time'),
            'reminder'=>$t('Rappel à 24 h','24-hour reminder'),
            'create'=>$t('Confirmation','Confirmation'), 'cancel'=>$t('Annulation','Cancellation'),
        ];
        $examples=[];
        foreach (['customer','provider'] as $role) {
            foreach ($labels as $key=>$label) {
                if ($role==='provider' && $key==='reminder') continue;
                $a=['start_datetime'=>'2027-01-19 13:15:00','end_datetime'=>'2027-01-19 13:45:00',
                    'location'=>'12, rue des Jardins, Bordeaux','status'=>'Booked'];
                $profile=['company_name'=>$company,'company_link'=>$showSite?'https://example.invalid':''];
                $profile['ics_url']='https://example.invalid/booking_confirmation/calendar/demo';
                $event=$key;
                if ($key==='date' || $key==='time') {
                    $event='update';
                    $old=strtotime(($key==='date'?'2027-01-18':'2027-01-19') . ($key==='date'?' 09:00 UTC':' 08:00 UTC'));
                    $profile['previous_slots']=['original'=>[$old,$old+1800]];
                    if ($key==='date') $a['meeting_link']='https://example.invalid/meeting';
                }
                [$subject,$html,$plain]=Appointment_letter::compose($a,$host,['name'=>$t('Entretien','Meeting')],
                    $guest,$profile,$language,$role,$event,'Europe/Paris',
                    'https://example.invalid/'.($role==='customer'?'booking':'calendar').'/reschedule/demo',
                    $t('Indisponibilité exceptionnelle','Unexpected unavailability'));
                $examples[]=['key'=>$role.'-'.$key,'role'=>$role,
                    'label'=>$key==='create' && $role==='provider' ? $t('Réservation','Booking') : $label,
                    'subject'=>$subject,'html'=>preg_replace('~\s+href="[^"]*"~i',' aria-disabled="true"',$html),
                    'plain'=>$plain];
            }
        }
        return $examples;
    }
}
