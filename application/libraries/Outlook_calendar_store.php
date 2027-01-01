<?php defined('BASEPATH') or exit('No direct script access allowed');

require_once APPPATH . 'libraries/Ics_busy_source.php';
require_once APPPATH . 'libraries/Calendar_identity.php';

/**
 * One optional read-only Outlook snapshot per provider. No appointment rows,
 * outbound DAV operations or event contents. All timestamps persisted in UTC.
 */
final class Outlook_calendar_store
{
    private const MAX_AGE = 1200; // 20 minutes; recommended polling every 5 min.
    private const POLL_INTERVAL = 300;
    private const ACTIVE_ATTEMPT = 60;

    private static function db(): object
    {
        return get_instance()->db;
    }

    private static function row(int $id): ?array
    {
        if (!self::db()->table_exists('outlook_sources')) {
            return null;
        }
        return self::db()->get_where('outlook_sources', ['provider_id' => $id])->row_array() ?: null;
    }

    private static function zone(array $provider): DateTimeZone
    {
        return new DateTimeZone($provider['timezone']);
    }

    private static function utc(DateTimeInterface $date): string
    {
        return gmdate('Y-m-d H:i:s', $date->getTimestamp());
    }

    private static function timestamp(string $value): int
    {
        return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->getTimestamp();
    }

    private static function key(): string
    {
        $key = config('encryption_key');
        if (!is_string($key) || strlen($key) < 16) {
            throw new RuntimeException('Calendar encryption configuration is not available.');
        }
        return hash_hkdf('sha256', $key, 32, 'owavi-outlook-ics-url-v1');
    }

    private static function seal(string $url, int $id): string
    {
        $iv = random_bytes(12);
        $encrypted = openssl_encrypt($url, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag, 'outlook:' . $id, 16);
        if ($encrypted === false) {
            throw new RuntimeException('Calendar link could not be protected.');
        }
        return base64_encode($iv . $tag . $encrypted);
    }

    private static function open(string $cipher, int $id): string
    {
        $raw = base64_decode($cipher, true);
        if ($raw === false || strlen($raw) < 29) {
            throw new RuntimeException('Calendar link is unavailable.');
        }
        $url = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA,
            substr($raw, 0, 12), substr($raw, 12, 16), 'outlook:' . $id);
        if ($url === false) {
            throw new RuntimeException('Calendar link could not be decrypted.');
        }
        return $url;
    }

    private static function write(int $id, array $fields, bool $insert = false): void
    {
        $ok = $insert
            ? self::db()->insert('outlook_sources', ['provider_id' => $id] + $fields)
            : self::db()->update('outlook_sources', $fields, ['provider_id' => $id]);
        if (!$ok) {
            throw new RuntimeException('Calendar snapshot could not be saved.');
        }
    }

    private static function window(array $provider): array
    {
        $today = new DateTimeImmutable('today', self::zone($provider));
        return [$today->modify('-1 day'), $today->modify('+90 days')];
    }

    /** Reader injection is for offline CLI fixtures only; web actions cannot supply one. */
    private static function snapshot(array $provider, string $url, ?callable $reader): array
    {
        [$from, $to] = self::window($provider);
        Ics_busy_source::validateUrl($url);
        $intervals = $reader
            ? $reader($url, $from, $to, self::zone($provider))
            : (new Ics_busy_source())->read($url, $from, $to, self::zone($provider));
        // The parser promises ordered, clipped, merged UTC intervals. Do not
        // persist or use a response that does not satisfy this contract.
        if (!is_array($intervals) || count($intervals) > 10000) {
            throw new RuntimeException('Invalid calendar snapshot.');
        }
        $previous = $from->getTimestamp() - 1;
        foreach ($intervals as $interval) {
            if (array_keys($interval) !== ['start_utc', 'end_utc']) {
                throw new RuntimeException('Invalid calendar snapshot.');
            }
            $a = self::timestamp($interval['start_utc']);
            $b = self::timestamp($interval['end_utc']);
            if ($a <= $previous || $a >= $b || $a < $from->getTimestamp() || $b > $to->getTimestamp() ||
                gmdate('Y-m-d\TH:i:s\Z', $a) !== $interval['start_utc'] ||
                gmdate('Y-m-d\TH:i:s\Z', $b) !== $interval['end_utc']) {
                throw new RuntimeException('Invalid calendar snapshot.');
            }
            $previous = $b;
        }
        return [
            'timezone' => $provider['timezone'], 'covered_start' => self::utc($from), 'covered_end' => self::utc($to),
            'intervals' => json_encode($intervals, JSON_THROW_ON_ERROR),
            'last_success' => gmdate('Y-m-d H:i:s'), 'last_error' => null, 'attempt_token' => null,
        ];
    }

    /** Validate and read the replacement before changing the current source. */
    public static function connect(array $provider, string $url, ?callable $reader = null): void
    {
        if ($reader !== null && !is_cli()) {
            throw new RuntimeException('Test reader is CLI only.');
        }
        $id = (int) $provider['id'];
        $before = self::row($id);
        $snapshot = self::snapshot($provider, $url, $reader);
        $encrypted = self::seal($url, $id);
        Caldav_journal::lock();
        try {
            $current = self::row($id);
            if (($before['generation'] ?? null) !== ($current['generation'] ?? null)) {
                throw new RuntimeException('Calendar source changed; retry.');
            }
            self::write($id, $snapshot + [
                'encrypted_url' => $encrypted, 'generation' => bin2hex(random_bytes(16)),
                'last_attempt' => gmdate('Y-m-d H:i:s'),
            ], $current === null);
        } finally {
            Caldav_journal::unlock();
        }
    }

    /**
     * Network I/O outside the shared booking lock. Generation + attempt token
     * ensure a previous refresh cannot overwrite newer configuration/snapshot.
     */
    public static function refresh(array $provider, bool $manual = false, ?callable $reader = null): bool
    {
        if ($reader !== null && !is_cli()) {
            throw new RuntimeException('Test reader is CLI only.');
        }
        $id = (int) $provider['id'];
        Caldav_journal::lock();
        try {
            $row = self::row($id);
            if (!$row) {
                return false;
            }
            $age = $row['last_attempt'] ? time() - self::timestamp($row['last_attempt']) : PHP_INT_MAX;
            if (($row['attempt_token'] && $age < self::ACTIVE_ATTEMPT) ||
                (!$manual && $age < self::POLL_INTERVAL)) {
                return false;
            }
            $token = bin2hex(random_bytes(16));
            self::write($id, ['attempt_token' => $token, 'last_attempt' => gmdate('Y-m-d H:i:s')]);
        } finally {
            Caldav_journal::unlock();
        }

        try {
            $snapshot = self::snapshot($provider, self::open($row['encrypted_url'], $id), $reader);
        } catch (Throwable $e) {
            // No raw transport error, link, calendar bytes or event details in logs.
            $snapshot = ['last_error' => 'refresh_failed', 'attempt_token' => null];
        }

        Caldav_journal::lock();
        try {
            $current = self::row($id);
            if (!$current || $current['generation'] !== $row['generation'] || $current['attempt_token'] !== $token) {
                return false;
            }
            self::write($id, $snapshot);
            return $snapshot['last_error'] === null;
        } finally {
            Caldav_journal::unlock();
        }
    }

    public static function disconnect(array $provider): void
    {
        Caldav_journal::lock();
        try {
            if (!self::db()->delete('outlook_sources', ['provider_id' => (int) $provider['id']])) {
                throw new RuntimeException('Calendar source could not be disconnected.');
            }
        } finally {
            Caldav_journal::unlock();
        }
    }

    private static function fresh(array $row, array $provider): bool
    {
        return $row['timezone'] === $provider['timezone'] && !empty($row['last_success']) &&
            !empty($row['covered_start']) && !empty($row['covered_end']) && $row['intervals'] !== null &&
            time() - self::timestamp($row['last_success']) <= self::MAX_AGE &&
            self::timestamp($row['last_success']) <= time() + 30;
    }

    public static function name(array $provider): string
    {
        $row = self::row((int) $provider['id']);
        return Calendar_identity::preferences($provider, $row['generation'] ?? null)['outlook_name'];
    }

    public static function rename(array $provider, mixed $name): void
    {
        Caldav_journal::lock();
        try {
            $row = self::row((int) $provider['id']);
            if (!$row) throw new RuntimeException('Calendar is not connected.');
            Calendar_identity::saveOutlook((int) $provider['id'], $row['generation'], $name);
        } finally { Caldav_journal::unlock(); }
    }

    /** Safe status for administration; no URL, raw snapshot or event content. */
    public static function status(array $provider): array
    {
        $row = self::row((int) $provider['id']);
        if (!$row) {
            return ['enabled' => false, 'fresh' => false];
        }
        return [
            'enabled' => true, 'fresh' => self::fresh($row, $provider),
            'name' => Calendar_identity::preferences($provider, $row['generation'])['outlook_name'],
            'last_success' => $row['last_success'], 'last_attempt' => $row['last_attempt'],
            'covered_start' => $row['covered_start'], 'covered_end' => $row['covered_end'],
            'last_error' => $row['last_error'], 'interval_count' => count(json_decode($row['intervals'] ?? '[]', true) ?? []),
        ];
    }

    /**
     * null = configured but unverified/stale/outside coverage; [] = verified
     * free or not subscribed. A full local day is required for slot search.
     */
    public static function dayIntervals(array $provider, string $date): ?array
    {
        $row = self::row((int) $provider['id']);
        if (!$row) {
            return [];
        }
        try {
            $zone = self::zone($provider);
            $start = new DateTimeImmutable($date . ' 00:00:00', $zone);
            $end = $start->modify('+1 day');
            return self::intervals($row, $provider, $start, $end);
        } catch (Throwable $e) {
            return null;
        }
    }

    /** Projection to provider wall time, preserving half-open interval comparisons. */
    private static function intervals(array $row, array $provider, DateTimeImmutable $start, DateTimeImmutable $end): ?array
    {
        if (!self::fresh($row, $provider) || self::utc($start) < $row['covered_start'] ||
            self::utc($end) > $row['covered_end'] || $end <= $start) {
            return null;
        }
        $parsed = json_decode($row['intervals'], true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($parsed)) {
            return null;
        }
        $zone = self::zone($provider);
        $intervals = [];
        $previous = PHP_INT_MIN;
        foreach ($parsed as $i) {
            $a = self::timestamp($i['start_utc']);
            $b = self::timestamp($i['end_utc']);
            if ($a <= $previous || $a >= $b || $a < self::timestamp($row['covered_start']) ||
                $b > self::timestamp($row['covered_end'])) {
                return null;
            }
            $previous = $b;
            $lo = max($start->getTimestamp(), $a);
            $hi = min($end->getTimestamp(), $b);
            if ($lo < $hi) {
                $wallStart = (new DateTimeImmutable('@' . $lo))->setTimezone($zone)->format('Y-m-d H:i:s');
                $wallEnd = (new DateTimeImmutable('@' . $hi))->setTimezone($zone)->format('Y-m-d H:i:s');
                if ($wallStart >= $wallEnd) {
                    // A wall-clock fold cannot safely represent this exact interval.
                    return null;
                }
                $intervals[] = ['start_datetime' => $wallStart, 'end_datetime' => $wallEnd];
            }
        }
        // A repeated local hour is ambiguous in EA's wall-time storage.
        // Conservatively block it, rather than choosing an arbitrary occurrence.
        $transitions = $zone->getTransitions($start->getTimestamp() - 86400, $end->getTimestamp() + 86400);
        for ($i = 1; $transitions && $i < count($transitions); $i++) {
            $delta = $transitions[$i - 1]['offset'] - $transitions[$i]['offset'];
            if ($delta > 0) {
                $ts = $transitions[$i]['ts'];
                $foldStart = (new DateTimeImmutable('@' . $ts))->setTimezone($zone)->format('Y-m-d H:i:s');
                $foldEnd = (new DateTimeImmutable('@' . ($ts + $delta)))->setTimezone($zone)->format('Y-m-d H:i:s');
                if ($foldStart < $end->format('Y-m-d H:i:s') && $foldEnd > $start->format('Y-m-d H:i:s')) {
                    $intervals[] = ['start_datetime' => $foldStart, 'end_datetime' => $foldEnd];
                }
            }
        }
        return $intervals;
    }

    /** Read the cached busy coverage without refreshing or persisting anything. */
    public static function auditIntervals(array $provider, DateTimeImmutable $start, DateTimeImmutable $end): ?array
    {
        $row = self::row((int) $provider['id']);
        return $row ? self::intervals($row, $provider, $start, $end) : null;
    }

    /** Calendar display: use only the intersection of fresh cached coverage with the visible range.
     * A partial window is explicit; a stale/invalid snapshot is never shown as verified free.
     */
    public static function displayIntervals(array $provider, string $from, string $to): array
    {
        $row = self::row((int) $provider['id']);
        $result = ['state' => $row ? 'unavailable' : 'disabled', 'last_success' => $row['last_success'] ?? null, 'intervals' => []];
        if (!$row) return $result;
        try {
            if (!self::fresh($row, $provider)) {
                $result['state'] = 'stale';
                return $result;
            }
            $zone = self::zone($provider);
            $start = new DateTimeImmutable($from . ' 00:00:00', $zone);
            $end = new DateTimeImmutable($to . ' 00:00:00', $zone);
            if ($end <= $start || $end > $start->modify('+62 days')) return $result;
            $coverageStart = new DateTimeImmutable($row['covered_start'], new DateTimeZone('UTC'));
            $coverageEnd = new DateTimeImmutable($row['covered_end'], new DateTimeZone('UTC'));
            $lo = $start > $coverageStart ? $start : $coverageStart;
            $hi = $end < $coverageEnd ? $end : $coverageEnd;
            if ($lo >= $hi) {
                $result['state'] = 'outside_coverage';
                return $result;
            }
            $intervals = self::intervals($row, $provider, $lo->setTimezone($zone), $hi->setTimezone($zone));
            if ($intervals !== null) {
                $result['intervals'] = $intervals;
                $result['state'] = $lo == $start && $hi == $end ? 'fresh' : 'partial';
            }
        } catch (Throwable $e) { /* render unavailable, no network or data change */ }
        return $result;
    }

    /** Final booking/update check (called under the shared local calendar lock). */
    public static function blocksBooking(array $provider, array $appointment): bool
    {
        $row = self::row((int) $provider['id']);
        if (!$row) {
            return false;
        }
        try {
            $zone = self::zone($provider);
            $start = new DateTimeImmutable($appointment['start_datetime'], $zone);
            $end = new DateTimeImmutable($appointment['end_datetime'], $zone);
            if ($start->format('Y-m-d H:i:s') !== $appointment['start_datetime'] ||
                $end->format('Y-m-d H:i:s') !== $appointment['end_datetime']) {
                return true; // Nonexistent/invalid local clock times.
            }
            $intervals = self::intervals($row, $provider, $start, $end);
            if ($intervals === null) {
                return true;
            }
            foreach ($intervals as $i) {
                if ($i['start_datetime'] < $appointment['end_datetime'] &&
                    $i['end_datetime'] > $appointment['start_datetime']) {
                    return true;
                }
            }
            return false;
        } catch (Throwable $e) {
            return true;
        }
    }

    /** Model-level guard also covers direct API writes without a UI availability check. */
    public static function blocksRecord(array $appointment): bool
    {
        $id = (int) $appointment['id_users_provider'];
        if (!self::row($id)) {
            return false;
        }
        $provider = self::db()->select('id, timezone')->get_where('users', ['id' => $id])->row_array();
        return !$provider || self::blocksBooking($provider, $appointment);
    }
}
