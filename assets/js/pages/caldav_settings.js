/* ----------------------------------------------------------------------------
 * Easy!Appointments - Online Appointment Scheduler
 *
 * @package     EasyAppointments
 * @author      A.Tselegidis <alextselegidis@gmail.com>
 * @copyright   Copyright (c) Alex Tselegidis
 * @license     https://opensource.org/licenses/GPL-3.0 - GPLv3
 * @link        https://easyappointments.org
 * @since       v1.6.0
 * ---------------------------------------------------------------------------- */

/**
 * CalDAV settings page.
 *
 * This module implements the functionality of the CalDAV settings page.
 */
App.Pages.CaldavSettings = (function () {
    const fr = vars('language') === 'french';
    const t = (french, english) => fr ? french : english;
    const $provider = $('#baikal-provider');
    const $form = $('#baikal-connection-form');
    const $url = $('#baikal-url');
    const $username = $('#baikal-username');
    const $password = $('#baikal-password');
    const $calendar = $('#baikal-calendar');
    const $choices = $('#baikal-choices');
    const $feedback = $('#baikal-feedback');
    let current = null;
    let busy = false;
    let calendars = [];

    let audit = null;
    let remoteChecks = new Map();

    function localLabel(value) {
        const labels = {
            missing: t('Absent de la base locale', 'Not in local database'),
            other_provider: t('Autre prestataire — données masquées', 'Another provider — details hidden'),
            internal_or_projection: t('Indisponibilité locale ou projection', 'Local restriction or projection'),
            appointment: t('Rendez-vous client', 'Customer appointment'),
            detached: t('Lien détaché', 'Detached mapping'),
            same: t('Identique', 'Same'),
            different: t('Autre lien', 'Different mapping'),
            changed: t('Révision locale modifiée', 'Local revision changed'),
            unknown: t('Non vérifiée', 'Unverified'),
            not_applicable: '—',
        };
        return labels[value] || '—';
    }

    function kindLabel(value) {
        return ({
            appointment: t('Rendez-vous', 'Appointment'), internal: t('Indisponibilité interne', 'Internal restriction'),
            projection: t('Projection externe', 'External projection'), unknown: t('Type non prouvé', 'Unverified type'),
            owned: t('Ancien miroir détenu', 'Previously owned mirror'), legacy: t('Lien ancien', 'Legacy mapping'),
        })[value] || t('Provenance non prouvée', 'Unverified provenance');
    }

    function reasonLabel(value) {
        return ({
            internal_local_only: t('Indisponibilité protégée', 'Internal restriction protected'),
            unverified_legacy_record_type: t('Origine historique non prouvée', 'Historical origin unverified'),
            non_appointment_export_blocked: t('Exportation non autorisée bloquée', 'Non-appointment export blocked'),
            other: t('Autre motif — contrôle manuel', 'Other reason — manual review'),
        })[value] || '—';
    }

    function recommendation(value) {
        return ({
            detached_internal: t('Conserver l’indisponibilité locale. Examiner la copie distante avant toute décision distincte.', 'Keep the local restriction. Review the remote copy before any separate decision.'),
            internal_review: t('Conserver les deux côtés. Vérifier les changements locaux.', 'Keep both sides. Review local changes.'),
            protect_customer: t('Protéger le rendez-vous client ; aucune régularisation automatique.', 'Protect the customer appointment; no automatic reconciliation.'),
            missing_local: t('Conserver le journal historique. Absence locale ≠ autorisation de suppression.', 'Retain the historical journal. Local absence is not permission to delete.'),
            provider_mismatch: t('Ne pas intervenir : prestataire différent.', 'Do not intervene: different provider.'),
            linked_review: t('Lien encore présent ou différent : vérifier manuellement.', 'Mapping still present or different: review manually.'),
            uncertain: t('Provenance incertaine : conserver et examiner.', 'Uncertain provenance: retain and review.'),
        })[value] || t('Contrôle manuel', 'Manual review');
    }

    function remoteLabel(value) {
        return ({
            same_revision: t('Même révision connue', 'Same known revision'),
            changed_revision: t('Révision distante modifiée — conserver', 'Remote revision changed — retain'),
            no_baseline: t('Événement trouvé, révision initiale inconnue', 'Event found, baseline unknown'),
            not_found: t('UID non retrouvé — ne rien supprimer', 'UID not found — do not delete'),
            unverified: t('Lecture non concluante', 'Inconclusive read'),
            obsolete: t('État modifié pendant la lecture — actualiser', 'State changed during check — refresh'),
            unchecked: t('Non vérifié', 'Not checked'),
        })[value] || '—';
    }

    function clearAudit() {
        audit = null;
        remoteChecks = new Map();
        $('#held-review-rows').empty();
        $('#held-review-results').prop('hidden', true);
    }

    function renderAudit() {
        if (!audit) return;
        $('#held-review-results').prop('hidden', false);
        $('#held-review-summary').text(
            audit.total + ' ' + t('correspondance(s) protégée(s)', 'held mapping(s)') +
            ' · ' + audit.current + ' ' + t('source actuelle', 'current source') +
            ' · ' + audit.historical + ' ' + t('ancienne(s) source(s) ou source déconnectée', 'historical or disconnected source(s)') +
            ' · ' + audit.timezone
        );
        const $rows = $('#held-review-rows').empty();
        if (!audit.rows.length) {
            $('<tr>').append($('<td>', { colspan: 4, class: 'text-muted' })
                .text(t('Aucune correspondance protégée pour ce prestataire.', 'No held mappings for this provider.'))).appendTo($rows);
        }
        for (const row of audit.rows) {
            const detail = remoteChecks.get(row.id);
            const $tr = $('<tr>');
            const $identity = $('<td>').append(
                $('<div>', { class: 'fw-semibold' }).text('#' + row.id + ' · ' + t('fiche', 'record') + ' #' + row.appointment_id),
                $('<div>', { class: 'small' }).text(kindLabel(row.kind) + ' · ' + kindLabel(row.ownership)),
                $('<div>', { class: 'small text-muted' }).text(reasonLabel(row.reason)),
                $('<div>', { class: 'small text-muted' }).text(row.source === 'current' ? t('Source actuelle', 'Current source') : t('Ancienne source / déconnectée', 'Historical / disconnected source'))
            );
            const $local = $('<td>').append(
                $('<div>').text(localLabel(row.local_type)),
                $('<div>', { class: 'small text-muted' }).text(localLabel(row.local_link) + ' · ' + localLabel(row.local_revision))
            );
            if (row.local_start) $('<div>', { class: 'small' }).text(row.local_start + ' — ' + row.local_end).appendTo($local);
            const $remote = $('<td>').append($('<div>', { class: 'small fw-semibold' }).text(remoteLabel(detail?.state || 'unchecked')));
            if (detail?.start) $('<div>', { class: 'small' }).text(detail.start + ' — ' + detail.end).appendTo($remote);
            if (row.can_check) {
                $('<button>', { type: 'button', class: 'btn btn-sm btn-outline-secondary held-check mt-1' })
                    .text(t('Vérifier en lecture seule', 'Verify read-only')).attr('data-journal-id', row.id).appendTo($remote);
            } else {
                $('<div>', { class: 'small text-muted' }).text(t('Lecture distante non autorisée pour cette ligne', 'Remote read not permitted for this row')).appendTo($remote);
            }
            $tr.append($identity, $local, $remote, $('<td>', { class: 'small' }).text(recommendation(row.classification))).appendTo($rows);
        }
        $('#held-review-page').text(audit.page + ' / ' + audit.pages);
        updateControls();
    }

    async function readAudit(page = 1) {
        audit = requireSuccess(await App.Http.CaldavSettings.heldInventory($provider.val(), page));
        remoteChecks = new Map();
        renderAudit();
    }

    function exportAudit() {
        if (!audit) return;
        // Only numeric internal identifiers and categorical evidence are exported.
        // No date, title, notes, UID, ETag, URL, credentials or provider names.
        const report = {
            version: 1, provider_id: audit.provider_id, total: audit.total, current: audit.current,
            historical: audit.historical, page: audit.page, pages: audit.pages,
            rows: audit.rows.map(r => ({
                id: r.id, appointment_id: r.appointment_id, kind: r.kind, ownership: r.ownership,
                reason: r.reason, source: r.source, local_type: r.local_type, local_link: r.local_link,
                local_revision: r.local_revision, remote_baseline: r.remote_baseline,
                classification: r.classification, remote_check: remoteChecks.get(r.id)?.state || 'unchecked',
            })),
        };
        const blob = new Blob([JSON.stringify(report, null, 2)], { type: 'application/json' });
        const link = document.createElement('a');
        const url = URL.createObjectURL(blob);
        link.href = url;
        link.download = 'caldav-audit-' + audit.provider_id + '-page-' + audit.page + '.json';
        link.click();
        setTimeout(() => URL.revokeObjectURL(url), 1000);
    }

    function notify(message, type = 'success') {
        $feedback.removeClass('alert-success alert-warning alert-danger alert-info')
            .addClass('alert-' + type).text(message).prop('hidden', false);
    }

    function errorMessage(error) {
        return error?.responseJSON?.message || error?.message ||
            t('Impossible de terminer cette opération. Réessayez.', 'The operation could not be completed. Try again.');
    }

    function requireSuccess(response) {
        if (!response || response.success !== true) {
            let message = response?.message || t('Réponse inattendue du serveur.', 'Unexpected server response.');
            if (response?.blocked_host) {
                message += ' ' + t('Vérifiez les paramètres réseau avancés.', 'Check the advanced network settings.');
            }
            throw new Error(message);
        }
        return response;
    }

    function chosenCalendar() {
        return calendars.find((item) => item.url === $calendar.val());
    }

    function privilegeLabel(writable) {
        if (writable === true) return t('Écriture annoncée par le serveur', 'Server reports write access');
        if (writable === false) return t('Lecture seule', 'Read-only');
        return t('Droits d’écriture non annoncés', 'Write privileges not reported');
    }

    function updateControls() {
        const selected = Boolean($provider.val());
        const connected = Boolean(current?.enabled);
        const choice = chosenCalendar();
        $provider.prop('disabled', busy || !$provider.find('option').length);
        $('#baikal-connection-fields').prop('disabled', busy || !selected || !current || current.google_enabled);
        $('#baikal-test, #baikal-sync, #baikal-disconnect').prop('disabled', busy || !connected);
        $('#baikal-refresh').prop('disabled', busy || !selected);
        $('#save-settings').prop('disabled', busy);
        $('#held-review-load').prop('disabled', busy || !selected);
        $('#held-review-prev').prop('disabled', busy || !audit || audit.page <= 1);
        $('#held-review-next').prop('disabled', busy || !audit || audit.page >= audit.pages);
        $('#held-review-export').prop('disabled', busy || !audit);
        $('.held-check').prop('disabled', busy);
        $('#baikal-connect').prop('disabled', busy || (!$choices.prop('hidden') && (!choice || choice.writable === false)));
    }

    function clearChoices() {
        calendars = [];
        $calendar.empty();
        $choices.prop('hidden', true);
        $('#baikal-rights').text('');
        updateControls();
    }

    function renderChoices() {
        $calendar.empty();
        $calendar.append(new Option(t('Sélectionner un calendrier', 'Select a calendar'), ''));
        for (const item of calendars) {
            const option = new Option(item.name + ' — ' + privilegeLabel(item.writable), item.url);
            option.disabled = item.writable === false;
            $calendar.append(option);
        }
        const preferred = calendars.find((item) => item.url === current?.url && item.writable !== false)
            || calendars.find((item) => item.writable !== false);
        if (preferred) $calendar.val(preferred.url);
        $choices.prop('hidden', false);
        renderRights();
    }

    function renderRights() {
        const choice = chosenCalendar();
        $('#baikal-rights').text(choice ? privilegeLabel(choice.writable) + ' · ' + choice.url : '');
        updateControls();
    }

    function renderStatus() {
        const $badge = $('#baikal-status');
        $badge.removeClass('text-bg-secondary text-bg-success text-bg-warning');
        if (current?.enabled) {
            $badge.addClass('text-bg-success').text(t('Synchronisation configurée', 'Synchronization configured'));
        } else if (current?.google_enabled) {
            $badge.addClass('text-bg-warning').text(t('Google Calendar est actif', 'Google Calendar is enabled'));
        } else if (current) {
            $badge.addClass('text-bg-secondary').text(t('Non connecté', 'Not connected'));
        } else {
            $badge.addClass('text-bg-secondary').text(t('État inconnu', 'Status unknown'));
        }
        $('#baikal-current-url').text(current?.url || '');
        $('#baikal-pending').text(current ? current.pending : '—');
        $('#baikal-conflicts').text(current ? current.conflicts : '—');
        $('#baikal-held').text(current ? current.held || 0 : '—');
        $('#baikal-held-warning').prop('hidden', !(current?.held > 0));
        const date = current?.last_success ? new Date(current.last_success) : null;
        $('#baikal-last-success').text(date && !Number.isNaN(date.valueOf()) ? date.toLocaleString(fr ? 'fr-FR' : undefined) : '—');
        updateControls();
    }

    async function readStatus(resetFields = false) {
        clearAudit();
        if (!$provider.val()) { current = null; renderStatus(); return; }
        current = requireSuccess(await App.Http.CaldavSettings.status($provider.val()));
        renderStatus();
        if (resetFields) {
            $url.val(current.url || '');
            $username.val(current.username || '');
            $password.val('');
            clearChoices();
        }
    }

    async function run(action) {
        if (busy) return;
        busy = true;
        updateControls();
        $feedback.prop('hidden', true);
        try {
            await action();
        } catch (error) {
            notify(errorMessage(error), 'danger');
        } finally {
            busy = false;
            updateControls();
        }
    }

    function validConnectionFields() {
        return $form[0].reportValidity();
    }

    function initialize() {
        $('#held-review-load').on('click', () => run(() => readAudit()));
        $('#held-review-prev').on('click', () => run(() => readAudit(audit.page - 1)));
        $('#held-review-next').on('click', () => run(() => readAudit(audit.page + 1)));
        $('#held-review-export').on('click', exportAudit);
        $('#held-review-rows').on('click', '.held-check', function () {
            const id = Number($(this).attr('data-journal-id'));
            run(async () => {
                const result = requireSuccess(await App.Http.CaldavSettings.heldCheck($provider.val(), id));
                if (result.journal_id !== id) throw new Error(t('Réponse incohérente.', 'Unexpected response.'));
                remoteChecks.set(id, result.remote);
                renderAudit();
            });
        });
        $provider.on('change', () => run(async () => {
            current = null;
            $url.val(''); $username.val(''); $password.val('');
            clearChoices();
            renderStatus();
            await readStatus(true);
        }));

        $('#baikal-refresh').on('click', () => run(async () => {
            await readStatus(false);
            notify(t('État actualisé.', 'Status refreshed.'), 'info');
        }));
        $url.add($username).add($password).on('input', clearChoices);
        $calendar.on('change', renderRights);

        $('#baikal-discover').on('click', () => {
            if (!validConnectionFields()) return;
            run(async () => {
                clearChoices();
                const data = requireSuccess(await App.Http.CaldavSettings.discover(
                    $provider.val(), $url.val().trim(), $username.val().trim(), $password.val()
                ));
                calendars = data.calendars;
                if (!calendars.length) {
                    notify(t('Aucun calendrier d’événements accessible. Vérifiez le compte et l’adresse du serveur.',
                        'No accessible event calendar. Check the account and server address.'), 'warning');
                    return;
                }
                renderChoices();
                notify(t('Calendriers trouvés. Choisissez celui à synchroniser.',
                    'Calendars found. Choose the calendar to sync.'), 'info');
            });
        });

        $form.on('submit', (event) => {
            event.preventDefault();
            if (!validConnectionFields() || (!$choices.prop('hidden') && !chosenCalendar())) return;
            run(async () => {
                const choice = chosenCalendar();
                if (choice?.writable === false) return;
                const target = choice?.url || $url.val().trim();
                const result = requireSuccess(await App.Http.Caldav.connectToServer(
                    $provider.val(), target, $username.val().trim(), $password.val()
                ));
                $password.val('');
                await readStatus(true);
                notify(t('Calendrier connecté. Vous pouvez lancer la synchronisation.',
                    'Calendar connected. You can now run synchronization.') + ' ' + privilegeLabel(result.calendar?.writable),
                    result.calendar?.writable === true ? 'success' : 'warning');
            });
        });

        $('#baikal-test').on('click', () => run(async () => {
            const result = requireSuccess(await App.Http.CaldavSettings.testSaved($provider.val()));
            notify(t('Connexion et lecture réussies. ', 'Connection and read succeeded. ') + privilegeLabel(result.calendar.writable),
                result.calendar.writable === true ? 'success' : 'warning');
        }));

        $('#baikal-sync').on('click', () => run(async () => {
            try {
                requireSuccess(await App.Http.Caldav.syncWithCaldav($provider.val()));
                notify(t('Synchronisation terminée.', 'Synchronization completed.'));
            } finally {
                // Even a conflict or pending retry must refresh the visible counts.
                try { await readStatus(false); } catch (error) { current = null; renderStatus(); }
            }
        }));

        $('#baikal-disconnect').on('click', () => {
            if (!window.confirm(t('Déconnecter ce calendrier ? Les rendez-vous présents ne seront pas supprimés du serveur Baïkal. Une opération en attente peut empêcher la déconnexion.',
                'Disconnect this calendar? Existing events will not be deleted on Baikal. Pending operations may prevent disconnection.'))) return;
            run(async () => {
                requireSuccess(await App.Http.Caldav.disableProviderSync($provider.val()));
                $password.val('');
                await readStatus(true);
                notify(t('Calendrier déconnecté.', 'Calendar disconnected.'));
            });
        });

        $('#save-settings').on('click', () => run(async () => {
            requireSuccess(await App.Http.CaldavSettings.save($('#caldav-allowed-hosts').val()));
            notify(t('Paramètres réseau enregistrés.', 'Network settings saved.'));
        }));

        run(() => readStatus(true));
    }

    document.addEventListener('DOMContentLoaded', initialize);
    return {};
})();
