<?php defined('BASEPATH') or exit('No direct script access allowed');

use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;

/**
 * An isolated, read-only Outlook published calendar reader.
 *
 * The result is a complete candidate snapshot for a bounded window. The caller
 * must atomically replace its own source's previous intervals ONLY on success.
 * No event description, UID, subject, URL, or credentials are returned.
 *
 * Not wired into booking or scheduled jobs until persistence, authorization,
 * freshness and cross-calendar tests are in place.
 */
final class Ics_busy_source
{
    private const HOSTS = ['outlook.office365.com', 'outlook.office.com', 'outlook.live.com'];
    private const MAX_BYTES = 2 * 1024 * 1024;
    private const MAX_COMPONENTS = 3000;
    private const MAX_OCCURRENCES = 10000;
    private const MAX_DAYS = 93;

    /**
     * The published URL is a secret. Do not include it in errors or logs.
     * Intentionally restrict v1 to known Microsoft publishing hosts.
     */
    public static function validateUrl(string $url): string
    {
        if (strlen($url) > 4096 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            throw new InvalidArgumentException('Invalid Outlook calendar URL.');
        }
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');
        if (!$parts || strtolower($parts['scheme'] ?? '') !== 'https' ||
            !in_array($host, self::HOSTS, true) ||
            array_key_exists('user', $parts) || array_key_exists('pass', $parts) ||
            array_key_exists('fragment', $parts) ||
            (isset($parts['port']) && $parts['port'] !== 443) ||
            !str_ends_with(strtolower($parts['path'] ?? ''), '.ics')) {
            throw new InvalidArgumentException('Expected an HTTPS Outlook published ICS link.');
        }
        return $host;
    }

    /**
     * GET only, no redirects/proxy, verified HTTPS, public IPv4 pinned after DNS
     * resolution. A failed, oversized, partial or non-200 request is never
     * interpreted as an empty calendar. URL details never leave this method.
     */
    public function read(string $url, DateTimeImmutable $start, DateTimeImmutable $end, DateTimeZone $zone): array
    {
        self::assertWindow($start, $end);
        $host = self::validateUrl($url);
        $ips = gethostbynamel($host);
        if (!$ips) {
            throw new RuntimeException('Calendar host unavailable.');
        }
        foreach ($ips as $ip) {
            // PHP >=8.2, global unicast only; explicitly exclude shared address space.
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE) ||
                preg_match('/^100\.(?:6[4-9]|[7-9][0-9]|1[01][0-9]|12[0-7])\./', $ip)) {
                throw new RuntimeException('Calendar host resolved to a prohibited address.');
            }
        }

        $handle = curl_init($url);
        if (!$handle) {
            throw new RuntimeException('Calendar download unavailable.');
        }
        $body = '';
        try {
            $configured = curl_setopt_array($handle, [
                CURLOPT_HTTPGET => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_MAXREDIRS => 0,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_PROXY => '',
                CURLOPT_NOPROXY => '*',
                CURLOPT_RESOLVE => [$host . ':443:' . $ips[0]],
                CURLOPT_ENCODING => '',
                CURLOPT_HTTPHEADER => ['Accept: text/calendar'],
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                    if (strlen($body) + strlen($chunk) > self::MAX_BYTES) {
                        return 0;
                    }
                    $body .= $chunk;
                    return strlen($chunk);
                },
            ]);
            if (!$configured || curl_exec($handle) !== true ||
                curl_getinfo($handle, CURLINFO_RESPONSE_CODE) !== 200) {
                throw new RuntimeException('Calendar download failed.');
            }
        } finally {
            curl_close($handle);
        }

        return self::parse($body, $start, $end, $zone);
    }

    private static function assertWindow(DateTimeImmutable $start, DateTimeImmutable $end): void
    {
        $duration = $end->getTimestamp() - $start->getTimestamp();
        if ($duration <= 0 || $duration > self::MAX_DAYS * 86400) {
            throw new InvalidArgumentException('Calendar reading window must be positive and at most 93 days.');
        }
    }

    /**
     * Parse a complete RFC 5545 snapshot, returning merged half-open UTC busy
     * intervals. Floating and all-day dates use the explicitly supplied
     * provider timezone, not the PHP host timezone.
     *
     * Fail on unsupported or ambiguous input rather than opening slots.
     */
    public static function parse(string $ics, DateTimeImmutable $start, DateTimeImmutable $end, DateTimeZone $zone): array
    {
        self::assertWindow($start, $end);
        if (strlen($ics) > self::MAX_BYTES) {
            throw new InvalidArgumentException('Calendar payload exceeds the size limit.');
        }
        $ics = preg_replace('/^\xEF\xBB\xBF/', '', $ics);
        $ics = trim($ics, "\r\n");
        if (!preg_match('/^BEGIN:VCALENDAR\r?\n/i', $ics) ||
            !preg_match('/\r?\nEND:VCALENDAR$/i', $ics)) {
            throw new InvalidArgumentException('Incomplete calendar payload.');
        }

        try {
            $calendar = Reader::read($ics);
            if (!$calendar instanceof VCalendar || (string) ($calendar->VERSION ?? '') !== '2.0') {
                throw new RuntimeException('Not an iCalendar 2.0 snapshot.');
            }

            // Restrict v1 to ordinary Outlook recurrences. Unsupported rules
            // invalidate the snapshot; they never silently free a slot.
            $count = 0;
            $master = [];
            $instances = [];
            foreach ($calendar->select('VEVENT') as $event) {
                $count++;
                $uid = (string) ($event->UID ?? '');
                if ($count > self::MAX_COMPONENTS || $uid === '' || !isset($event->DTSTART)) {
                    throw new RuntimeException('Calendar event invalid or limit exceeded.');
                }
                $rid = (string) ($event->{'RECURRENCE-ID'} ?? '');
                if ($rid === '') {
                    if (isset($master[$uid])) {
                        throw new RuntimeException('Calendar has duplicate event masters.');
                    }
                    $master[$uid] = true;
                } else {
                    $key = $uid . "\0" . $rid;
                    if (isset($instances[$key])) {
                        throw new RuntimeException('Calendar has duplicate recurrence exceptions.');
                    }
                    $instances[$key] = true;
                }
                if (isset($event->RRULE)) {
                    $rule = strtoupper((string) $event->RRULE);
                    if (!preg_match('/(?:^|;)FREQ=(DAILY|WEEKLY|MONTHLY|YEARLY)(?:;|$)/', $rule) ||
                        preg_match('/(?:^|;)(BYSECOND|BYMINUTE|BYHOUR|RSCALE)=/', $rule)) {
                        throw new RuntimeException('Calendar contains unsupported recurrence.');
                    }
                }
            }

            if (!$count) {
                // A successfully parsed, complete empty calendar is valid.
                return [];
            }

            $expanded = $calendar->expand($start, $end, $zone);
            $intervals = [];
            $count = 0;
            foreach ($expanded->select('VEVENT') as $event) {
                if (++$count > self::MAX_OCCURRENCES) {
                    throw new RuntimeException('Calendar occurrence limit exceeded.');
                }
                if (strtoupper((string) ($event->STATUS ?? 'CONFIRMED')) === 'CANCELLED' ||
                    strtoupper((string) ($event->TRANSP ?? 'OPAQUE')) === 'TRANSPARENT' ||
                    strtoupper((string) ($event->{'X-MICROSOFT-CDO-BUSYSTATUS'} ?? 'BUSY')) === 'FREE') {
                    continue;
                }

                $begin = $event->DTSTART->getDateTime($zone);
                if (isset($event->DTEND)) {
                    $finish = $event->DTEND->getDateTime($zone);
                } elseif (isset($event->DURATION)) {
                    $finish = (clone $begin)->add(new DateInterval(ltrim((string) $event->DURATION, '+')));
                } elseif (preg_match('/^\d{8}$/', (string) $event->DTSTART)) {
                    $finish = (clone $begin)->modify('+1 day');
                } else {
                    $finish = $begin;
                }
                if (!$begin || !$finish || $finish < $begin) {
                    throw new RuntimeException('Calendar event has invalid dates.');
                }

                $a = max($begin->getTimestamp(), $start->getTimestamp());
                $b = min($finish->getTimestamp(), $end->getTimestamp());
                if ($b > $a) {
                    $intervals[] = [$a, $b];
                }
            }

            // Merge intersecting/adjacent intervals. Identity and event contents
            // do not need to be persisted for availability-only subscriptions.
            usort($intervals, static fn(array $a, array $b): int => $a <=> $b);
            $merged = [];
            foreach ($intervals as [$a, $b]) {
                $last = count($merged) - 1;
                if ($last >= 0 && $a <= $merged[$last][1]) {
                    $merged[$last][1] = max($merged[$last][1], $b);
                } else {
                    $merged[] = [$a, $b];
                }
            }
            return array_map(static fn(array $i): array => [
                'start_utc' => gmdate('Y-m-d\TH:i:s\Z', $i[0]),
                'end_utc' => gmdate('Y-m-d\TH:i:s\Z', $i[1]),
            ], $merged);
        } catch (Throwable $e) {
            // Never disclose feed contents or event details in application logs/UI.
            throw new RuntimeException('Calendar payload could not be safely interpreted.');
        }
    }
}
