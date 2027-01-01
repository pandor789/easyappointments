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

    let diagnostic = null;

    function clearSubscriptionLink() {
        $('#ea-subscription-link').val('');
        $('#ea-subscription-link-box').prop('hidden', true);
    }

    function renderSubscription() {
        $('#ea-subscription-status').text(!current ? '—' :
            current.subscription_enabled ? t('Lien actif (secret non récupérable)', 'Link active (secret cannot be retrieved)') :
            t('Aucun lien actif', 'No active link'));
        $('#ea-subscription-create').text(current?.subscription_enabled ?
            t('Régénérer le lien', 'Regenerate link') : t('Créer le lien privé', 'Create private link'));
        $('#ea-subscription-create').prop('disabled', busy || !current);
        $('#ea-subscription-revoke').prop('disabled', busy || !current?.subscription_enabled);
    }

    let audit = null;

    function clearDiagnostic() {
        diagnostic = null;
        $('#supervision-results').prop('hidden', true);
        $('#supervision-findings').empty();
    }

    function renderSupervisionStatus() {
        $('#supervision-baikal').text(!current ? '—' : current.enabled ? t('Configuré', 'Configured') : t('Non connecté', 'Not connected'));
        const o = current?.outlook;
        $('#supervision-outlook').text(!o ? '—' : !o.enabled ? t('Non connecté', 'Not connected') :
            o.fresh ? t('Instantané récent', 'Recent snapshot') : t('Données périmées : réservation bloquée', 'Stale data: booking blocked'));
        const n = current?.notifications;
        $('#supervision-notification-policy').text(!n ? '—' :
            t('Client : ', 'Customer: ') + (n.customer_enabled ? t('activé', 'enabled') : t('désactivé', 'disabled')) + ' · ' +
            t('Prestataire : ', 'Provider: ') + (n.provider_enabled ? (n.provider_address_configured ? t('activé', 'enabled') : t('adresse manquante', 'missing address')) : t('désactivé', 'disabled')));
        $('#supervision-notification-counts').text(!n ? '—' :
            t('En attente / vérifiés : ', 'Waiting / verified: ') + (n.counts.waiting + n.counts.verified) +
            ' · ' + t('Dossiers traités : ', 'Jobs processed: ') + n.counts.sent + ' · ' + t('Incertain : ', 'Uncertain: ') + (n.counts.uncertain + n.counts.sending));
    }

    function renderDiagnostic() {
        const d = diagnostic;
        if (!d) return;
        if (!Array.isArray(d.findings)) throw new Error(t('Constats manquants dans la réponse.', 'Missing findings in response.'));
        const findings = d.findings;
        const pairCounts = d.pair_counts;
        const states = {
            read: t('lecture directe réussie', 'live read succeeded'), cached: t('instantané récent', 'recent snapshot'),
            disabled: t('non configuré', 'not configured'), unavailable: t('non vérifié / indisponible', 'unverified / unavailable'),
        };
        const labels = {
            expected_mirror: t('Miroirs attendus (même UID et créneau)', 'Expected mirrors (same UID and slot)'),
            same_slot: t('Créneaux identiques à examiner', 'Identical slots to review'),
            uid_collision: t('Identifiants distants répétés', 'Repeated remote identifiers'),
            booking_overlap: t('Chevauchements avec un rendez-vous', 'Overlaps with appointment'),
            outlook_overlap: t('Recouvrements avec les plages Outlook', 'Overlap with Outlook busy intervals'),
        };
        const kinds = {appointments: t('Rendez-vous client', 'Customer appointment'), internal: t('Blocage interne', 'Internal block'),
            projection: t('Projection Baïkal', 'Baikal projection'), unverified: t('Lien non vérifié', 'Unverified link'),
            baikal: 'Baïkal', outlook: 'Outlook'};
        $('#supervision-results').prop('hidden', false);
        $('#supervision-scope').text(d.from + ' — ' + d.to + ' (' + d.timezone + ') · Baïkal : ' + states[d.baikal] + ' · Outlook : ' + states[d.outlook]);
        // Use native DOM construction for the result table. Every value is
        // assigned as text; no HTML parsing or external content is accepted.
        const summary = document.getElementById('supervision-summary');
        const rows = document.getElementById('supervision-findings');
        summary.replaceChildren();
        rows.replaceChildren();
        const appendText = (parent, tag, value, className = '') => {
            const node = document.createElement(tag);
            node.textContent = String(value ?? '');
            if (className) node.className = className;
            parent.appendChild(node);
            return node;
        };
        if (d.baikal === 'unavailable' || d.outlook === 'unavailable' || !d.comparisons_complete) {
            appendText(summary, 'p', t('Audit partiel : aucune conclusion d’absence de doublon ne peut être tirée.', 'Partial audit: cannot conclude absence of duplicates.'), 'text-warning fw-semibold');
        }
        appendText(summary, 'p', d.counts.appointments + ' ' + t('rendez-vous clients', 'customer appointments') + ' · ' +
            d.counts.internal + ' ' + t('blocages internes', 'internal blocks') + ' · ' + d.counts.projection + ' ' +
            t('projections locales', 'local projections') + ' · ' + d.counts.unverified + ' ' + t('liens non vérifiés', 'unverified links') +
            ' · ' + d.counts.baikal_busy + ' ' + t('événements Baïkal occupés lus', 'busy Baikal events read') + ' · ' +
            d.counts.outlook_intervals + ' ' + t('plages Outlook', 'Outlook busy intervals') + ' · ' +
            (d.held.current + d.held.historical) + ' ' + t('correspondances protégées (voir audit dédié)', 'held mappings (see dedicated audit)'));
        const list = appendText(summary, 'ul', '', 'mb-0');
        Object.keys(pairCounts).forEach(function (key) {
            appendText(list, 'li', (labels[key] || key) + ' : ' + pairCounts[key]);
        });
        if (d.findings_truncated) appendText(summary, 'div', t('Les 100 premiers constats sont affichés ; les compteurs couvrent les comparaisons effectuées.', 'First 100 findings shown; counts cover comparisons performed.'), 'small text-muted');
        const plans = {protect_booking: t('Protéger le rendez-vous client ; vérifier les horaires.', 'Protect appointment; verify times.'),
            check_busy_sources: t('Comparer les sources occupées ; ne modifier aucun événement.', 'Review busy sources; do not modify events.'),
            compare_preserve_both: t('Comparer les éléments ; conserver les deux.', 'Compare records; keep both.')};
        const describe = r => (kinds[r.kind] || r.kind) + (r.id ? ' #' + r.id : '') + ' · ' + r.start + ' — ' + r.end;
        findings.forEach(function (finding) {
            const tr = rows.insertRow();
            tr.insertCell().textContent = labels[finding.code] || finding.code;
            tr.insertCell().textContent = describe(finding.first);
            tr.insertCell().textContent = describe(finding.second);
            tr.insertCell().textContent = plans[finding.plan] || '—';
        });
        if (findings.length === 0) {
            const cell = rows.insertRow().insertCell();
            cell.colSpan = 4;
            cell.textContent = t('Aucun constat dans les données examinées.', 'No findings in reviewed data.');
        }
    }

    function exportDiagnostic() {
        if (!diagnostic) return;
        const d = diagnostic;
        const report = {version: 1, provider_id: d.provider_id, baikal: d.baikal, outlook: d.outlook,
            counts: d.counts, held: d.held, pair_counts: d.pair_counts, comparisons_complete: d.comparisons_complete,
            findings_truncated: d.findings_truncated, notifications: d.notifications};
        const url = URL.createObjectURL(new Blob([JSON.stringify(report, null, 2)], {type:'application/json'}));
        const link = document.createElement('a');
        link.href = url; link.download = 'calendar-supervision-' + d.provider_id + '.json'; link.click();
        setTimeout(() => URL.revokeObjectURL(url), 1000);
    }
    let remoteChecks = new Map();

    let groupRunning = false;
    let groupStop = false;
    let groupProgress = null;

    function planLabel(code) {
        return ({
            protect_customer: t('Protéger le rendez-vous client ; aucune intervention.', 'Protect customer appointment; no intervention.'),
            preserve_historical: t('Conserver la correspondance historique ; ne pas contacter cette source.', 'Retain historical mapping; do not contact this source.'),
            preserve_ambiguous: t('Conserver les données ; preuves insuffisantes ou contradictoires.', 'Retain data; evidence insufficient or contradictory.'),
            verify_remote: t('Vérifier la révision distante avant de décider.', 'Verify remote revision before deciding.'),
            preserve_remote_not_found: t('Conserver l’indisponibilité et le journal ; UID non retrouvé.', 'Keep local restriction and journal; UID not found.'),
            preserve_remote_changed: t('Conserver les deux côtés : révision distante modifiée.', 'Retain both sides: remote revision changed.'),
            preserve_unverified: t('Aucune régularisation proposée : lecture non concluante ou données obsolètes.', 'No reconciliation proposed: inconclusive or obsolete read.'),
            review_time_difference: t('Comparer les créneaux différents ; aucune consolidation proposée.', 'Compare differing time slots; no consolidation proposed.'),
            review_duplicate_projection: t('Examiner la projection locale redondante et le miroir distant ; préserver l’original et le journal.', 'Review redundant local projection and remote mirror; retain original and journal.'),
            review_old_mirror: t('Examiner l’ancien miroir distant identique ; conserver l’indisponibilité et le journal.', 'Review identical historical remote mirror; retain local restriction and journal.'),
        })[code] || t('Contrôle manuel', 'Manual review');
    }

    function planCode(row) {
        const result = remoteChecks.get(row.id);
        // Customer evidence is always more restrictive, even on an inconclusive request.
        if (['protect_customer', 'preserve_historical', 'preserve_ambiguous'].includes(row.plan)) return row.plan;
        return result?.plan || row.plan || 'preserve_ambiguous';
    }

    function duplicateDetails(row) {
        const d = row.duplicates;
        if (!d || d.scope !== 'current') return [t('Doublons : non examinés', 'Duplicates: not examined')];
        const messages = [];
        if (d.projection_exact) messages.push(d.projection_exact + ' ' + t('projection(s) vérifiée(s), même UID et créneau', 'verified projection(s), same UID and slot'));
        else messages.push(t('Aucun doublon local démontré', 'No proven local duplicate'));
        if (d.projection_overlap) messages.push(d.projection_overlap + ' ' + t('projection(s) qui se chevauchent', 'overlapping projection(s)'));
        if (d.projection_different) messages.push(d.projection_different + ' ' + t('projection(s) à un autre horaire', 'projection(s) at a different time'));
        if (d.projection_unknown_interval) messages.push(d.projection_unknown_interval + ' ' + t('projection(s) à comparer manuellement', 'projection(s) requiring manual comparison'));
        if (d.unverified_linked) messages.push(d.unverified_linked + ' ' + t('lien(s) non prouvé(s)', 'unverified link(s)'));
        if (d.customer_linked) messages.push(d.customer_linked + ' ' + t('rendez-vous client(s) lié(s) : protéger', 'linked customer appointment(s): protect'));
        if (d.other_same_slot) messages.push(d.other_same_slot + ' ' + t('autre(s) indisponibilité(s) au même créneau — coïncidence seulement', 'other restriction(s) in same slot — coincidence only'));
        if (d.other_held_same_uid) messages.push(d.other_held_same_uid + ' ' + t('autre(s) lien(s) protégé(s) du même UID', 'other held mapping(s) of same UID'));
        if (d.projection_baseline_diff) messages.push(d.projection_baseline_diff + ' ' + t('révision(s) de projection différente(s)', 'projection baseline(s) differ'));
        return messages;
    }

    function renderPlan() {
        const rows = audit.rows;
        const checked = rows.filter(r => remoteChecks.has(r.id)).length;
        const present = rows.filter(r => ['same_revision','changed_revision','no_baseline'].includes(remoteChecks.get(r.id)?.state)).length;
        const absent = rows.filter(r => remoteChecks.get(r.id)?.state === 'not_found').length;
        const uncertain = checked - present - absent;
        const duplicated = rows.filter(r => r.duplicates?.projection_exact > 0).length;
        const eligible = rows.filter(r => r.can_check).length;
        $('#held-review-plan-summary').text(
            checked + ' ' + t('lectures tentées', 'reads attempted') + ' · ' + eligible + ' ' + t('lignes vérifiables', 'eligible rows') + ' · ' +
            present + ' ' + t('événement(s) retrouvé(s)', 'event(s) found') + ' · ' +
            absent + ' ' + t('non retrouvé(s)', 'not found') + ' · ' +
            uncertain + ' ' + t('non concluante(s)', 'inconclusive') + ' · ' +
            duplicated + ' ' + t('correspondance(s) avec projection redondante locale', 'mapping(s) with redundant local projection')
        );
        const groups = new Map();
        rows.forEach(row => {
            const plan = planCode(row);
            groups.set(plan, (groups.get(plan) || 0) + 1);
        });
        const $list = $('#held-review-plan-groups').empty();
        for (const [plan, n] of groups) $('<li>').text(n + ' — ' + planLabel(plan)).appendTo($list);
        if (!groups.size) $('<li>', {class: 'text-muted'}).text(t('Aucune correspondance à examiner.', 'No mappings to review.')).appendTo($list);
        $('#held-review-all').text(t('Vérifier toute la page en lecture seule', 'Verify entire page read-only') + ' (' + eligible + ' / ' + rows.length + ')');
        if (groupProgress) {
            $('#held-review-progress').prop('hidden', false);
            $('#held-review-progress-bar').attr('max', Math.max(1, groupProgress.total)).val(groupProgress.done);
            $('#held-review-progress-text').text(groupProgress.done + '/' + groupProgress.total + ' ' +
                t('lectures tentées sur cette page', 'reads attempted on this page') + (groupProgress.message ? ' — ' + groupProgress.message : ''));
        } else {
            $('#held-review-progress').prop('hidden', true);
        }
    }

    async function checkOne(row) {
        const result = requireSuccess(await App.Http.CaldavSettings.heldCheck($provider.val(), row.id));
        if (result.journal_id !== row.id) throw new Error(t('Réponse incohérente.', 'Unexpected response.'));
        remoteChecks.set(row.id, result.remote);
        return result.remote;
    }

    // One click, one browser-controlled queue, one DAV check at a time. This
    // avoids PHP timeouts from a long monolithic request, and respects session
    // locks and CSRF. After three inconclusive reads in a row the queue stops;
    // unattempted rows remain explicitly unchecked. No write operation is run.
    async function verifyPage() {
        const selectedPage = audit.page;
        await readAudit(selectedPage);
        const initial = new Map(audit.rows.map(r => [r.id, JSON.stringify(r)]));
        const queue = audit.rows.filter(r => r.can_check);
        groupRunning = true;
        groupStop = false;
        groupProgress = { done: 0, total: queue.length, message: '' };
        let failures = 0;
        renderAudit();
        try {
            for (const row of queue) {
                if (groupStop) break;
                let result;
                try {
                    result = await checkOne(row);
                } catch (error) {
                    result = { state: 'unverified', relation: 'unknown', plan: 'preserve_unverified' };
                    remoteChecks.set(row.id, result);
                }
                ++groupProgress.done;
                failures = ['unverified','obsolete'].includes(result.state) ? failures + 1 : 0;
                renderAudit();
                if (failures >= 3) {
                    groupStop = true;
                    groupProgress.message = t('Suspendu après trois lectures non concluantes consécutives.', 'Stopped after three consecutive inconclusive reads.');
                    break;
                }
            }
            if (!groupProgress.message) groupProgress.message = groupStop
                ? t('Arrêt demandé ; les autres lignes restent non vérifiées.', 'Stopped by request; remaining rows are unchecked.')
                : t('Lecture groupée terminée.', 'Grouped read completed.');
            // Refresh inventory locally. Any changed evidence invalidates the plan
            // from the earlier read; the remote calendar is not read again here.
            try {
                const fresh = requireSuccess(await App.Http.CaldavSettings.heldInventory($provider.val(), selectedPage));
                const saved = new Map();
                for (const row of fresh.rows) {
                    if (remoteChecks.has(row.id)) {
                        saved.set(row.id, initial.get(row.id) === JSON.stringify(row)
                            ? remoteChecks.get(row.id)
                            : { state: 'obsolete', relation: 'unknown', plan: 'preserve_unverified' });
                    }
                }
                audit = fresh;
                remoteChecks = saved;
            } catch (error) {
                for (const id of remoteChecks.keys()) remoteChecks.set(id, { state: 'obsolete', relation: 'unknown', plan: 'preserve_unverified' });
                groupProgress.message += ' ' + t('Inventaire final indisponible : résultats à revoir.', 'Final inventory unavailable: results need review.');
            }
        } finally {
            groupRunning = false;
            groupStop = false;
            renderAudit();
        }
    }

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
        groupProgress = null;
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
            for (const message of duplicateDetails(row)) $('<div>', {class: 'small mt-1'}).text(message).appendTo($local);
            const $remote = $('<td>').append($('<div>', { class: 'small fw-semibold' }).text(remoteLabel(detail?.state || 'unchecked')));
            if (detail?.start) {
                $('<div>', { class: 'small' }).text(detail.start + ' — ' + detail.end).appendTo($remote);
                const relation = ({exact: t('Même créneau', 'Same slot'), overlap: t('Chevauchement', 'Overlap'), different: t('Créneau différent', 'Different slot')})[detail.relation];
                if (relation) $('<div>', {class: 'small text-muted'}).text(relation).appendTo($remote);
            }
            if (row.can_check) {
                $('<button>', { type: 'button', class: 'btn btn-sm btn-outline-secondary held-check mt-1' })
                    .text(t('Vérifier en lecture seule', 'Verify read-only')).attr('data-journal-id', row.id).appendTo($remote);
            } else {
                $('<div>', { class: 'small text-muted' }).text(t('Lecture distante non autorisée pour cette ligne', 'Remote read not permitted for this row')).appendTo($remote);
            }
            $tr.append($identity, $local, $remote, $('<td>', { class: 'small' }).append(
                $('<div>', {class: 'fw-semibold'}).text(planLabel(planCode(row))),
                $('<div>', {class: 'text-muted mt-1'}).text(recommendation(row.classification)))).appendTo($rows);
        }
        $('#held-review-page').text(audit.page + ' / ' + audit.pages);
        renderPlan();
        updateControls();
    }

    async function readAudit(page = 1) {
        audit = requireSuccess(await App.Http.CaldavSettings.heldInventory($provider.val(), page));
        remoteChecks = new Map();
        groupProgress = null;
        renderAudit();
    }

    function exportAudit() {
        if (!audit) return;
        // Only numeric internal identifiers and categorical evidence are exported.
        // No date, title, notes, UID, ETag, URL, credentials or provider names.
        const report = {
            version: 2, provider_id: audit.provider_id, total: audit.total, current: audit.current,
            historical: audit.historical, page: audit.page, pages: audit.pages,
            rows: audit.rows.map(r => ({
                id: r.id, appointment_id: r.appointment_id, kind: r.kind, ownership: r.ownership,
                reason: r.reason, source: r.source, local_type: r.local_type, local_link: r.local_link,
                local_revision: r.local_revision, remote_baseline: r.remote_baseline,
                classification: r.classification, remote_check: remoteChecks.get(r.id)?.state || 'unchecked',
                duplicates: r.duplicates, remote_relation: remoteChecks.get(r.id)?.relation || 'unknown', plan: planCode(r),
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
        renderSubscription();
        const selected = Boolean($provider.val());
        const connected = Boolean(current?.enabled);
        $('#calendar-ea-name, #calendar-title-format, #calendar-identity-save').prop('disabled', busy || !current);
        $('#calendar-baikal-name').prop('disabled', busy || !connected);
        $('#remote-cancel-enabled, #remote-cancel-save').prop('disabled', busy || !connected || current?.google_enabled);
        const choice = chosenCalendar();
        $provider.prop('disabled', busy || !$provider.find('option').length);
        $('#baikal-connection-fields').prop('disabled', busy || !selected || !current || current.google_enabled);
        $('#baikal-test, #baikal-sync, #baikal-disconnect').prop('disabled', busy || !connected);
        $('#baikal-refresh').prop('disabled', busy || !selected);
        $('#save-settings').prop('disabled', busy);
        $('#held-review-load, #supervision-run, #supervision-days').prop('disabled', busy || !selected);
        $('#supervision-export').prop('disabled', busy || !diagnostic);
        $('#held-review-prev').prop('disabled', busy || !audit || audit.page <= 1);
        $('#held-review-next').prop('disabled', busy || !audit || audit.page >= audit.pages);
        $('#held-review-export').prop('disabled', busy || !audit);
        $('#held-review-all').prop('disabled', busy || !audit || !audit.rows.some(r => r.can_check));
        $('#held-review-stop').prop('hidden', !groupRunning).prop('disabled', !groupRunning || groupStop);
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
        renderSupervisionStatus();
        $('#calendar-ea-name').val(current?.identity?.ea_name || 'Easy!Appointments');
        $('#calendar-baikal-name').val(current?.identity?.baikal_name || 'Baïkal');
        $('#calendar-title-format').val(current?.identity?.format || 'service');
        $('#remote-cancel-enabled').prop('checked', Boolean(current?.remote_cancellation_enabled));
        const recent = current?.remote_cancellations || [];
        const list = document.getElementById('remote-cancellations-list');
        if (list) {
            list.replaceChildren();
            const mailStates = {accepted:t('transmis au serveur de messagerie','submitted to mail server'),
                past:t('déjà commencé, sans envoi','already started, no email'),disabled:t('envoi désactivé','notifications disabled'),
                no_address:t('sans adresse valide','no valid email'),started:t('tentative sans confirmation','unconfirmed attempt'),waiting:t('notification en attente','notification waiting'),verified:t('notification vérifiée','notification verified'),
                sending:t('envoi en cours','sending'),sent:t('traitement de notification terminé','notification processed'),
                uncertain:t('envoi incertain','delivery uncertain'),superseded:t('notification remplacée','notification superseded')};
            if (!recent.length) {
                const li = document.createElement('li'); li.className = 'list-group-item text-muted';
                li.textContent = t('Aucune annulation reçue.', 'No inbound cancellations.'); list.appendChild(li);
            }
            recent.forEach(entry => {
                const li = document.createElement('li'); li.className = 'list-group-item';
                li.textContent = '#' + entry.appointment_id + ' · ' + (entry.start || '—') + ' · ' +
                    (entry.at || '—') + ' UTC · ' + (mailStates[entry.notification] || t('état inconnu','unknown state'));
                list.appendChild(li);
            });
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
        clearDiagnostic();
        clearSubscriptionLink();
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
        $('#calendar-identity-save').on('click', () => run(async () => {
            const data = requireSuccess(await App.Http.CaldavSettings.identity($provider.val(), $('#calendar-ea-name').val(),
                $('#calendar-baikal-name').val(), $('#calendar-title-format').val()));
            current.identity = data.identity;
            renderStatus();
            notify(t('Noms enregistrés, aucun calendrier distant modifié.', 'Names saved, no remote calendar modified.'), 'success');
        }));
        $('#remote-cancel-save').on('click', () => {
            const enabled = $('#remote-cancel-enabled').prop('checked');
            if (enabled && !current?.remote_cancellation_enabled &&
                !window.confirm(t('Appliquer les suppressions vérifiées dès la prochaine synchronisation, y compris les annulations en attente ?', 'Apply verified cancellations at the next sync, including previously pending ones?'))) {
                $('#remote-cancel-enabled').prop('checked', Boolean(current?.remote_cancellation_enabled)); return;
            }
            run(async () => {
                const data = requireSuccess(await App.Http.CaldavSettings.cancellationPolicy($provider.val(), enabled));
                current.remote_cancellation_enabled = data.remote_cancellation_enabled;
                renderStatus();
                notify(t('Politique enregistrée, aucun rendez-vous modifié.', 'Policy saved, no appointment changed.'), 'success');
            });
        });
        $('#ea-subscription-create').on('click', () => {
            if (current?.subscription_enabled && !window.confirm(t('Régénérer ? L’ancien lien Thunderbird cessera de fonctionner.', 'Regenerate? The previous Thunderbird link will stop working.'))) return;
            run(async () => {
                const data = requireSuccess(await App.Http.CaldavSettings.subscription($provider.val(), 'rotate'));
                current.subscription_enabled = true;
                $('#ea-subscription-link').val(data.url);
                $('#ea-subscription-link-box').prop('hidden', false);
                renderSubscription();
            });
        });
        $('#ea-subscription-revoke').on('click', () => {
            if (!window.confirm(t('Révoquer le lien privé sans modifier les rendez-vous ?', 'Revoke the private link without changing appointments?'))) return;
            run(async () => {
                requireSuccess(await App.Http.CaldavSettings.subscription($provider.val(), 'revoke'));
                current.subscription_enabled = false;
                clearSubscriptionLink();
                renderSubscription();
            });
        });
        $('#ea-subscription-copy').on('click', async () => {
            const field = document.getElementById('ea-subscription-link');
            try {
                await navigator.clipboard.writeText(field.value);
                notify(t('Lien copié.', 'Link copied.'), 'info');
            } catch (e) {
                field.focus();
                field.select();
                notify(t('Sélectionnez et copiez le lien manuellement.', 'Select and copy the link manually.'), 'info');
            }
        });
        $('#supervision-run').on('click', () => run(async () => {
            clearDiagnostic();
            diagnostic = requireSuccess(await App.Http.CaldavSettings.supervision($provider.val(), $('#supervision-days').val()));
            if (Number(diagnostic.provider_id) !== Number($provider.val())) { clearDiagnostic(); throw new Error(t('Prestataire incohérent.', 'Unexpected provider.')); }
            try { renderDiagnostic(); } catch (e) { console.error('Calendar supervision rendering failed', e.stack); clearDiagnostic(); throw e; }
        }));
        $('#supervision-export').on('click', exportDiagnostic);
        $('#supervision-days').on('change', clearDiagnostic);
        $('#held-review-load').on('click', () => run(() => readAudit()));
        $('#held-review-prev').on('click', () => run(() => readAudit(audit.page - 1)));
        $('#held-review-next').on('click', () => run(() => readAudit(audit.page + 1)));
        $('#held-review-export').on('click', exportAudit);
        $('#held-review-all').on('click', () => run(verifyPage));
        $('#held-review-stop').on('click', () => { groupStop = true; updateControls(); });
        $('#held-review-rows').on('click', '.held-check', function () {
            const id = Number($(this).attr('data-journal-id'));
            run(async () => {
                const row = audit.rows.find(r => r.id === id);
                if (!row?.can_check) return;
                await checkOne(row);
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
