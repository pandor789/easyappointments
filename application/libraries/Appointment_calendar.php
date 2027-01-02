<?php defined('BASEPATH') or exit('No direct script access allowed');

/** Individual calendar exports. Never use a filename to identify a booking or a DAV resource. */
final class Appointment_calendar
{
    public static function filename(array $booking,array $provider,array $customer): string
    {
        $source=new DateTimeZone($provider['timezone']);
        $start=new DateTimeImmutable($booking['start_datetime'],$source);
        if (!empty($customer['timezone'])) {
            try { $start=$start->setTimezone(new DateTimeZone($customer['timezone'])); }
            catch (Exception) { /* Legacy customer without a valid zone: use the organizer's local time. */ }
        }
        $name=mb_strtolower(trim((string)($customer['last_name']??'')),'UTF-8');
        // Explicit mappings also work on servers running under the C locale.
        $name=strtr($name,[
            'â'=>'a','à'=>'a','ä'=>'a','á'=>'a','å'=>'a','ã'=>'a','æ'=>'ae','ç'=>'c',
            'é'=>'e','è'=>'e','ê'=>'e','ë'=>'e','í'=>'i','î'=>'i','ï'=>'i','ì'=>'i',
            'ñ'=>'n','ô'=>'o','ö'=>'o','ó'=>'o','ò'=>'o','õ'=>'o','ø'=>'o','œ'=>'oe',
            'ù'=>'u','ú'=>'u','û'=>'u','ü'=>'u','ÿ'=>'y','ý'=>'y','ß'=>'ss',
        ]);
        $name=preg_replace('/\p{M}+/u','',$name)??'';
        $name=preg_replace('/[^\p{L}\p{N}]+/u','-',$name)??'';
        $name=trim(mb_strcut($name,0,72,'UTF-8'),'-');
        return 'RDV_'.($name!==''?$name:'client').'_'.$start->format('Y_m_d_H\hi').'.ics';
    }

    public static function disposition(string $filename): string
    {
        $ascii=preg_replace('/[^A-Za-z0-9._-]+/u','client',$filename);
        $header='Content-Disposition: attachment; filename="'.$ascii.'"';
        return $ascii===$filename ? $header : $header."; filename*=UTF-8''".rawurlencode($filename);
    }

    /** A Google Calendar draft, without contact information, booking token, notes or room. */
    public static function google(array $booking,array $provider,array $service): string
    {
        $source=new DateTimeZone($provider['timezone']);
        $utc=new DateTimeZone('UTC');
        $instant=static fn($key)=>(new DateTimeImmutable($booking[$key],$source))->setTimezone($utc)->format('Ymd\THis\Z');
        return 'https://calendar.google.com/calendar/render?'.http_build_query([
            'action'=>'TEMPLATE',
            'text'=>!empty($service['is_private'])?'Rendez-vous':(trim($service['name']??'')?:'Rendez-vous'),
            'dates'=>$instant('start_datetime').'/'.$instant('end_datetime'),
        ],'', '&',PHP_QUERY_RFC3986);
    }
}
