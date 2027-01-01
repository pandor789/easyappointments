<?php defined('BASEPATH') or exit('No direct script access allowed');

/** Read-only projection of EA's native availability in the visitor's time zone. */
final class Owavi_slots
{
    private object $app;
    public function __construct() { $this->app = get_instance(); }

    public function catalog(int $sid, int $pid): array
    {
        $services = array_column($this->app->services_model->get_available_services(true), null, 'id');
        if (!$sid || !isset($services[$sid])) throw new InvalidArgumentException('Service unavailable.');
        $providers = array_values(array_filter($this->app->providers_model->get_available_providers(true),
            static fn($p) => (!$pid || (int) $p['id'] === $pid) && in_array($sid,$p['services'])));
        if (!$providers || (!$pid && !setting('display_any_provider'))) throw new InvalidArgumentException('Provider unavailable.');
        return [$services[$sid], $providers];
    }

    public function available(int $sid, int $pid, string $tz, string $ym, bool $quick, ?int $exclude = null): array
    {
        [$service,$providers] = $this->catalog($sid,$pid);
        $zone = new DateTimeZone($tz);
        $today = new DateTimeImmutable('today',$zone);
        $limit = setting('future_booking_limit',90);
        $days = is_numeric($limit) ? max(0,(int) $limit) : 90;
        $last = $today->modify('+' . ($days+1) . ' days');
        $month = $ym ?: $today->format('Y-m');
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D',$month) ||
            $month < $today->format('Y-m') || $month > $last->format('Y-m')) throw new InvalidArgumentException('Month out of range.');
        $first = max($today, new DateTimeImmutable($month . '-01',$zone));
        $end = min($last, $first->modify('first day of next month midnight'));
        $rows = [];
        foreach ($providers as $provider) {
            $localZone = new DateTimeZone($provider['timezone']);
            $start = $first->setTimezone($localZone)->setTime(0,0);
            $until = $end->setTimezone($localZone);
            $availableDays = 0;
            for ($day=$start; $day < $until; $day=$day->modify('+1 day')) {
                $date = $day->format('Y-m-d');
                $added = false;
                foreach ($this->app->availability->get_available_hours($date,$service,$provider,$exclude) as $hour) {
                    $when = new DateTimeImmutable($date . ' ' . $hour, $localZone);
                    if ($when < $first || $when >= $end || $when->format('H:i') !== $hour) continue;
                    $finish = $when->add(new DateInterval('PT' . (int) $service['duration'] . 'M'));
                    // EA persists local wall time. Do not silently normalize a DST transition.
                    if ($finish->getOffset() !== $when->getOffset()) continue;
                    $stamp = $when->getTimestamp();
                    $rows[$stamp] ??= ['stamp'=>$stamp, 'start'=>$when->format('Y-m-d H:i:s'),
                        'end'=>$finish->format('Y-m-d H:i:s'), 'provider'=>(int) $provider['id']];
                    $added = true;
                }
                if ($quick && $added && ++$availableDays >= 4) break;
            }
        }
        ksort($rows, SORT_NUMERIC);
        return ['slots'=>array_values($rows),'month'=>$month,'min'=>$today->format('Y-m'),
            'max'=>$last->format('Y-m'),'duration'=>(int) $service['duration']];
    }

    /** Ignore client-supplied wall times. EA still rechecks availability under the normal calendar lock. */
    public function validate(array &$a, array $customer, array $post): void
    {
        $pid = (int) ($a['id_users_provider'] ?? 0);
        if ($pid <= 0) throw new InvalidArgumentException('Provider unavailable.');
        [$s,$providers] = $this->catalog((int) $a['id_services'],$pid);
        $a['id_services'] = (int) $s['id'];
        $a['id_users_provider'] = $pid;
        $when = (new DateTimeImmutable('@' . (int) ($post['stamp'] ?? 0)))->setTimezone(new DateTimeZone($providers[0]['timezone']));
        $end = $when->add(new DateInterval('PT' . (int) $s['duration'] . 'M'));
        if ($when->format('s') !== '00' || $when->getOffset() !== $end->getOffset() ||
            $a['start_datetime'] !== $when->format('Y-m-d H:i:s') || $a['end_datetime'] !== $end->format('Y-m-d H:i:s') ||
            !isset($this->app->timezones->to_array()[$customer['timezone'] ?? ''])) throw new InvalidArgumentException('Time changed.');
        if (mb_strlen($a['notes'] ?? '') > 400 || mb_strlen($a['owavi_organisation'] ?? '') > 100 ||
            (setting('require_notes') && !trim($a['notes'] ?? ''))) throw new InvalidArgumentException('Check your details.');
        for ($i=1; $i<=5; ++$i) {
            if (setting('display_custom_field_'.$i) && setting('require_custom_field_'.$i) &&
                !trim($customer['custom_field_'.$i] ?? '')) throw new InvalidArgumentException('Missing custom field.');
        }
        foreach (['terms_and_conditions','privacy_policy'] as $name) {
            if (setting('display_'.$name) && ($post[$name] ?? '') !== '1') throw new InvalidArgumentException('Consent required.');
        }
    }
}
