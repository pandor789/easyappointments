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
        return [
            'id' => (int) $row['id'], 'appointment_id' => (int) $row['appointment_id'],
            'kind' => $kind, 'ownership' => $ownership, 'reason' => $reason,
            'source' => $isCurrent ? 'current' : 'historical_or_disconnected',
            'local_type' => $localType, 'local_link' => $link, 'local_revision' => $localRevision,
            'remote_baseline' => !empty($row['remote_etag']),
            'classification' => $classification, 'can_check' => $canCheck,
            // Dates are visible only for the selected provider. No names, titles, notes, URLs, UID or ETag.
            'local_start' => $sameProvider ? $local['start_datetime'] : null,
            'local_end' => $sameProvider ? $local['end_datetime'] : null,
        ];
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
            return ['state' => 'unverified', 'start' => null, 'end' => null];
        }
        // A reconfiguration or concurrent journal change invalidates the displayed comparison.
        $fresh = $CI->providers_model->find((int) $provider['id']);
        $freshRow = $CI->db->get_where('caldav_journal', ['id' => $id, 'provider_id' => (int) $provider['id']])->row_array();
        if (!$freshRow || $freshRow !== $row || self::activeSource($fresh) !== self::activeSource($provider) ||
            self::evidence($fresh, $freshRow) !== $before) {
            return ['state' => 'obsolete', 'start' => null, 'end' => null];
        }
        if ($revision === null) {
            return ['state' => 'not_found', 'start' => null, 'end' => null];
        }
        if (($revision['event']['id'] ?? null) !== $row['uid'] || empty($revision['etag'])) {
            return ['state' => 'unverified', 'start' => null, 'end' => null];
        }
        $state = empty($row['remote_etag']) ? 'no_baseline'
            : (hash_equals($row['remote_etag'], $revision['etag']) ? 'same_revision' : 'changed_revision');
        return ['state' => $state, 'start' => $revision['event']['start_datetime'], 'end' => $revision['event']['end_datetime']];
    }
}
