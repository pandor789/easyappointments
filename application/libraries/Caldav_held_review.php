<?php defined('BASEPATH') or exit('No direct script access allowed');

require_once APPPATH . 'libraries/Caldav_journal.php';

/**
 * Read-only reconciliation workbench. Neither appointments nor journal entries
 * are changed here. A remote check uses only the configured current collection;
 * it never tries the historical URL, never accepts a UID from the browser and
 * never uses the transport write methods. An ETag match is evidence of revision
 * continuity, not authorization to delete an event.
 */
final class Caldav_held_review
{
    private const PAGE_SIZE = 100;

    private static function activeSource(array $provider): ?string
    {
        $settings = $provider['settings'];
        return filter_var($settings['caldav_sync'] ?? false, FILTER_VALIDATE_BOOLEAN)
            ? Caldav_journal::source($settings) : null;
    }

    /** Compare normalized SQL datetimes without rounding, grouping, or assuming overlap means duplicate. */
    private static function relation(?array $local, ?string $start, ?string $end): string
    {
        if (!$local || !$start || !$end || empty($local['start_datetime']) || empty($local['end_datetime']) ||
            $start >= $end || $local['start_datetime'] >= $local['end_datetime']) {
            return 'unknown';
        }
        if ($start === $local['start_datetime'] && $end === $local['end_datetime']) {
            return 'exact';
        }
        return $start < $local['end_datetime'] && $end > $local['start_datetime'] ? 'overlap' : 'different';
    }

    /**
     * A same-slot event alone is not a duplicate. The strong signal requires a
     * second local unavailability with the exact same UID, same provider, current
     * source and a clean, unchanged projection journal entry with a known ETag.
     * No titles, UIDs, external content, or other providers' data are exposed.
     */
    private static function duplicates(array $provider, array $row, ?array $local, bool $isCurrent,
                                       string $classification, string $localType): array
    {
        $counts = ['scope' => 'not_checked', 'projection_exact' => 0, 'projection_overlap' => 0,
            'projection_different' => 0, 'projection_unknown_interval' => 0, 'unverified_linked' => 0,
            'customer_linked' => 0, 'other_same_slot' => 0, 'other_held_same_uid' => 0,
            'projection_baseline_diff' => 0];
        if (!$isCurrent || $localType === 'other_provider' || empty($row['uid']) ||
            str_contains($row['uid'], '-RECURRENCE-')) {
            return $counts;
        }
        $counts['scope'] = 'current';
        $db = get_instance()->db;
        $pid = (int) $provider['id'];
        $held = $db->get_where('caldav_journal', [
            'provider_id' => $pid, 'source_key' => $row['source_key'], 'state' => 'held',
            'uid' => $row['uid'], 'id !=' => (int) $row['id'],
        ])->result_array();
        foreach ($held as $other) {
            if ($other['uid'] === $row['uid']) ++$counts['other_held_same_uid'];
        }
        $linked = $db->get_where('appointments', [
            'id_users_provider' => $pid, 'id_caldav_calendar' => $row['uid'], 'id !=' => (int) $row['appointment_id'],
        ])->result_array();
        foreach ($linked as $candidate) {
            // MySQL's collation can match case-insensitively; UID identity is strict.
            if ($candidate['id_caldav_calendar'] !== $row['uid']) {
                continue;
            }
            if (empty($candidate['is_unavailability'])) {
                ++$counts['customer_linked'];
                continue;
            }
            $projection = Caldav_journal::row($provider, (int) $candidate['id']);
            if (!$projection || $projection['uid'] !== $row['uid'] || $projection['ownership'] !== 'projection' ||
                $projection['record_kind'] !== 'projection' || $projection['state'] !== 'clean' ||
                empty($projection['remote_etag']) || empty($projection['local_hash']) ||
                !hash_equals($projection['local_hash'], Caldav_journal::localHash($candidate))) {
                ++$counts['unverified_linked'];
                continue;
            }
            if (empty($row['remote_etag']) || !hash_equals($row['remote_etag'], $projection['remote_etag'])) {
                ++$counts['projection_baseline_diff'];
            }
            // Only a proven internal original qualifies as an exact duplicate.
            // A projection of a missing/changed/ambiguous original remains evidence, not a deletion candidate.
            $relation = $classification === 'detached_internal'
                ? self::relation($local, $candidate['start_datetime'], $candidate['end_datetime']) : 'unknown';
            ++$counts[match ($relation) {
                'exact' => 'projection_exact',
                'overlap' => 'projection_overlap',
                'different' => 'projection_different',
                default => 'projection_unknown_interval',
            }];
        }
        if ($localType === 'internal_or_projection' && !empty($local['start_datetime']) && !empty($local['end_datetime'])) {
            $coincident = $db->get_where('appointments', [
                'id_users_provider' => $pid, 'is_unavailability' => 1,
                'start_datetime' => $local['start_datetime'], 'end_datetime' => $local['end_datetime'],
                'id !=' => (int) $row['appointment_id'],
            ])->result_array();
            foreach ($coincident as $candidate) {
                if ($candidate['id_caldav_calendar'] !== $row['uid']) {
                    ++$counts['other_same_slot'];
                }
            }
        }
        return $counts;
    }

    /** Evidence-only plan. No plan is executable; there is no apply endpoint. */
    private static function plan(array $evidence, string $remoteState = 'unchecked',
                                 string $remoteRelation = 'unknown'): string
    {
        $d = $evidence['duplicates'];
        if ($evidence['classification'] === 'protect_customer' || $d['customer_linked'] > 0) {
            return 'protect_customer';
        }
        if ($evidence['source'] !== 'current') {
            return 'preserve_historical';
        }
        if (!$evidence['can_check'] || $evidence['classification'] === 'provider_mismatch') {
            return 'preserve_ambiguous';
        }
        if ($remoteState === 'unchecked') {
            return 'verify_remote';
        }
        if ($remoteState === 'not_found') {
            return 'preserve_remote_not_found';
        }
        if ($remoteState === 'changed_revision') {
            return 'preserve_remote_changed';
        }
        if ($remoteState !== 'same_revision') {
            return 'preserve_unverified';
        }
        if ($evidence['classification'] !== 'detached_internal' || $d['unverified_linked'] > 0 ||
            $d['projection_overlap'] > 0 || $d['projection_different'] > 0 ||
            $d['projection_unknown_interval'] > 0 || $d['projection_baseline_diff'] > 0 ||
            $d['other_held_same_uid'] > 0) {
            return 'preserve_ambiguous';
        }
        if ($remoteRelation !== 'exact') {
            return 'review_time_difference';
        }
        return $d['projection_exact'] > 0 ? 'review_duplicate_projection' : 'review_old_mirror';
    }

    private static function result(array $evidence, string $state, ?string $start = null, ?string $end = null): array
    {
        $relation = self::relation([
            'start_datetime' => $evidence['local_start'], 'end_datetime' => $evidence['local_end'],
        ], $start, $end);
        return ['state' => $state, 'start' => $start, 'end' => $end,
            'relation' => $relation, 'plan' => self::plan($evidence, $state, $relation)];
    }

    private static function evidence(array $provider, array $row): array
    {
        $db = get_instance()->db;
        $local = $db->get_where('appointments', ['id' => (int) $row['appointment_id']])->row_array();
        $kind = in_array($row['record_kind'], ['appointment', 'internal', 'projection'], true)
            ? $row['record_kind'] : 'unknown';
        $ownership = in_array($row['ownership'], ['owned', 'projection', 'legacy'], true)
            ? $row['ownership'] : 'unknown';
        $reason = in_array($row['reason'], ['internal_local_only', 'unverified_legacy_record_type', 'non_appointment_export_blocked'], true)
            ? $row['reason'] : 'other';
        $localType = !$local ? 'missing' : ((int) $local['id_users_provider'] !== (int) $provider['id']
            ? 'other_provider' : (!empty($local['is_unavailability']) ? 'internal_or_projection' : 'appointment'));
        $sameProvider = in_array($localType, ['internal_or_projection', 'appointment'], true);
        $link = !$sameProvider ? 'not_applicable' : (empty($local['id_caldav_calendar'])
            ? 'detached' : ($local['id_caldav_calendar'] === $row['uid'] ? 'same' : 'different'));
        $localRevision = !$sameProvider || empty($row['local_hash']) ? 'unknown'
            : (hash_equals($row['local_hash'], Caldav_journal::localHash($local)) ? 'same' : 'changed');
        $source = self::activeSource($provider);
        $isCurrent = $source !== null && hash_equals($source, $row['source_key']);
        // Conservative categories describe evidence, not an instruction to modify the calendar.
        $classification = 'uncertain';
        if ($localType === 'other_provider') {
            $classification = 'provider_mismatch';
        } elseif ($kind === 'appointment' || $localType === 'appointment') {
            $classification = 'protect_customer';
        } elseif ($localType === 'missing') {
            $classification = 'missing_local';
        } elseif ($kind === 'internal' && $ownership === 'owned' && $link === 'detached') {
            $classification = $localRevision === 'same' ? 'detached_internal' : 'internal_review';
        } elseif ($link === 'same' || $link === 'different') {
            $classification = 'linked_review';
        }
        $canCheck = $isCurrent && $localType !== 'other_provider' && !empty($row['uid'])
            && !str_contains($row['uid'], '-RECURRENCE-');
        $evidence = [
            'id' => (int) $row['id'], 'appointment_id' => (int) $row['appointment_id'],
            'kind' => $kind, 'ownership' => $ownership, 'reason' => $reason,
            'source' => $isCurrent ? 'current' : 'historical_or_disconnected',
            'local_type' => $localType, 'local_link' => $link, 'local_revision' => $localRevision,
            'remote_baseline' => !empty($row['remote_etag']),
            'classification' => $classification, 'can_check' => $canCheck,
            // Dates are visible only for the selected provider. No names, titles, notes, URLs, UID or ETag.
            'local_start' => $sameProvider ? $local['start_datetime'] : null,
            'local_end' => $sameProvider ? $local['end_datetime'] : null,
            'duplicates' => self::duplicates($provider, $row, $local, $isCurrent, $classification, $localType),
        ];
        return $evidence + ['plan' => self::plan($evidence)];
    }

    public static function inventory(array $provider, int $page = 1): array
    {
        $db = get_instance()->db;
        $where = ['provider_id' => (int) $provider['id'], 'state' => 'held'];
        $total = (int) $db->where($where)->count_all_results('caldav_journal');
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = max(1, min($page, $pages));
        $source = self::activeSource($provider);
        $current = $source === null ? 0
            : (int) $db->where($where + ['source_key' => $source])->count_all_results('caldav_journal');
        $rows = $db->where($where)->order_by('id', 'asc')
            ->limit(self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE)->get('caldav_journal')->result_array();
        return [
            'provider_id' => (int) $provider['id'], 'total' => $total, 'current' => $current,
            'historical' => $total - $current, 'page' => $page, 'pages' => $pages,
            'timezone' => $provider['timezone'], 'rows' => array_map(fn($row) => self::evidence($provider, $row), $rows),
        ];
    }

    public static function checkRemote(array $provider, int $id): array
    {
        $CI = get_instance();
        $row = $CI->db->get_where('caldav_journal', [
            'id' => $id, 'provider_id' => (int) $provider['id'], 'state' => 'held',
        ])->row_array();
        $before = $row ? self::evidence($provider, $row) : null;
        if (!$before || !$before['can_check']) {
            throw new InvalidArgumentException('Mapping not eligible for read-only check.');
        }
        // Only this known UID, from the stored record, is read. No bulk write,
        // queue, sync, deletion or local appointment operation is invoked.
        try {
            $CI->load->library('caldav_sync');
            $revision = $CI->caldav_sync->get_event_revision($provider, $row['uid']);
        } catch (Throwable $e) {
            // Do not leak DAV URLs, response content, credentials, or event metadata.
            return self::result($before, 'unverified');
        }
        // A reconfiguration or concurrent journal change invalidates the displayed comparison.
        $fresh = $CI->providers_model->find((int) $provider['id']);
        $freshRow = $CI->db->get_where('caldav_journal', ['id' => $id, 'provider_id' => (int) $provider['id']])->row_array();
        if (!$freshRow || $freshRow !== $row || self::activeSource($fresh) !== self::activeSource($provider) ||
            self::evidence($fresh, $freshRow) !== $before) {
            return self::result($before, 'obsolete');
        }
        if ($revision === null) {
            return self::result($before, 'not_found');
        }
        if (($revision['event']['id'] ?? null) !== $row['uid'] || empty($revision['etag'])) {
            return ['state' => 'unverified', 'start' => null, 'end' => null];
        }
        $state = empty($row['remote_etag']) ? 'no_baseline'
            : (hash_equals($row['remote_etag'], $revision['etag']) ? 'same_revision' : 'changed_revision');
        return self::result($before, $state, $revision['event']['start_datetime'], $revision['event']['end_datetime']);
    }
}
