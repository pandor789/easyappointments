<?php defined('BASEPATH') or exit('No direct script access allowed');

require_once APPPATH . 'libraries/Caldav_journal.php';
require_once APPPATH . 'libraries/Outlook_calendar_store.php';
require_once APPPATH . 'libraries/Calendar_identity.php';
require_once APPPATH . 'libraries/Calendar_privacy.php';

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
        $identities = [];
        foreach ($providers as $provider) {
            $id = (int) $provider['id'];
            $byId[$id] = $provider;
            $identity = Calendar_identity::preferences($provider);
            $identity['outlook_name'] = Outlook_calendar_store::name($provider);
            $identities[$id] = $identity;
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
                    'provider_id' => $id, 'provider_name' => $name, 'source_label' => Calendar_identity::label('outlook', $identity['outlook_name']),
                    'start_datetime' => $interval['start_datetime'], 'end_datetime' => $interval['end_datetime'],
                    'timezone' => $provider['timezone'],
                ];
            }
            $status[] = ['provider_id' => $id, 'provider_name' => $name, 'timezone' => $provider['timezone'],
                'identity' => $identity, 'baikal_enabled' => $enabled, 'baikal_last_success' => $last, 'baikal_conflicts' => $conflicts,
                'outlook_state' => $snapshot['state'], 'outlook_last_success' => $snapshot['last_success']];
        }

        // The input rows have already passed the controller's provider permissions.
        // Never annotate an accidental/out-of-scope record with another provider's data.
        foreach ($response['appointments'] as &$row) {
            $id = (int) $row['id_users_provider'];
            $row['calendar_source'] = 'easyappointments';
            $prefs = $identities[$id] ?? ['ea_name' => 'Easy!Appointments', 'format' => 'service', 'baikal_name' => 'Baïkal'];
            $row['calendar_title'] = Calendar_identity::appointmentTitle($prefs, $row['service'] ?? [], $row['customer'] ?? []);
            $row['calendar_source_label'] = Calendar_identity::label('ea', $prefs['ea_name']);
            $row['baikal_source_label'] = Calendar_identity::label('baikal', $prefs['baikal_name']);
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
            $prefs = $identities[$id] ?? ['ea_name' => 'Easy!Appointments', 'baikal_name' => 'Baïkal'];
            $row['calendar_source_label'] = match ($row['calendar_source']) {
                'easyappointments' => Calendar_identity::label('ea', $prefs['ea_name']),
                'baikal' => Calendar_identity::label('baikal', $prefs['baikal_name']),
                default => 'Externe / non vérifié',
            };
        }
        unset($row);
        $response['unavailabilities'] = Calendar_privacy::maskRows($response['unavailabilities']);
        $response['calendar_layers'] = ['providers' => $status, 'outlook_busy' => $outlook];
        return $response;
    }
}
