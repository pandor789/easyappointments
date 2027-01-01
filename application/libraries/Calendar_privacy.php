<?php defined('BASEPATH') or exit('No direct script access allowed');

require_once APPPATH . 'libraries/Caldav_journal.php';

/** Privacy boundary: only local, proven internal blocks retain event contents. */
final class Calendar_privacy
{
    public static function external(array $row): bool
    {
        if (isset($row['calendar_source']) && $row['calendar_source'] !== 'easyappointments') return true;
        if (!empty($row['id_google_calendar']) || !empty($row['id_caldav_calendar'])) return true;
        if (empty($row['id'])) return false;
        // A detached or old mapping is not proof of local provenance.
        $db = get_instance()->db;
        if (!$db->table_exists('caldav_journal')) return false;
        return !Caldav_journal::isInternalBlock([], $row, null);
    }

    /** Do not send remote identities, notes, locations or other private fields. */
    public static function mask(array $row): array
    {
        if (!self::external($row)) return $row;
        $source = $row['calendar_source'] ?? (!empty($row['id_caldav_calendar']) &&
            empty($row['id_google_calendar']) ? 'baikal' : 'external_unknown');
        if ($source === 'easyappointments') $source = 'external_unknown';
        $safe = array_intersect_key($row, array_flip(['id', 'id_users_provider', 'start_datetime',
            'end_datetime', 'is_unavailability', 'book_datetime', 'update_datetime']));
        $safe += ['notes' => '', 'location' => '', 'hash' => null, 'id_google_calendar' => null,
            'id_caldav_calendar' => null, 'read_only' => true, 'calendar_source' => $source,
            'calendar_source_label' => $source === 'baikal' ? ($row['calendar_source_label'] ?? 'Baïkal') : 'Externe / non vérifié'];
        if (isset($row['provider']) && is_array($row['provider'])) {
            $safe['provider'] = array_intersect_key($row['provider'], array_flip(['id', 'first_name', 'last_name', 'timezone']));
        }
        return $safe;
    }

    public static function maskRows(array $rows): array
    {
        return array_map([self::class, 'mask'], $rows);
    }
}
