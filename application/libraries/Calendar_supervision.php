<?php defined('BASEPATH') or exit('No direct script access allowed');

require_once APPPATH . 'libraries/Caldav_journal.php';
require_once APPPATH . 'libraries/Outlook_calendar_store.php';

/** Read-only, provider-scoped diagnostic. No write, sync, refresh, SMTP or apply operation. */
final class Calendar_supervision
{
    private const LIMIT = 3000;
    private const MAX_FINDINGS = 100;
    private const MAX_COMPARISONS = 100000;

    public static function notificationStatus(array $provider): array
    {
        $db = get_instance()->db;
        $counts = array_fill_keys(['waiting', 'verified', 'sending', 'sent', 'uncertain', 'superseded'], 0);
        if ($db->table_exists('appointment_notification_outbox')) {
            $rows = $db->select('state, COUNT(*) AS n')->where('provider_id', (int) $provider['id'])
                ->group_by('state')->get('appointment_notification_outbox')->result_array();
            foreach ($rows as $row) {
                if (isset($counts[$row['state']])) $counts[$row['state']] = (int) $row['n'];
            }
        }
        return [
            'customer_enabled' => filter_var(setting('customer_notifications'), FILTER_VALIDATE_BOOLEAN),
            'provider_enabled' => filter_var($provider['settings']['notifications'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'provider_address_configured' => !empty($provider['email']),
            'counts' => $counts,
        ];
    }

    private static function localSnapshot(array $provider, string $from, string $to): array
    {
        $db = get_instance()->db;
        $pid = (int) $provider['id'];
        $local = $db->where('id_users_provider', $pid)->where('start_datetime <', $to)
            ->where('end_datetime >', $from)->order_by('id')->limit(self::LIMIT + 1)->get('appointments')->result_array();
        $journal = $db->where('provider_id', $pid)->order_by('id')->limit(self::LIMIT + 1)
            ->get('caldav_journal')->result_array();
        if (count($local) > self::LIMIT || count($journal) > self::LIMIT) {
            throw new RuntimeException('Calendar inventory exceeds safe diagnostic limit.');
        }
        return [$local, $journal];
    }

    /** Outlook stores merged busy intervals, not event identities. Never infer duplicates from them. */
    public static function report(array $provider, int $days = 30): array
    {
        $zone = new DateTimeZone($provider['timezone']);
        $start = new DateTimeImmutable('today', $zone);
        if (!in_array($days, [7, 30, 90], true)) throw new InvalidArgumentException('Invalid diagnostic coverage.');
        $end = $start->modify('+' . $days . ' days');
        $from = $start->format('Y-m-d H:i:s');
        $to = $end->format('Y-m-d H:i:s');
        [$local, $journal] = self::localSnapshot($provider, $from, $to);
        $settings = $provider['settings'];
        $enabled = filter_var($settings['caldav_sync'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $source = $enabled ? Caldav_journal::source($settings) : null;
        $outlook = Outlook_calendar_store::status($provider);
        $outlookIntervals = [];
        $outlookState = !$outlook['enabled'] ? 'disabled' : 'unavailable';
        if ($outlook['enabled'] && $outlook['fresh']) {
            try {
                $intervals = Outlook_calendar_store::auditIntervals($provider, $start, $end);
                if ($intervals !== null && count($intervals) <= self::LIMIT) {
                    $outlookIntervals = $intervals;
                    $outlookState = 'cached';
                }
            } catch (Throwable $e) { /* unavailable is never treated as empty */ }
        }
        $remote = [];
        $remoteState = $enabled ? 'unavailable' : 'disabled';
        if ($enabled) {
            try {
                $CI = get_instance();
                $CI->load->library('caldav_sync');
                $events = $CI->caldav_sync->get_sync_events($provider, $from, $to);
                if (count($events) <= self::LIMIT) {
                    $remote = $events;
                    $remoteState = 'read';
                }
            } catch (Throwable $e) { /* no secret or remote error body returned */ }
        }

        // If a concurrent sync or source switch occurred, do not present stale evidence.
        $fresh = get_instance()->providers_model->find((int) $provider['id']);
        if ($fresh['timezone'] !== $provider['timezone'] || $fresh['settings'] !== $settings ||
            self::localSnapshot($fresh, $from, $to) !== [$local, $journal] ||
            Outlook_calendar_store::status($fresh) !== $outlook) {
            throw new RuntimeException('Calendar state changed during diagnostic. Retry.');
        }

        $mappings = [];
        $held = ['current' => 0, 'historical' => 0];
        foreach ($journal as $row) {
            $current = $source !== null && $row['source_key'] === $source;
            if ($row['state'] === 'held') ++$held[$current ? 'current' : 'historical'];
            if ($current) $mappings[(int) $row['appointment_id']] = $row;
        }
        $records = [];
        $counts = ['appointments' => 0, 'internal' => 0, 'projection' => 0, 'unverified' => 0,
            'baikal_busy' => 0, 'baikal_free_or_cancelled' => 0, 'outlook_intervals' => count($outlookIntervals)];
        foreach ($local as $row) {
            $mapping = $mappings[(int) $row['id']] ?? null;
            $kind = empty($row['is_unavailability']) ? 'appointments' :
                (Caldav_journal::isInternalBlock($provider, $row, $mapping) ? 'internal' :
                    (($mapping['ownership'] ?? '') === 'projection' ? 'projection' : 'unverified'));
            ++$counts[$kind];
            $verifiedLink = $mapping && $mapping['state'] === 'clean' &&
                in_array($mapping['ownership'], ['owned', 'projection'], true) &&
                (($kind === 'appointments' && $mapping['record_kind'] === 'appointment' && $mapping['ownership'] === 'owned') ||
                ($kind === 'projection' && $mapping['record_kind'] === 'projection' && $mapping['ownership'] === 'projection')) &&
                !empty($mapping['remote_etag']) && !empty($mapping['local_hash']) &&
                $mapping['uid'] === $row['id_caldav_calendar'] &&
                hash_equals($mapping['local_hash'], Caldav_journal::localHash($row));
            $records[] = ['kind' => $kind, 'id' => (int) $row['id'],
                'uid' => $verifiedLink ? $mapping['uid'] : null,
                'start' => $row['start_datetime'], 'end' => $row['end_datetime']];
        }
        foreach ($remote as $event) {
            if ($event['status'] === 'CANCELLED' || $event['transparency'] === 'TRANSPARENT' ||
                $event['end_datetime'] <= $event['start_datetime']) {
                ++$counts['baikal_free_or_cancelled'];
                continue;
            }
            ++$counts['baikal_busy'];
            $records[] = ['kind' => 'baikal', 'id' => null, 'uid' => $event['id'],
                'start' => $event['start_datetime'], 'end' => $event['end_datetime']];
        }
        foreach ($outlookIntervals as $interval) {
            $records[] = ['kind' => 'outlook', 'id' => null, 'uid' => null,
                'start' => $interval['start_datetime'], 'end' => $interval['end_datetime']];
        }
        return ['provider_id' => (int) $provider['id'], 'from' => $from, 'to' => $to, 'timezone' => $provider['timezone'],
            'baikal' => $remoteState, 'outlook' => $outlookState, 'counts' => $counts, 'held' => $held,
            'notifications' => self::notificationStatus($provider)] + self::compare($records);
    }

    /** Intervals are provider wall time. Compare exact coincidence separately from overlap.
     * Known UID + same interval is an expected mirror, not proof of revision ownership.
     * Do not expose remote UID/title, contact details or executable actions.
     */
    public static function compare(array $records): array
    {
        $records = array_values(array_filter($records, fn($r) => $r['start'] < $r['end']));
        usort($records, fn($a, $b) => [$a['start'], $a['end']] <=> [$b['start'], $b['end']]);
        $counts = array_fill_keys(['expected_mirror', 'same_slot', 'uid_collision', 'booking_overlap', 'outlook_overlap'], 0);
        $findings = [];
        $seen = [];
        $uidCounts = [];
        $comparisons = 0;
        $complete = true;
        $add = function (string $code, array $a, array $b) use (&$counts, &$findings) {
            ++$counts[$code];
            if ($code !== 'expected_mirror' && count($findings) < self::MAX_FINDINGS) {
                $safe = fn($r) => array_intersect_key($r, array_flip(['kind', 'id', 'start', 'end']));
                $findings[] = ['code' => $code, 'first' => $safe($a), 'second' => $safe($b),
                    'plan' => $code === 'booking_overlap' ? 'protect_booking' :
                        ($code === 'outlook_overlap' ? 'check_busy_sources' : 'compare_preserve_both')];
            }
        };
        // Same remote UID appearing more than once is anomalous (recurrence instances have distinct IDs).
        foreach ($records as $r) {
            if ($r['kind'] !== 'baikal' || empty($r['uid'])) continue;
            $uidCounts[$r['uid']] = ($uidCounts[$r['uid']] ?? 0) + 1;
            if (isset($seen[$r['uid']])) $add('uid_collision', $seen[$r['uid']], $r);
            else $seen[$r['uid']] = $r;
        }
        $active = [];
        foreach ($records as $r) {
            foreach ($active as $i => $a) {
                if (++$comparisons > self::MAX_COMPARISONS) {
                    $complete = false;
                    break 2;
                }
                if ($a['end'] <= $r['start']) {
                    unset($active[$i]);
                    continue;
                }
                $exact = $a['start'] === $r['start'] && $a['end'] === $r['end'];
                $mirror = $exact && (($a['kind'] === 'baikal' && in_array($r['kind'], ['appointments','projection'], true)) ||
                    ($r['kind'] === 'baikal' && in_array($a['kind'], ['appointments','projection'], true))) &&
                    !empty($a['uid']) && $a['uid'] === $r['uid'] && ($uidCounts[$a['uid']] ?? 0) === 1;
                if ($mirror) {
                    $add('expected_mirror', $a, $r);
                } elseif ($a['kind'] === 'outlook' || $r['kind'] === 'outlook') {
                    if ($a['kind'] !== $r['kind']) $add('outlook_overlap', $a, $r);
                } elseif ($exact) {
                    $add('same_slot', $a, $r);
                } elseif ($a['kind'] === 'appointments' || $r['kind'] === 'appointments') {
                    $add('booking_overlap', $a, $r);
                }
            }
            $active[] = $r;
        }
        return ['comparisons_complete' => $complete, 'pair_counts' => $counts, 'findings' => $findings,
            'findings_truncated' => array_sum($counts) - $counts['expected_mirror'] > count($findings)];
    }
}
