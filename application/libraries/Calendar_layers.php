<?php defined('BASEPATH') or exit('No direct script access allowed');

require_once APPPATH . 'libraries/Caldav_journal.php';
require_once APPPATH . 'libraries/Outlook_calendar_store.php';

/** Read-only presentation of the existing local synchronization state.
 * Visibility never changes availability, queues, appointments or remote calendars.
 */
final class Calendar_layers
{
    /** A clean local mirror is evidence of the last known revision, not a live DAV check. */
    public static function isKnownMirror(array $appointment, ?array $row): bool
    {
        return !empty($row) && $row['record_kind'] === 'appointment' && $row['ownership'] === 'owned' &&
            $row['state'] === 'clean' && !empty($row['remote_etag']) && !empty($row['local_hash']) &&
            !empty($appointment['id_caldav_calendar']) && $row['uid'] === $appointment['id_caldav_calendar'] &&
            hash_equals($row['local_hash'], Caldav_journal::localHash($appointment));
    }

    /** Attach scoped source provenance to the calendar response without a remote read. */
    public static function decorate(array $response, array $providers, string $from, string $to): array
    {
        $byId = [];
        $entries = [];
        $status = [];
        $outlook = [];
        foreach ($providers as $provider) {
            $id = (int) $provider['id'];
            $byId[$id] = $provider;
            $enabled = filter_var($provider['settings']['caldav_sync'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $last = null;
            $conflicts = 0;
            if ($enabled) {
                foreach (Caldav_journal::entries($provider) as $entry) {
                    $entries[$id][(int) $entry['appointment_id']] = $entry;
                    if ($entry['state'] === 'conflict') ++$conflicts;
                }
                $stored = json_decode((string) setting('caldav_last_success_' . $id, ''), true);
                if (($stored['source'] ?? '') === Caldav_journal::source($provider['settings'])) {
                    $last = $stored['at'] ?? null;
                }
            }
            $name = trim($provider['first_name'] . ' ' . $provider['last_name']);
            $snapshot = Outlook_calendar_store::displayIntervals($provider, $from, $to);
            foreach ($snapshot['intervals'] as $interval) {
                $outlook[] = [
                    'provider_id' => $id, 'provider_name' => $name,
                    'start_datetime' => $interval['start_datetime'], 'end_datetime' => $interval['end_datetime'],
                ];
            }
            $status[] = ['provider_id' => $id, 'provider_name' => $name, 'timezone' => $provider['timezone'],
                'baikal_enabled' => $enabled, 'baikal_last_success' => $last, 'baikal_conflicts' => $conflicts,
                'outlook_state' => $snapshot['state'], 'outlook_last_success' => $snapshot['last_success']];
        }

        // The input rows have already passed the controller's provider permissions.
        // Never annotate an accidental/out-of-scope record with another provider's data.
        foreach ($response['appointments'] as &$row) {
            $id = (int) $row['id_users_provider'];
            $row['calendar_source'] = 'easyappointments';
            $row['baikal_mirror'] = self::isKnownMirror($row, $entries[$id][(int) $row['id']] ?? null);
        }
        unset($row);
        foreach ($response['unavailabilities'] as &$row) {
            $id = (int) $row['id_users_provider'];
            $provider = $byId[$id] ?? null;
            $entry = $entries[$id][(int) $row['id']] ?? null;
            if (!$provider || !empty($row['id_google_calendar'])) {
                $row['calendar_source'] = 'external_unknown';
            } elseif (Caldav_journal::isInternalBlock($provider, $row, $entry)) {
                $row['calendar_source'] = 'easyappointments';
            } elseif (($entry['ownership'] ?? null) === 'projection' && ($entry['record_kind'] ?? null) === 'projection' &&
                $entry['uid'] === $row['id_caldav_calendar']) {
                $row['calendar_source'] = 'baikal';
            } else {
                // Older and unverified mappings are not editable local blocks.
                $row['calendar_source'] = 'external_unknown';
            }
        }
        unset($row);
        $response['calendar_layers'] = ['providers' => $status, 'outlook_busy' => $outlook];
        return $response;
    }
}
