<?php defined('BASEPATH') or exit('No direct script access allowed');

require_once __DIR__.'/Appointment_calendar.php';

/** Build the subject and both alternatives from the same recipient-local appointment. */
final class Appointment_letter
{
    private static function date(DateTimeImmutable $day, bool $fr): array
    {
        if (!$fr) return [$day->format('l, F j, Y'), strtoupper($day->format('M'))];
        $days = ['Dimanche','Lundi','Mardi','Mercredi','Jeudi','Vendredi','Samedi'];
        $months = ['janvier','février','mars','avril','mai','juin','juillet','août','septembre','octobre','novembre','décembre'];
        $abbr = ['JAN','FÉV','MAR','AVR','MAI','JUIN','JUIL','AOÛ','SEP','OCT','NOV','DÉC'];
        $i = (int)$day->format('n') - 1;
        return [$days[$day->format('w')].' '.($day->format('j') === '1' ? '1er' : $day->format('j')).' '.$months[$i].' '.$day->format('Y'), $abbr[$i]];
    }

    private static function safeUrl(string $url, bool $https = false): bool
    {
        return filter_var($url,FILTER_VALIDATE_URL) !== false && !parse_url($url,PHP_URL_USER)
            && in_array(strtolower((string)parse_url($url,PHP_URL_SCHEME)), $https ? ['https'] : ['https','http'],true);
    }

    public static function compose(
        array $appointment, array $provider, array $service, array $customer, array $settings,
        string $language, string $audience, string $event, ?string $timezone, string $manage = '', ?string $reason = null
    ): array {
        $fr = $language === 'french';
        $t = static fn(string $frText,string $enText): string => $fr ? $frText : $enText;
        $client = $audience === 'customer';
        $cancel = $event === 'cancel';
        $edit = $event === 'update';
        $source = new DateTimeZone($provider['timezone']);
        $zone = $timezone ? new DateTimeZone($timezone) : $source;
        $start = (new DateTimeImmutable($appointment['start_datetime'],$source))->setTimezone($zone);
        $end = (new DateTimeImmutable($appointment['end_datetime'],$source))->setTimezone($zone);
        [$day,$abbr] = self::date($start,$fr);
        $crossDay = $start->format('Ymd') !== $end->format('Ymd');
        $zoneChange = $start->getOffset() !== $end->getOffset();
        $clock = $start->format('H:i').($zoneChange?' UTC'.$start->format('P'):'').' – '.
            ($crossDay?self::date($end,$fr)[0].' ':'').$end->format('H:i').($zoneChange?' UTC'.$end->format('P'):'');
        $zoneLabel = $zone->getName();
        if (!$zoneChange && $zoneLabel !== 'UTC') $zoneLabel .= ' (UTC'.$start->format('P').')';
        $minutes = (int)round(($end->getTimestamp()-$start->getTimestamp())/60);
        $duration = $minutes >= 60 ? intdiv($minutes,60).' h'.($minutes%60 ? ' '.sprintf('%02d',$minutes%60) : '') : $minutes.' min';
        $name = static fn(array $p): string => trim(($p['first_name']??'').' '.($p['last_name']??''));
        $person = $name($client ? $provider : $customer);
        $serviceTitle = trim($service['name']??'') ?: $t('Rendez-vous','Appointment');
        $previous = '';
        $changeLabel = '';
        $slots = $settings['previous_slots']??[];
        $pair = $slots[$audience]??$slots['original']??null;
        if ($edit && is_array($pair) && count($pair)===2 && $pair!==[$start->getTimestamp(),$end->getTimestamp()]) {
            $oldStart = $start->setTimestamp($pair[0]);
            $oldEnd = $end->setTimestamp($pair[1]);
            $newDay = $oldStart->format('Ymd')!==$start->format('Ymd');
            $changeLabel = $newDay ? $t('Nouvelle date','New date') : $t('Nouvel horaire','New time');
            $previous = self::date($oldStart,$fr)[0].' · '.$oldStart->format('H:i').
                ($oldStart->getOffset()!==$oldEnd->getOffset()?' UTC'.$oldStart->format('P'):'').' – '.
                ($oldStart->format('Ymd')!==$oldEnd->format('Ymd') ? self::date($oldEnd,$fr)[0].' ' : '').
                $oldEnd->format('H:i').' · '.$zone->getName().($zone->getName()==='UTC'?'':' (UTC'.$oldEnd->format('P').')');
        }
        $title = match($event) {
            'reminder' => $t('Rappel de votre rendez-vous','Appointment reminder'),
            'cancel' => $t('Rendez-vous annulé','Appointment cancelled'),
            'update' => $previous ? $t('Rendez-vous déplacé','Appointment rescheduled') : $t('Rendez-vous modifié','Appointment updated'),
            default => $client ? $t('Rendez-vous confirmé','Appointment confirmed') : $t('Nouveau rendez-vous','New appointment'),
        };
        $subject = $title.' · '.$start->format($fr?'d/m/Y à H:i':'M j, Y H:i').' '.$zone->getName();
        $first = trim((string)($client ? ($customer['first_name']??'') : ($audience==='provider' ? ($provider['first_name']??'') : '')));
        $hello = $t('Bonjour','Hello').($first!==''?' '.$first:'').',';
        $intro = match($event) {
            'reminder' => $t('Votre rendez-vous approche. Voici les informations utiles pour notre échange.','Your appointment is coming up. Here are the details for our meeting.'),
            'cancel' => $t('Le rendez-vous ci-dessous a été annulé.','The appointment below has been cancelled.'),
            'update' => $previous ? $t('Merci de retenir le nouveau créneau ci-dessous.','Please note the new time below.') : $t('Voici les informations à jour pour votre rendez-vous.','Here are the latest details for your appointment.'),
            default => $client ? $t('Merci pour votre réservation. Voici les détails de notre échange.','Thank you for booking. Here are the details of our meeting.')
                : $t('Un nouveau rendez-vous figure dans votre agenda.','A new appointment is on your calendar.'),
        };
        if (!$client && $audience!=='provider') {
            $intro = $t('Voici les informations pour l’agenda de ','Here are the details for the calendar of ').$name($provider).'.';
        }
        $room = trim((string)($appointment['meeting_link']??''));
        $video = self::safeUrl($room,true);
        $location = trim((string)($appointment['location']??'')) ?: trim((string)($service['location']??''));
        $details = [];
        $add = static function(string $label,?string $value) use (&$details): void {
            $value = trim((string)$value);
            if ($value !== '') {
                $details[] = [$label,$value];
            }
        };
        $actions = [];
        if ($cancel) {
            $add($t('Motif de l’annulation','Reason for cancellation'),$reason);
        } else {
            if ($video) $actions[] = [$t('Rejoindre la visioconférence','Join video meeting'),$room];
            if (!$video && $location !== '') {
                if (self::safeUrl($location)) $actions[] = [$t('Voir le lieu','View location'),$location];
                else $add($t('Lieu','Location'),$location);
            }
            if ($client && self::safeUrl($settings['ics_url']??'')) {
                $actions[]=[$t('Ajouter à mon agenda (.ics)','Add to my calendar (.ics)'),$settings['ics_url']];
                $actions[]=[$t('Ajouter à Google Agenda','Add to Google Calendar'),Appointment_calendar::google($appointment,$provider,$service)];
            }
            if (self::safeUrl($manage)) {
                $actions[] = [$client ? $t('Modifier ou annuler ce rendez-vous','Reschedule or cancel this appointment') : $t('Gérer le rendez-vous','Manage appointment'),$manage];
            }
            $status = trim((string)($appointment['status']??''));
            if ($status !== '' && !in_array(strtolower($status),['booked','confirmed','confirmé'],true)) {
                $add($t('Statut','Status'),$status);
            }
            $add($t('À propos du rendez-vous','About the appointment'),$service['description']??'');
            if ($event!=='reminder') $add($t('Message','Message'),$appointment['notes']??'');
        }
        if (!$client) {
            $add($t('Organisation','Organization'),$appointment['owavi_organisation']??'');
            $add($t('E-mail','Email'),$customer['email']??'');
            $phone = trim((string)($customer['phone_number']??''));
            if (!preg_match('/^1?0{10}$/',preg_replace('/[\s().+-]+/','',$phone))) $add($t('Téléphone','Phone'),$phone);
            if (!$cancel) {
                $add($t('Adresse du client','Customer address'),$customer['address']??'');
                for ($i=1;$i<=5;$i++) {
                    if (!empty($customer['custom_field_'.$i]) && setting('display_custom_field_'.$i)) {
                        $add(setting('label_custom_field_'.$i) ?: lang('custom_field').' #'.$i,$customer['custom_field_'.$i]);
                    }
                }
            }
        }
        $brand = trim((string)($settings['company_name']??'')) ?: $t('Gestionnaire de RDV','Appointments');
        $website = trim((string)($settings['company_link']??''));
        if (!self::safeUrl($website)) $website = '';
        $with = $person!=='' ? $t('Avec ','With ').$person : '';
        $format = $video ? $t('Visioconférence','Video meeting') : ($location && !self::safeUrl($location) ? $t('En présentiel','In person') : '');
        $meta = $duration.($format ? '  ·  '.$format : '');
        $closing = $client && !$cancel ? $t('Les idées prennent forme au fil des échanges.','Ideas take shape through conversation.') : '';
        $notice = $actions ? $t('Pour protéger vos informations, gardez ce message privé.','To protect your information, keep this message private.') : '';
        $oldLabel = $t('Ancien créneau','Previous time');
        $lines = [$title,'',$hello,$intro,''];
        if ($previous) array_push($lines,$changeLabel);
        array_push($lines,$day,$clock.' · '.$zoneLabel,$serviceTitle,$with,$meta,'');
        if ($previous) array_push($lines,$oldLabel,$previous,'');
        foreach ($actions as [$label,$url]) array_push($lines,$label,$url,'');
        foreach ($details as [$label,$value]) array_push($lines,$label,$value,'');
        $plain = trim(implode("\n",array_merge($lines,[$notice,'',$brand,$website,$closing])));
        $esc = static fn(string $s): string => htmlspecialchars($s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        ob_start();
        try {
            require __DIR__.'/../views/emails/appointment_letter.php';
            return [$subject,ob_get_contents(),$plain];
        } finally {
            ob_end_clean();
        }
    }
}
