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
