<?php defined('BASEPATH') or exit('No direct script access allowed');

/**
 * Single-source CalDAV journal. Local model writes and their outbox records share
 * a DB transaction; a database advisory lock serializes sync and model writes.
 * No credentials or appointment descriptions are stored in the journal.
 */
require_once APPPATH . 'libraries/Appointment_notification_outbox.php';
require_once APPPATH . 'libraries/Outlook_calendar_store.php';

class Caldav_journal
{
    private static int $lockDepth = 0;
    private static int $internalDepth = 0;

    private static function db(): object
    {
        return get_instance()->db;
    }

    public static function lock(): void
    {
        if (self::$lockDepth) {
            self::$lockDepth++;
            return;
        }
        $db = self::db();
        $name = 'ea-caldav-' . substr(hash('sha256', $db->database . ':' . $db->dbprefix), 0, 40);
        $row = $db->query('SELECT GET_LOCK(?, 10) AS acquired', [$name])->row_array();
        if ((int) ($row['acquired'] ?? 0) !== 1) {
            throw new RuntimeException('Calendar synchronization is busy; please retry.');
        }
        self::$lockDepth = 1;
    }

    public static function unlock(): void
    {
        if (self::$lockDepth <= 0 || --self::$lockDepth > 0) {
            return;
        }
        $db = self::db();
        $name = 'ea-caldav-' . substr(hash('sha256', $db->database . ':' . $db->dbprefix), 0, 40);
        $db->query('SELECT RELEASE_LOCK(?)', [$name]);
    }

    public static function withoutCapture(callable $fn): mixed
    {
        self::$internalDepth++;
        try {
            return $fn();
        } finally {
            self::$internalDepth--;
        }
    }

    private static function local(int $id): ?array
    {
        return self::db()->get_where('appointments', ['id' => $id])->row_array() ?: null;
    }

    private static function settings(int $providerId): ?array
    {
        $settings = self::db()->get_where('user_settings', ['id_users' => $providerId])->row_array();
        return filter_var($settings['caldav_sync'] ?? false, FILTER_VALIDATE_BOOLEAN) ? $settings : null;
    }

    public static function source(array $settings): string
    {
        // Password changes do not create a new source. URL/account changes do.
        return hash('sha256', rtrim((string) $settings['caldav_url'], '/') . "\n" . $settings['caldav_username']);
    }

    public static function localHash(array $row): string
    {
        $fields = ['start_datetime', 'end_datetime', 'notes', 'location', 'meeting_link',
            'status', 'is_unavailability', 'id_services', 'id_users_customer', 'id_users_provider'];
        $values = [];
        foreach ($fields as $field) {
            $values[$field] = $field === 'is_unavailability' ? (int) (bool) ($row[$field] ?? false) : (string) ($row[$field] ?? '');
        }
        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    }

    public static function retryDelay(int $attempts): int
    {
        return min(3600, 30 * (2 ** min(7, max(0, $attempts - 1))));
    }

    private static function key(int $providerId, string $source, int $id): array
    {
        return ['provider_id' => $providerId, 'source_key' => $source, 'appointment_id' => $id];
    }

    public static function row(array $provider, int $id): ?array
    {
        return self::db()->get_where('caldav_journal', self::key(
            (int) $provider['id'], self::source($provider['settings']), $id,
        ))->row_array() ?: null;
    }

    private static function write(array $key, array $fields): void
    {
        $db = self::db();
        $fields['updated_at'] = gmdate('Y-m-d H:i:s');
        $exists = $db->get_where('caldav_journal', $key)->row_array();
        $ok = $exists ? $db->update('caldav_journal', $fields, $key) :
            $db->insert('caldav_journal', array_merge($key, $fields));
        if (!$ok) {
            throw new RuntimeException('Could not persist calendar journal.');
        }
    }

    /** Public random installation namespace, persisted in the LAB database and restored with it. */
    public static function instanceId(bool $initialize = false): string
    {
        $key = 'rdv_calendar_instance_v2';
        $value = (string)setting($key,'');
        if ($value === '' && $initialize) {
            self::lock();
            try {
                $value = (string)setting($key,'');
                if ($value === '') {
                    $value = bin2hex(random_bytes(12));
                    setting([$key=>$value]);
                    if (setting($key) !== $value) throw new RuntimeException('Calendar identity unavailable.');
                }
            } finally { self::unlock(); }
        }
        if ($value !== '' && !preg_match('/^[a-f0-9]{24}$/D',$value)) {
            throw new RuntimeException('Invalid calendar identity.');
        }
        return $value;
    }

    /** Never embed contact details, service, date of the meeting or a booking management token. */
    public static function eventUid(int $id, ?string $created = null): string
    {
        $created ??= self::local($id)['create_datetime'] ?? '';
        return self::composeUid(self::instanceId(true),$id,$created);
    }

    public static function composeUid(string $ns, int $id, string $created): string
    {
        $suffix = substr(hash('sha256',implode('|',[$ns,$id,$created])),0,32);
        return 'ea2-'.$ns.'-'.$suffix;
    }

    /** An ID identifies a candidate only. Ownership, source, type and revision are verified separately. */
    public static function identityKind(string $uid, int $id, string $ns): ?string
    {
        if ($ns !== '' && preg_match('/^ea2-'.preg_quote($ns,'/').'-[a-f0-9]{32}$/D',$uid)) return 'instance';
        if ($uid === 'ea-'.md5((string)$id)) return 'legacy';
        return null;
    }

    private static function uid(array $row): string
    {
        return $row['id_caldav_calendar'] ?: self::eventUid((int)$row['id'],$row['create_datetime']??null);
    }

    private static function enqueue(array $local, array $settings, string $action, bool $explicit = false): void
    {
        if (!empty($local['is_unavailability']) || !empty($local['owavi_local_restore'])) {
            return; // Local booking restrictions are never outbound CalDAV objects.
        }
        $uid = self::uid($local);
        if (str_contains($uid, '-RECURRENCE-')) {
            return; // A projected occurrence has no independently writable DAV resource.
        }
        $key = self::key((int) $local['id_users_provider'], self::source($settings), (int) $local['id']);
        $prior = self::db()->get_where('caldav_journal', $key)->row_array();
        $ownership = $prior['ownership'] ?? ($local['id_caldav_calendar'] ? 'legacy' : 'owned');
        if ($ownership !== 'owned') {
            throw new RuntimeException('Imported or unverified calendar events are read-only.');
        }
        // A newly selected slot or cancellation is an explicit decision on the EA record.
        $conflict = ($prior['state'] ?? '') === 'conflict';
        if ($conflict && $explicit && $action === 'save') {
            $action = 'replan';
        }
        $conflict = $conflict && !$explicit;
        self::write($key, [
            'uid' => $prior['uid'] ?? $uid, 'ownership' => $ownership, 'record_kind' => 'appointment',
            'state' => $conflict ? 'conflict' : 'pending',
            'action' => $action,
            'attempts' => 0, 'retry_at' => null,
            'reason' => $conflict ? $prior['reason'] : null,
        ]);
    }

    /**
     * Models call this around their actual insert/update/delete; no network call
     * is made inside this transaction. $write returns the saved record ID (or null for delete).
     */
    public static function localWrite(?int $id, ?int $providerId, callable $write): mixed
    {
        if (self::$internalDepth || !self::db()->table_exists('caldav_journal')) {
            return $write();
        }

        self::lock();
        $db = self::db();
        $began = false;
        try {
            if (!$db->trans_begin()) {
                throw new RuntimeException('Could not begin calendar transaction.');
            }
            $began = true;
            $before = $id ? self::local($id) : null;
            if ($before) {
                $oldSettings = self::settings((int) $before['id_users_provider']);
                if ($oldSettings) {
                    $old = self::row(['id' => $before['id_users_provider'], 'settings' => $oldSettings], (int) $before['id']);
                    if (($before['id_caldav_calendar'] || $old) && ($old['ownership'] ?? 'legacy') !== 'owned') {
                        throw new RuntimeException('Imported or unverified calendar events are read-only.');
                    }
                }
            }
            $result = $write();
            $after = $result ? self::local((int) $result) : ($id ? self::local($id) : null);

            // Enforce Outlook for every new or moved customer appointment,
            // including API/model callers that bypass the public booking UI.
            if ($after && empty($after['is_unavailability']) &&
                (!$before || $before['id_users_provider'] != $after['id_users_provider'] ||
                    $before['start_datetime'] !== $after['start_datetime'] ||
                    $before['end_datetime'] !== $after['end_datetime']) &&
                Outlook_calendar_store::blocksRecord($after)) {
                throw new RuntimeException('Outlook availability is occupied or not verified.');
            }

            // When moving between providers, the old resource is deleted only
            // after the local provider change commits; the new source gets a fresh mapping.
            if ($before && (!$after || $before['id_users_provider'] != $after['id_users_provider'])) {
                $oldSettings = self::settings((int) $before['id_users_provider']);
                if ($oldSettings) {
                    self::enqueue($before, $oldSettings, 'delete', true);
                }
                if ($after) {
                    if (!$db->update('appointments', ['id_caldav_calendar' => null], ['id' => $after['id']])) {
                        throw new RuntimeException('Could not clear previous calendar mapping.');
                    }
                    $after['id_caldav_calendar'] = null;
                }
            }

            if ($after && (!$before || self::localHash($before) !== self::localHash($after))) {
                $newSettings = self::settings((int) $after['id_users_provider']);
                if ($newSettings) {
                    self::enqueue($after, $newSettings, 'save', $before && (
                        $before['start_datetime'] !== $after['start_datetime'] ||
                        $before['end_datetime'] !== $after['end_datetime']));
                }
            }

            Appointment_notification_outbox::capture($before, $after);
            if (!$db->trans_status() || !$db->trans_commit()) {
                throw new RuntimeException('Could not commit calendar transaction.');
            }
            $began = false;
            return $result;
        } catch (Throwable $e) {
            if ($began) {
                $db->trans_rollback();
            }
            throw $e;
        } finally {
            self::unlock();
        }
    }

    public static function queue(array $provider, array $local): void
    {
        self::enqueue($local, $provider['settings'], 'save');
    }

    /** Unmapped local blocks are not imported events; historical provenance wins. */
    public static function isInternalBlock(array $provider, array $local, ?array $current): bool
    {
        if (empty($local['is_unavailability'])) {
            return false;
        }
        if ($current) {
            return ($current['record_kind'] ?? '') === 'internal' || $current['ownership'] === 'owned';
        }
        if (!empty($local['id_caldav_calendar'])) {
            return false;
        }
        $history = self::db()->get_where('caldav_journal', ['appointment_id' => (int) $local['id']])->result_array();
        foreach ($history as $state) {
            if (($state['record_kind'] ?? '') !== 'internal') {
                return false;
            }
        }
        return true;
    }

    /** Inbound deletion is part of sync. The current source and journal, not a legacy switch, prove identity. */
    public static function applyConfirmedRemovals(array $provider, array $report, string $from, string $to): int
    {
        $app = get_instance();
        $active = [];
        foreach ($report as $event) {
            if ($event['status'] !== 'CANCELLED') $active[$event['id']] = true;
        }
        // Run before outgoing changes. In particular a queued replan must not recreate a removed UID.
        $rows = self::db()->select('j.*')->from('caldav_journal j')
            ->join('appointments a','a.id=j.appointment_id AND a.id_users_provider=j.provider_id')
            ->where('j.provider_id',$provider['id'])->where('j.source_key',self::source($provider['settings']))
            ->where('j.record_kind','appointment')->where('j.ownership','owned')
            ->where('a.is_unavailability',0)->where_in('j.state',['clean','conflict','pending'])
            ->where('j.remote_etag IS NOT NULL',null,false)
            ->group_start()->where('j.state !=','clean')
                ->or_group_start()->where('a.start_datetime <',$to)->where('a.end_datetime >',$from)->group_end()
            ->group_end()->get()->result_array();
        $count = 0;
        foreach ($rows as $state) {
            if (isset($active[$state['uid']])) continue;
            $local = self::local((int)$state['appointment_id']);
            if (!$local || !self::cancellationCandidate($provider,$local,$state,null)) continue;
            // Conflicts can outlive the rolling sync window. Validate the original interval as well.
            if ($local['end_datetime'] <= $from || $local['start_datetime'] >= $to) {
                $slot = $app->caldav_sync->get_sync_events($provider,$local['start_datetime'],$local['end_datetime']);
                foreach ($slot as $event) {
                    if ($event['id'] === $state['uid'] && $event['status'] !== 'CANCELLED') continue 2;
                }
            }
            $revision = $app->caldav_sync->get_event_revision($provider,$state['uid']);
            if ($revision !== null && $revision['event']['status'] !== 'CANCELLED') continue;
            if (self::cancellationCandidate($provider,$local,$state,$revision) &&
                self::observeRemoteCancellation($provider,$local,$state,$revision)) ++$count;
        }
        return $count;
    }

    /** Strong EA2 identity survives a concurrent local edit. Legacy IDs also require the original local revision. */
    public static function cancellationCandidate(array $provider, array $local, ?array $state, ?array $revision): bool
    {
        if (!$state || empty($provider['settings']['caldav_sync']) || !empty($provider['settings']['google_sync']) ||
            !empty($local['is_unavailability']) ||
            !empty($local['owavi_local_restore']) || !empty($local['id_google_calendar']) ||
            empty($local['id_users_customer']) || empty($local['id_services']) ||
            (int)$local['id_users_provider'] !== (int)$provider['id'] ||
            (int)$state['provider_id'] !== (int)$provider['id'] ||
            (int)$state['appointment_id'] !== (int)$local['id'] ||
            $state['source_key'] !== self::source($provider['settings']) || $state['ownership'] !== 'owned' ||
            $state['record_kind'] !== 'appointment' || empty($state['remote_etag']) || empty($state['local_hash']) ||
            $state['uid'] !== ($local['id_caldav_calendar'] ?? '') ||
            !in_array($state['state'],['clean','pending','conflict'],true) ||
            !in_array($state['action'],[null,'review','save','replan'],true) ||
            in_array($state['reason'],['calendar_source_changed','detached_mapping_unverified','remote_recurring_appointment'],true)) return false;
        $uid = $state['uid'];
        $id = (int)$local['id'];
        $ns = self::instanceId();
        $kind = self::identityKind($uid,$id,$ns);
        if ($kind === 'legacy' && !hash_equals($state['local_hash'],self::localHash($local))) return false;
        if (!$kind || ($kind === 'instance' && $uid !== self::composeUid($ns,$id,$local['create_datetime'] ?? ''))) return false;
        if ($revision !== null && (($revision['event']['status'] ?? '') !== 'CANCELLED' ||
            ($revision['event']['id'] ?? '') !== $uid || !empty($revision['recurring']) ||
            (!empty($revision['instance']) && $revision['instance'] !== $ns))) return false;
        return !self::db()->where('source_key',$state['source_key'])->where('uid',$uid)->where('id !=',$state['id'])
                ->count_all_results('caldav_journal') &&
            !self::db()->where('id_users_provider',$provider['id'])->where('id_caldav_calendar',$uid)->where('id !=',$id)
                ->count_all_results('appointments');
    }

    /** Never infer deletion from a time-range miss alone. Check the UID twice, then lock the exact local version. */
    public static function observeRemoteCancellation(array $provider, array $local, array $state, ?array $revision): bool
    {
        $latest = get_instance()->caldav_sync->get_event_revision($provider,$state['uid']);
        if (($revision === null) !== ($latest === null) || ($revision['etag'] ?? null) !== ($latest['etag'] ?? null) ||
            !self::cancellationCandidate($provider,$local,$state,$latest)) return false;
        self::atomicRemote(function () use ($provider,$local,$state,$latest) {
            $id = (int)$local['id'];
            $db = self::db();
            $fresh = $db->query('SELECT * FROM '.$db->dbprefix('appointments').' WHERE id=? FOR UPDATE',[$id])->row_array();
            $journal = self::row($provider,$id);
            if (!$fresh || !$journal || !hash_equals(self::localHash($local),self::localHash($fresh)) ||
                $journal['uid'] !== $state['uid'] || $journal['id'] != $state['id'] || $journal['remote_etag'] !== $state['remote_etag'] ||
                !self::cancellationCandidate($provider,$fresh,$journal,$latest)) {
                throw new RuntimeException('Booking changed during remote cancellation.');
            }
            require_once APPPATH . 'libraries/Cancellation_history.php';
            Cancellation_history::record($provider,$fresh,$latest === null ? 'missing' : 'cancelled');
            get_instance()->appointments_model->delete($id);
            if (self::local($id)) throw new RuntimeException('Cancellation failed.');
            self::write(['id'=>$state['id']], [
                'state'=>'deleted','action'=>null,'attempts'=>0,'retry_at'=>null,
                'reason'=>'remote_cancel_confirmed','remote_start'=>$fresh['start_datetime'],'remote_end'=>$fresh['end_datetime'],
                'remote_etag'=>$latest['etag'] ?? $state['remote_etag'],
            ]);
        });
        return true;
    }

    public static function heldRecords(array $provider): array
    {
        return array_values(array_filter(self::entries($provider), fn($row) => $row['state'] === 'held'));
    }

    public static function ack(array $provider, array $local, ?string $etag, ?string $ownership = null): void
    {
        if (!$etag) {
            throw new RuntimeException('Remote calendar revision is missing an ETag.');
        }
        $prior = self::row($provider, (int) $local['id']);
        self::write(self::key((int) $provider['id'], self::source($provider['settings']), (int) $local['id']), [
            'ownership' => $ownership ?? $prior['ownership'] ?? 'legacy',
            'record_kind' => empty($local['is_unavailability']) ? 'appointment' : 'projection',
            'remote_start' => null, 'remote_end' => null,
            'uid' => self::uid($local), 'local_hash' => self::localHash($local), 'remote_etag' => $etag,
            'state' => 'clean', 'action' => null, 'attempts' => 0, 'retry_at' => null, 'reason' => null,
        ]);
    }

    public static function review(array $provider, array $local, string $reason, ?array $remote = null): void
    {
        $prior = self::row($provider, (int) $local['id']);
        self::write(self::key((int) $provider['id'], self::source($provider['settings']), (int) $local['id']), [
            'uid' => $prior['uid'] ?? self::uid($local), 'state' => 'conflict',
            'remote_start' => $remote['start_datetime'] ?? $local['start_datetime'],
            'remote_end' => $remote['end_datetime'] ?? $local['end_datetime'],
            'action' => $prior['action'] ?? 'review', 'reason' => $reason, 'retry_at' => null,
        ]);
    }

    public static function entries(array $provider): array
    {
        return self::db()->get_where('caldav_journal', [
            'provider_id' => $provider['id'], 'source_key' => self::source($provider['settings']),
        ])->result_array();
    }

    public static function forget(array $provider, int $id): void
    {
        if (!self::db()->delete('caldav_journal', self::key((int) $provider['id'], self::source($provider['settings']), $id))) {
            throw new RuntimeException('Could not remove obsolete calendar projection state.');
        }
    }

    /** A past source still owns provenance even when an older disconnect erased the local UID. */
    public static function hasForeignHistory(array $provider, array $local): bool
    {
        return self::db()->where('source_key !=', self::source($provider['settings']))
            ->where('appointment_id', (int) $local['id'])
            ->count_all_results('caldav_journal') > 0;
    }

    /**
     * An unchanged busy projection from a different historical source is not
     * a local appointment. Remove only that derived local row and its confirmed
     * projection journal, after the new source's report has succeeded.
     * The old remote calendar is never contacted or modified.
     */
    public static function retireForeignProjection(array $provider, array $local): bool
    {
        if (!$local['is_unavailability'] || (int) $local['id_users_provider'] !== (int) $provider['id']) {
            return false;
        }
        $db = self::db();
        $rows = $db->get_where('caldav_journal', ['appointment_id' => (int) $local['id']])->result_array();
        if (!$rows) {
            return false;
        }
        foreach ($rows as $row) {
            if ($row['source_key'] === self::source($provider['settings']) ||
                (int) $row['provider_id'] !== (int) $provider['id'] ||
                $row['ownership'] !== 'projection' || $row['state'] !== 'clean' ||
                empty($row['local_hash']) || !hash_equals($row['local_hash'], self::localHash($local)) ||
                (!empty($local['id_caldav_calendar']) && $local['id_caldav_calendar'] !== $row['uid'])) {
                return false; // Any ambiguity, business provenance or local change is retained.
            }
        }
        self::atomicRemote(function () use ($db, $provider, $local, $rows) {
            if (!$db->delete('appointments', ['id' => (int) $local['id'],
                'id_users_provider' => (int) $provider['id'], 'is_unavailability' => true])) {
                throw new RuntimeException('Could not retire a previous calendar projection.');
            }
            foreach ($rows as $row) {
                if (!$db->delete('caldav_journal', ['id' => $row['id'], 'ownership' => 'projection', 'state' => 'clean'])) {
                    throw new RuntimeException('Could not retire previous projection state.');
                }
            }
        });
        return true;
    }

    /**
     * Recover a UID cleared by the old disconnect implementation. The journal
     * is scoped to the current provider and authenticated calendar source;
     * this updates only the local link and never performs a DAV write.
     */
    public static function restoreDetachedMapping(array $provider, array $local, array $state): ?array
    {
        if (!empty($local['id_caldav_calendar']) ||
            (int) $local['id_users_provider'] !== (int) $provider['id'] ||
            (int) $state['provider_id'] !== (int) $provider['id'] ||
            (int) $state['appointment_id'] !== (int) $local['id'] ||
            $state['source_key'] !== self::source($provider['settings']) ||
            $state['state'] === 'deleted' || empty($state['uid']) || empty($state['remote_etag']) ||
            in_array($state['reason'] ?? '', ['calendar_source_changed', 'detached_mapping_unverified'], true) ||
            !in_array($state['ownership'], ['owned', 'legacy', 'projection'], true) ||
            ($state['ownership'] === 'projection' && (!$local['is_unavailability'] ||
                empty($state['local_hash']) || !hash_equals($state['local_hash'], self::localHash($local))))) {
            return null;
        }

        // Two local records must not claim the same remote resource.
        $db = self::db();
        if ($db->where('id_users_provider', (int) $provider['id'])
            ->where('id_caldav_calendar', $state['uid'])->where('id !=', (int) $local['id'])
            ->count_all_results('appointments')) {
            return null;
        }

        self::atomicRemote(function () use ($db, $provider, $local, $state) {
            $ok = $db->where('id', (int) $local['id'])
                ->where('id_users_provider', (int) $provider['id'])
                ->where("(id_caldav_calendar IS NULL OR id_caldav_calendar = '')", null, false)
                ->update('appointments', ['id_caldav_calendar' => $state['uid']]);
            if (!$ok || $db->affected_rows() !== 1) {
                throw new RuntimeException('Calendar mapping changed; retry synchronization.');
            }
        });
        $local['id_caldav_calendar'] = $state['uid'];
        return $local;
    }

    /**
     * Disconnect without publishing anything remotely. Remove only verified,
     * unchanged imported busy projections (and generated recurrence projections)
     * from this provider. Preserve business records, local blocks and source
     * provenance; never clear every UID as the old implementation did.
     * Caller holds the lock and wraps the operation and settings in a transaction.
     */
    public static function detachProjections(array $provider): void
    {
        $db = self::db();
        $providerId = (int) $provider['id'];
        foreach (self::entries($provider) as $state) {
            if ($state['ownership'] !== 'projection' || $state['state'] !== 'clean') {
                continue;
            }
            $id = (int) $state['appointment_id'];
            $local = self::local($id);
            if (!$local) {
                self::forget($provider, $id);
                continue;
            }
            if ((int) $local['id_users_provider'] !== $providerId || !$local['is_unavailability'] ||
                (!empty($local['id_caldav_calendar']) && $local['id_caldav_calendar'] !== $state['uid']) ||
                empty($state['local_hash']) || !hash_equals($state['local_hash'], self::localHash($local))) {
                continue; // Ambiguous or locally changed data is not automatically deleted.
            }
            if (!$db->delete('appointments', ['id' => $id, 'id_users_provider' => $providerId, 'is_unavailability' => true])) {
                throw new RuntimeException('Could not detach imported calendar projection.');
            }
            self::forget($provider, $id);
        }

        // Synthetic recurrence occurrence identifiers are not writable resources.
        if (!$db->where('id_users_provider', $providerId)->where('is_unavailability', true)
            ->like('id_caldav_calendar', '-RECURRENCE-')->delete('appointments')) {
            throw new RuntimeException('Could not detach recurring calendar projections.');
        }

        // Keep provenance for mapped records that predate the journal.
        $mapped = $db->where('id_users_provider', $providerId)
            ->where('id_caldav_calendar IS NOT NULL', null, false)
            ->where('id_caldav_calendar !=', '')->get('appointments')->result_array();
        foreach ($mapped as $local) {
            if (!self::row($provider, (int) $local['id'])) {
                self::write(self::key($providerId, self::source($provider['settings']), (int) $local['id']), [
                    'uid' => $local['id_caldav_calendar'], 'ownership' => 'legacy',
                    'record_kind' => $local['is_unavailability'] ? 'projection' : 'appointment',
                    'state' => 'clean', 'action' => null, 'local_hash' => null, 'remote_etag' => null,
                ]);
            }
        }
    }

    public static function foreignMapping(array $provider, array $local): bool
    {
        $rows = self::db()->get_where('caldav_journal', ['appointment_id' => $local['id']])->result_array();
        foreach ($rows as $row) {
            if ($row['source_key'] !== self::source($provider['settings']) &&
                $row['uid'] === $local['id_caldav_calendar']) {
                return true;
            }
        }
        return false;
    }

    public static function blocksImport(array $provider, string $uid): bool
    {
        foreach (self::entries($provider) as $row) {
            if ($row['uid'] !== $uid) {
                continue;
            }
            if ($row['state'] === 'deleted') {
                // A resource reappearing after a confirmed deletion needs explicit review.
                self::write(['id' => $row['id']], ['state' => 'conflict', 'action' => 'delete', 'reason' => 'deleted_resource_reappeared']);
                return true;
            }
            if (in_array($row['state'], ['pending', 'conflict'], true)) {
                return true;
            }
        }
        return false;
    }

    public static function ackImport(array $provider, array $local, array $reported): void
    {
        if (str_contains($reported['id'], '-RECURRENCE-')) {
            return;
        }
        $revision = get_instance()->caldav_sync->get_event_revision($provider, $reported['id']);
        if (!$revision || $revision['event'] !== $reported) {
            throw new RuntimeException('Remote event changed while importing; retry the complete report.');
        }
        self::ack($provider, $local, $revision['etag'], 'projection');
    }

    public static function assertNoUnsettled(array $provider): void
    {
        if (empty($provider['settings']['caldav_sync'])) {
            return;
        }
        foreach (self::entries($provider) as $row) {
            if (in_array($row['state'], ['pending', 'conflict'], true)) {
                throw new RuntimeException('Resolve pending CalDAV operations before disconnecting the source.');
            }
        }
    }

    public static function hasUnsettled(array $provider): bool
    {
        if (empty($provider['settings']['caldav_sync']) || !self::db()->table_exists('caldav_journal')) {
            return false;
        }
        foreach (self::entries($provider) as $row) {
            if ($row['state'] === 'pending' || ($row['state'] === 'conflict' &&
                !self::scoped($row))) {
                return true; // Transport failure/unknown interval: fail closed.
            }
        }
        return false;
    }

    private static function scoped(array $row): bool
    {
        return !empty($row['remote_start']) && !empty($row['remote_end']) &&
            in_array($row['reason'], ['remote_time_conflict', 'external_overlap', 'remote_cancelled_or_missing', 'remote_cancel_pending_missing', 'remote_cancel_pending_status', 'remote_cancel_batch_review'], true);
    }

    public static function busyIntervals(array $provider): array
    {
        if (empty($provider['settings']['caldav_sync']) || !self::db()->table_exists('caldav_journal')) {
            return [];
        }
        $busy = [];
        foreach (self::entries($provider) as $row) {
            if ($row['state'] === 'conflict' && self::scoped($row)) {
                $busy[] = ['start_datetime' => $row['remote_start'], 'end_datetime' => $row['remote_end']];
            }
        }
        return $busy;
    }

    public static function assertOwned(array $provider, string $uid, ?int $id = null): void
    {
        foreach (self::entries($provider) as $row) {
            if ($row['uid'] === $uid && $row['ownership'] === 'owned' &&
                ($row['record_kind'] ?? '') === 'appointment' && $row['state'] !== 'held' &&
                ($id === null || (int) $row['appointment_id'] === $id)) {
                return;
            }
        }
        throw new RuntimeException('CalDAV resource is not owned by Easy!Appointments.');
    }

    /** Inspect actual DAV occupancy, not just yesterday's local projection. */
    public static function remoteOverlap(array $provider, array $local, ?string $ownUid = null): bool
    {
        if (empty($provider['settings']['caldav_sync'])) {
            return false;
        }
        $CI = get_instance();
        $CI->load->library('caldav_sync');
        $events = $CI->caldav_sync->get_sync_events($provider, $local['start_datetime'], $local['end_datetime']);
        foreach ($events as $event) {
            if ($event['id'] === $ownUid || $event['status'] === 'CANCELLED' ||
                strcasecmp($event['transparency'] ?? 'OPAQUE', 'TRANSPARENT') === 0) {
                continue;
            }
            if ($event['start_datetime'] < $local['end_datetime'] &&
                $event['end_datetime'] > $local['start_datetime'] &&
                $event['start_datetime'] < $event['end_datetime']) {
                return true;
            }
        }
        return false;
    }

    public static function blocksBooking(array $provider, array $local): bool
    {
        if (Outlook_calendar_store::blocksBooking($provider, $local)) {
            return true;
        }
        if (empty($provider['settings']['caldav_sync'])) {
            return false;
        }
        $state = !empty($local['id']) ? self::row($provider, (int) $local['id']) : null;
        return self::remoteOverlap($provider, $local, ($state['ownership'] ?? '') === 'owned' ? $state['uid'] : null);
    }

    /**
     * Explicit operator resolution. Re-read the selected remote resource and use
     * that ETag as the conditional baseline, never a previously displayed ETag.
     */
    public static function resolve(array $provider, int $id, string $choice): void
    {
        if (!in_array($choice, ['local', 'remote'], true)) {
            throw new InvalidArgumentException('Choose local or remote.');
        }
        self::lock();
        try {
            $CI = get_instance();
            $CI->load->library('caldav_sync');
            $CI->load->model('appointments_model');
            $CI->load->model('unavailabilities_model');
            $state = self::row($provider, $id);
            if (!$state || $state['state'] !== 'conflict') {
                throw new RuntimeException('No unresolved conflict for this source and record.');
            }
            self::assertOwned($provider, $state['uid'], $id);
            $remote = $CI->caldav_sync->get_event_revision($provider, $state['uid']);
            $local = self::local($id);
            if ($local && (int) $local['id_users_provider'] !== (int) $provider['id']) {
                $local = null;
            }
            self::assertOwned($provider, $state['uid'], $id);
            if ($choice === 'local') {
                if ($local && self::remoteOverlap($provider, $local, $state['uid'])) {
                    throw new RuntimeException('Choose a new free slot; the external event is read-only.');
                }
                // Local deletion is intentional only if a tombstone exists.
                if (!$local && !in_array($state['action'], ['delete', 'bulk_delete', null], true)) {
                    throw new RuntimeException('Missing local record without a deletion intent.');
                }
                if ($local && (!$remote || $remote['event']['status']==='CANCELLED')) {
                    throw new RuntimeException('Run inbound synchronization before restoring from deletion history.');
                }
                if ($local && $remote) {
                    self::db()->update('appointments', ['id_caldav_calendar' => $state['uid']], ['id' => $id]);
                }
                self::write(['id' => $state['id']], [
                    'state' => 'pending', 'action' => $local ? 'save' : 'delete',
                    'remote_etag' => $remote['etag'] ?? null,
                    'attempts' => 0, 'retry_at' => null, 'reason' => null,
                ]);
                self::flush($provider, $id);
                return;
            }

            // Accepting remote does not silently cancel a customer appointment.
            if (!$local) {
                self::forget($provider, $id); // A later import can expose the remote busy event.
                return;
            }
            $event = $remote['event'] ?? null;
            if (!$event || $event['status'] === 'CANCELLED' || str_contains($event['id'], '-RECURRENCE-')) {
                throw new RuntimeException('Cancel or edit the local record explicitly before resolving this conflict.');
            }
            if (!$local['is_unavailability'] && (self::remoteOverlap($provider, $event, $state['uid']) ||
                (($local['start_datetime'] !== $event['start_datetime'] || $local['end_datetime'] !== $event['end_datetime']) &&
                    Outlook_calendar_store::blocksBooking($provider, $event)) ||
                $CI->appointments_model->has_provider_conflict(
                    (int) $provider['id'], $event['start_datetime'], $event['end_datetime'], $id,
                ))) {
                self::review($provider, $local, 'remote_time_conflict', $event);
                return;
            }
            $model = $local['is_unavailability'] ? $CI->unavailabilities_model : $CI->appointments_model;
            $beforeMove = $local;
            $local['start_datetime'] = $event['start_datetime'];
            $local['end_datetime'] = $event['end_datetime'];
            $local['id_caldav_calendar'] = $state['uid'];
            if ($local['is_unavailability']) {
                $local['notes'] = '';
                $local['location'] = '';
            }
            self::atomicRemote(function () use ($model, $local, $provider, $remote, $beforeMove) {
                $model->save($local);
                self::ack($provider, $local, $remote['etag']);
                if (!$local['is_unavailability']) {
                    if ($beforeMove['start_datetime']!==$local['start_datetime'] || $beforeMove['end_datetime']!==$local['end_datetime']) {
                        Move_history::record($provider,$beforeMove,$local);
                    } else {
                        Appointment_notification_outbox::enqueue($local,'save',true);
                    }
                }
            });
        } finally {
            self::unlock();
        }
    }

    /** Recover safe same-record conflicts automatically, never by rewriting an external event. */
    public static function reconcileConflict(array $provider, array $local, array $state): bool
    {
        if ($state['ownership'] !== 'owned' || ($state['record_kind'] ?? '') !== 'appointment' ||
            !in_array($state['action'], ['save', 'replan'], true)) {
            return false;
        }
        if ($state['reason'] === 'external_overlap') {
            if (self::remoteOverlap($provider, $local, $state['uid'])) {
                return true; // Real collision stays visible; never displace a confirmed booking.
            }
            self::write(['id' => $state['id']], ['state' => 'pending', 'retry_at' => null, 'reason' => null]);
            self::flush($provider, (int) $local['id'], false);
            return true;
        }
        if (!$state['remote_etag']) {
            return false; // No common revision: do not infer ownership of an existing resource.
        }
        $revision = get_instance()->caldav_sync->get_event_revision($provider, $state['uid']);
        if (!$revision || $revision['event']['status'] === 'CANCELLED') {
            self::review($provider, $local, 'remote_cancelled_or_missing', $revision['event'] ?? null);
            return true;
        }
        if (str_contains($revision['event']['id'], '-RECURRENCE-')) {
            return false;
        }
        self::resolve($provider, (int) $local['id'], 'remote');
        return true;
    }

    public static function atomicRemote(callable $fn): void
    {
        $db = self::db();
        if (!$db->trans_begin()) {
            throw new RuntimeException('Could not begin remote reconciliation transaction.');
        }
        try {
            self::withoutCapture($fn);
            if (!$db->trans_status() || !$db->trans_commit()) {
                throw new RuntimeException('Could not commit remote reconciliation.');
            }
        } catch (Throwable $e) {
            $db->trans_rollback();
            throw $e;
        }
    }

    private static function fail(array $row, string $reason, bool $conflict): void
    {
        $attempts = (int) $row['attempts'] + 1;
        self::write(['id' => $row['id']], [
            'state' => $conflict ? 'conflict' : 'pending', 'reason' => $reason,
            'attempts' => $attempts,
            'retry_at' => $conflict ? null : gmdate('Y-m-d H:i:s', time() + self::retryDelay($attempts)),
        ]);
    }

    public static function deferDue(array $provider): void
    {
        foreach (self::entries($provider) as $row) {
            if (self::due($row)) {
                self::fail($row, 'connection_unavailable', false);
            }
        }
    }

    private static function due(array $row): bool
    {
        return $row['state'] === 'pending' && (!$row['retry_at'] || $row['retry_at'] <= gmdate('Y-m-d H:i:s'));
    }

    private static function completeDelete(array $row): void
    {
        self::write(['id' => $row['id']], [
            'state' => 'deleted', 'action' => null, 'attempts' => 0, 'retry_at' => null, 'reason' => null,
        ]);
    }

    /**
     * Process due outbox operations, including tombstones outside the sync window.
     * Each operation uses the ETag of the last common revision, not a freshly
     * observed revision. A stale local intent cannot overwrite a remote edit.
     */
    public static function flush(array $provider, ?int $onlyId = null, bool $verifyConnection = true): void
    {
        self::lock();
        try {
            $CI = get_instance();
            $CI->load->library('caldav_sync');
            $CI->load->model('appointments_model');
            $CI->load->model('unavailabilities_model');
            $CI->load->model('services_model');
            $CI->load->model('customers_model');

            $stored = self::settings((int) $provider['id']);
            if (!$stored || self::source($stored) !== self::source($provider['settings'])) {
                throw new RuntimeException('Calendar source changed; pending operations were preserved.');
            }
            $rows = array_filter(self::entries($provider), fn($r) => self::due($r) &&
                ($onlyId === null || (int) $r['appointment_id'] === $onlyId));
            if (!$rows) {
                return;
            }

            if ($verifyConnection) {
                try {
                    $CI->caldav_sync->test_connection($stored['caldav_url'], $stored['caldav_username'], $stored['caldav_password']);
                } catch (Throwable $e) {
                    foreach ($rows as $row) {
                        self::fail($row, 'connection_unavailable', false);
                    }
                    return;
                }
            }
            foreach ($rows as $row) {
                try {
                    self::deliver($provider, $row);
                } catch (Caldav_revision_conflict $e) {
                    self::fail($row, 'remote_revision_changed', true);
                } catch (\GuzzleHttp\Exception\RequestException $e) {
                    self::fail($row, $e->hasResponse() && $e->getResponse()->getStatusCode() === 412 ?
                        'remote_revision_changed' : 'remote_request_failed',
                        $e->hasResponse() && $e->getResponse()->getStatusCode() === 412);
                } catch (Throwable $e) {
                    self::fail($row, 'operation_failed', false);
                    log_message('error', 'CalDAV outbox operation failed for record ' . $row['appointment_id'] . ': ' . get_class($e));
                }
            }
        } finally {
            self::unlock();
        }
    }

    private static function deliver(array $provider, array $row): void
    {
        $CI = get_instance();
        $local = self::local((int) $row['appointment_id']);
        if (($row['record_kind'] ?? '') !== 'appointment' || ($local && !empty($local['is_unavailability']))) {
            self::write(['id' => $row['id']], ['state' => 'held', 'retry_at' => null, 'reason' => 'non_appointment_export_blocked']);
            return; // Final transport boundary: no remote request for this record.
        }
        self::assertOwned($provider, $row['uid'], (int) $row['appointment_id']);
        if ($row['action']==='bulk_delete') {
            $id=(int)$row['appointment_id'];
            if ($local || !self::identityKind($row['uid'],$id,self::instanceId()) ||
                self::db()->where('source_key',$row['source_key'])->where('uid',$row['uid'])
                    ->where('appointment_id !=',$id)->count_all_results('caldav_journal') ||
                self::db()->where('id_users_provider',$provider['id'])->where('id_caldav_calendar',$row['uid'])
                    ->count_all_results('appointments')) {
                throw new Caldav_revision_conflict('Bulk mirror ownership is ambiguous.');
            }
        }
        $remote = $CI->caldav_sync->get_event_revision($provider, $row['uid']);

        if (in_array($row['action'],['delete','bulk_delete'],true)) {
            if ($remote === null) {
                self::completeDelete($row);
                return;
            }
            if (!$row['remote_etag']) {
                throw new Caldav_revision_conflict('Cannot delete an unverified remote revision.');
            }
            // A whole-agenda preview never authorizes removing a newer revision.
            if ($row['action'] === 'bulk_delete' && ($remote['etag'] !== $row['remote_etag'] ||
                $remote['recurring'] || $remote['event']['id'] !== $row['uid'] ||
                ($remote['instance'] !== '' && $remote['instance'] !== self::instanceId()))) {
                throw new Caldav_revision_conflict('Baikal copy changed after preview.');
            }
            // Customer/admin explicitly cancelled an owned mirror. No external event is modified.
            $CI->caldav_sync->delete_event($provider, $row['uid'], $remote['etag']);
            self::completeDelete($row);
            return;
        }

        if (!$local || (int) $local['id_users_provider'] !== (int) $provider['id']) {
            throw new Caldav_revision_conflict('Local record is no longer owned by this calendar.');
        }

        if (!$local['is_unavailability'] && self::remoteOverlap($provider, $local, $row['uid'])) {
            self::review($provider, $local, 'external_overlap', $remote['event'] ?? $local);
            return;
        }
        $mapped = $local['id_caldav_calendar'];
        if ($row['remote_etag'] && (!$remote || $remote['event']['status'] === 'CANCELLED')) {
            // Leave the booking untouched until a complete inbound sync confirms deletion, even on a direct flush.
            self::write(['id'=>$row['id']],['state'=>'pending','reason'=>'awaiting_inbound_check','retry_at'=>null]);
            return;
        }
        if ($row['action'] === 'replan' && $row['remote_etag']) {
            $row['remote_etag'] = $remote['etag'];
        }
        if ($row['remote_etag'] !== null) {
            if (!$remote || $remote['etag'] !== $row['remote_etag']) {
                throw new Caldav_revision_conflict('Remote changed since the common revision.');
            }
            $local['id_caldav_calendar'] = $row['uid'];
        } elseif ($mapped || self::foreignMapping($provider, $local)) {
            // Existing mappings predating this migration have no trusted remote baseline.
            throw new Caldav_revision_conflict('Existing mapping has no verified common revision.');
        } else {
            // Conditional create can safely recover an identical create whose response was lost.
            $local['id_caldav_calendar'] = null;
        }

        $model = $CI->appointments_model;
        $uid = $CI->caldav_sync->save_appointment($local,
            $CI->services_model->find((int) $local['id_services']), $provider,
            $CI->customers_model->find((int) $local['id_users_customer']), $row['remote_etag']);
        $writtenEtag = $CI->caldav_sync->last_write_etag();
        $desiredProjection = $CI->caldav_sync->last_write_projection();
        $revision = $CI->caldav_sync->get_event_revision($provider, $uid);
        // RFC 4791 permits a server that transformed the representation to omit
        // the PUT-response ETag. A read-back must still prove the entire synchronized
        // event projection is identical, and any supplied write ETag must match.
        if (!$revision || !$desiredProjection || $revision['event'] !== $desiredProjection ||
            ($writtenEtag !== null && $revision['etag'] !== $writtenEtag)) {
            throw new Caldav_revision_conflict('Remote revision after write does not match local intent.');
        }

        $local['id_caldav_calendar'] = $uid;
        $db = self::db();
        if (!$db->trans_begin()) {
            throw new RuntimeException('Could not begin journal acknowledgement.');
        }
        try {
            self::withoutCapture(fn() => $model->save($local));
            self::ack($provider, $local, $revision['etag']);
            if (!$db->trans_status() || !$db->trans_commit()) {
                throw new RuntimeException('Could not commit calendar acknowledgement.');
            }
        } catch (Throwable $e) {
            $db->trans_rollback();
            throw $e;
        }
    }
}
