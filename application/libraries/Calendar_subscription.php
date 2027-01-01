<?php defined('BASEPATH') or exit('No direct script access allowed');

use Sabre\VObject\Component\VCalendar;

/**
 * A revocable, appointment-only, read-only ICS capability.
 * The secret is returned only at creation; only its SHA-256 digest is stored.
 * No external calendar data or customer identifying information is exported.
 */
final class Calendar_subscription
{
    private static function key(int $providerId): string
    {
        return 'owavi_calendar_subscription_' . $providerId;
    }

    public static function enabled(int $providerId): bool
    {
        return preg_match('/^[a-f0-9]{64}$/D', (string) setting(self::key($providerId), '')) === 1;
    }

    public static function rotate(int $providerId): string
    {
        if ($providerId <= 0) throw new InvalidArgumentException('Invalid provider.');
        $token = bin2hex(random_bytes(32));
        setting([self::key($providerId) => hash('sha256', $token)]);
        return $token;
    }

    public static function revoke(int $providerId): void
    {
        setting([self::key($providerId) => '']);
    }

    public static function authorized(int $providerId, string $token): bool
    {
        if ($providerId <= 0 || !preg_match('/^[a-f0-9]{64}$/D', $token)) return false;
        $stored = (string) setting(self::key($providerId), '');
        return preg_match('/^[a-f0-9]{64}$/D', $stored) === 1 && hash_equals($stored, hash('sha256', $token));
    }

    /** Serialize only local customer appointments; no invite, VALARM, customer, link, notes or external UID. */
    public static function serialize(array $provider, array $rows, string $key): string
    {
        if (strlen($key) < 16) throw new RuntimeException('Calendar subscription encryption key unavailable.');
        $tz = new DateTimeZone($provider['timezone']);
        $calendar = new VCalendar();
        $calendar->PRODID = '-//OWAVI//EasyAppointments LAB Calendar//EN';
        $calendar->add('X-WR-CALNAME', $provider['calendar_feed_name'] ?? 'Easy!Appointments LAB');
        $calendar->CALSCALE = 'GREGORIAN';
        foreach ($rows as $row) {
            if (!empty($row['is_unavailability']) || (int) $row['id_users_provider'] !== (int) $provider['id']) {
                continue;
            }
            $start = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $row['start_datetime'], $tz);
            $end = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $row['end_datetime'], $tz);
            if (!$start || !$end || $start->format('Y-m-d H:i:s') !== $row['start_datetime'] ||
                $end->format('Y-m-d H:i:s') !== $row['end_datetime'] || $end <= $start) {
                throw new RuntimeException('Invalid appointment interval.');
            }
            $changed = (!empty($row['update_datetime']) ? strtotime($row['update_datetime'] . ' UTC') : false) ?: $start->getTimestamp();
            $uid = hash_hmac('sha256', 'ea-feed-v1:' . $provider['id'] . ':' . $row['id'], $key) . '@easyappointments-lab.invalid';
            $calendar->add('VEVENT', [
                'UID' => $uid,
                'DTSTART' => gmdate('Ymd\THis\Z', $start->getTimestamp()),
                'DTEND' => gmdate('Ymd\THis\Z', $end->getTimestamp()),
                'DTSTAMP' => gmdate('Ymd\THis\Z', $changed),
                'SUMMARY' => 'Rendez-vous - Easy!Appointments',
                'STATUS' => 'CONFIRMED',
                'TRANSP' => 'OPAQUE',
                'CLASS' => 'PRIVATE',
            ]);
        }
        return $calendar->serialize();
    }

    public static function read(array $provider): string
    {
        $zone = new DateTimeZone($provider['timezone']);
        $today = new DateTimeImmutable('today', $zone);
        $db = get_instance()->db;
        // A rolling bounded window and cap protect the public capability endpoint.
        $rows = $db->select('id,id_users_provider,is_unavailability,start_datetime,end_datetime,update_datetime')
            ->where('id_users_provider', (int) $provider['id'])->where('is_unavailability', 0)
            ->where('end_datetime >', $today->modify('-90 days')->format('Y-m-d H:i:s'))
            ->where('start_datetime <', $today->modify('+365 days')->format('Y-m-d H:i:s'))
            ->order_by('start_datetime')->order_by('id')->limit(5001)->get('appointments')->result_array();
        if (count($rows) > 5000) throw new RuntimeException('Calendar subscription exceeds safe limit.');
        require_once APPPATH . 'libraries/Caldav_journal.php';
        require_once APPPATH . 'libraries/Calendar_identity.php';
        $provider['calendar_feed_name'] = Calendar_identity::preferences($provider)['ea_name'];
        return self::serialize($provider, $rows, (string) config('encryption_key'));
    }
}
