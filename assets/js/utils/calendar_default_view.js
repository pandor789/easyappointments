/* ----------------------------------------------------------------------------
 * Easy!Appointments - Online Appointment Scheduler
 *
 * @package     EasyAppointments
 * @author      A.Tselegidis <alextselegidis@gmail.com>
 * @copyright   Copyright (c) Alex Tselegidis
 * @license     https://opensource.org/licenses/GPL-3.0 - GPLv3
 * @link        https://easyappointments.org
 * @since       v1.5.0
 * ---------------------------------------------------------------------------- */
/**
 * Calendar Default View Utility
 *
 * This module implements the default calendar view functionality, handling:
 * - Calendar initialization and rendering
 * - Appointment/unavailability CRUD operations via popovers
 * - Event drag, drop, and resize
 * - Working plan exceptions
 * - Calendar filtering by provider or service
 */
App.Utils.CalendarDefaultView = (function () {
    // Constants

    const FILTER_TYPE_ALL = 'all';
    const FILTER_TYPE_PROVIDER = 'provider';
    const FILTER_TYPE_SERVICE = 'service';
    const EVENT_COLORS = {
        unavailability: '#879DB4',
        blockedPeriod: '#d65069',
        notWorking: '#BEBEBE',
        default: '#7cbae8',
        baikal: '#087f71',
        outlook: '#7054a0',
        externalUnknown: '#6b7280',
    };

    // DOM Elements Cache

    const $calendarPage = $('#calendar-page');
    const $reloadAppointments = $('#reload-appointments');
    const $calendar = $('#calendar');
    const $selectFilterItem = $('#select-filter-item');
    const $appointmentsModal = $('#appointments-modal');
    const $unavailabilitiesModal = $('#unavailabilities-modal');
    const $header = $('#header');
    const $footer = $('#footer');
    const $notification = $('#notification');
    const $calendarToolbar = $('#calendar-toolbar');

    // Module State

    const moment = window.moment;
    let $popoverTarget = null;
    let fullCalendar = null;
    let lastFocusedEventData = null;
    let layerResponse = null;
    let layerRecordId = null;
    let layerGeneration = 0;
    const fr = vars('language') === 'french';
    const layerLabel = (french, english) => fr ? french : english;

    function selectedLayers() {
        const layers = {};
        document.querySelectorAll('.calendar-layer-toggle').forEach(input => { layers[input.value] = input.checked; });
        return layers;
    }

    function restoreLayers() {
        try {
            const saved = JSON.parse(window.localStorage.getItem('EasyAppointments.CalendarLayers.v1') || '{}');
            document.querySelectorAll('.calendar-layer-toggle').forEach(input => {
                if (typeof saved[input.value] === 'boolean') input.checked = saved[input.value];
            });
        } catch (e) { /* default: all sources visible */ }
    }

    // The calendar displays provider wall times. Label the actual zone and
    // format UTC sync timestamps in that same zone; never apply a fixed offset.
    function layerSyncTime(value, zone) {
        if (!value) return '';
        const iso = /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(value) ? value.replace(' ', 'T') + 'Z' : value;
        const date = new Date(iso);
        try {
            return new Intl.DateTimeFormat(fr ? 'fr-FR' : undefined, {
                timeZone: zone, year: 'numeric', month: '2-digit', day: '2-digit',
                hour: '2-digit', minute: '2-digit', second: '2-digit', timeZoneName: 'short',
            }).format(date);
        } catch (e) { return Number.isNaN(date.getTime()) ? '' : date.toISOString(); }
    }

    function renderLayerStatus(response) {
        const status = document.getElementById('calendar-layers-status');
        if (!status) return;
        status.replaceChildren();
        const providers = response.calendar_layers?.providers || [];
        const states = {
            disabled: layerLabel('non connecté', 'not connected'), fresh: layerLabel('instantané récent', 'recent snapshot'),
            partial: layerLabel('instantané sur une partie de la période', 'snapshot covers part of view'),
            stale: layerLabel('instantané périmé — réservations protégées', 'stale snapshot — bookings protected'),
            outside_coverage: layerLabel('hors période couverte', 'outside coverage'),
            unavailable: layerLabel('instantané non vérifiable', 'unverified snapshot'),
        };
        providers.forEach(provider => {
            const div = document.createElement('div');
            const baikal = provider.baikal_enabled
                ? (provider.baikal_last_success ? layerLabel('dernière synchronisation : ', 'last sync: ') +
                    layerSyncTime(provider.baikal_last_success, provider.timezone) :
                    layerLabel('configuré, aucun succès enregistré', 'configured, no success recorded'))
                : layerLabel('non connecté', 'not connected');
            const identity = provider.identity || {};
            const baikalLabel = identity.baikal_name && identity.baikal_name !== 'Baïkal' ? 'Baïkal · ' + identity.baikal_name : 'Baïkal';
            const outlookLabel = identity.outlook_name && identity.outlook_name !== 'Outlook' ? 'Outlook · ' + identity.outlook_name : 'Outlook';
            div.textContent = provider.provider_name + ' · ' + layerLabel('Fuseau de l’agenda : ', 'Calendar timezone: ') + provider.timezone + ' · ' + baikalLabel + ' : ' + baikal +
                (provider.baikal_conflicts ? ' · ' + provider.baikal_conflicts + ' ' + layerLabel('conflit(s)', 'conflict(s)') : '') +
                ' · ' + outlookLabel + ' : ' + (states[provider.outlook_state] || states.unavailable);
            if (provider.outlook_last_success) div.textContent += ' (' + layerSyncTime(provider.outlook_last_success, provider.timezone) + ')';
            status.appendChild(div);
        });
        if (!providers.length) status.textContent = layerLabel('Aucun prestataire dans ce filtre.', 'No provider in this filter.');
    }

    function externalEvent(source, title, start, end, providerName) {
        const color = source === 'outlook' ? EVENT_COLORS.outlook : source === 'baikal' ? EVENT_COLORS.baikal : EVENT_COLORS.externalUnknown;
        return {title, start: moment(start).toDate(), end: moment(end).toDate(), allDay: false,
            color, textColor: '#ffffff', editable: false, startEditable: false, durationEditable: false,
            classNames: ['fc-calendar-external', 'fc-layer-' + source], data: {name: title, notes: providerName || ''},
            display: 'block'};
    }

    function renderCalendarLayers() {
        if (!layerResponse || !fullCalendar) return;
        const response = layerResponse;
        const visible = selectedLayers();
        fullCalendar.getEventSources().forEach(source => source.remove());
        let events = [];
        const localRows = response.appointments || [];
        if (visible.easyappointments) {
            events = events.concat(createAppointmentEvents(localRows, visible.baikal));
        } else if (visible.baikal) {
            // A linked local appointment is shown as a read-only Baikal mirror
            // only if the journal records its known common revision.
            localRows.filter(row => row.baikal_mirror).forEach(row => {
                events.push(externalEvent('baikal', (row.baikal_source_label || 'Baïkal') + ' · ' + layerLabel('Rendez-vous synchronisé', 'Synced appointment'),
                    row.start_datetime, row.end_datetime, [row.provider?.first_name, row.provider?.last_name].filter(Boolean).join(' ')));
            });
        }
        const restrictions = response.unavailabilities || [];
        const localRestrictions = restrictions.filter(row => !row.calendar_source || row.calendar_source === 'easyappointments');
        if (visible.easyappointments) {
            events = events.concat(createUnavailabilityEvents(localRestrictions));
            events = events.concat(createBlockedPeriodEvents(response.blocked_periods));
            if (fullCalendar.view.type !== 'dayGridMonth') events = events.concat(createWorkingPlanEvents(layerRecordId));
        }
        const unknown = restrictions.filter(row => row.calendar_source === 'external_unknown');
        document.getElementById('calendar-layer-other-label')?.classList.toggle('d-none', unknown.length === 0);
        restrictions.forEach(row => {
            if (row.calendar_source !== 'baikal' && row.calendar_source !== 'external_unknown') return;
            if (!visible[row.calendar_source]) return;
            const source = row.calendar_source;
            const prefix = source === 'baikal' ? (row.calendar_source_label || 'Baïkal') : layerLabel('Externe / non vérifié', 'External / unverified');
            const notes = layerLabel('Occupé', 'Busy');
            events.push(externalEvent(source, prefix + ' · ' + notes, row.start_datetime, row.end_datetime,
                [row.provider?.first_name, row.provider?.last_name].filter(Boolean).join(' ')));
        });
        if (visible.outlook) {
            (response.calendar_layers?.outlook_busy || []).forEach(row => events.push(externalEvent('outlook',
                (row.source_label || 'Outlook') + ' · ' + layerLabel('Occupé', 'Busy'), row.start_datetime, row.end_datetime, [row.provider_name, row.timezone].filter(Boolean).join(' · '))));
        }
        fullCalendar.addEventSource(events);
        renderLayerStatus(response);
    }

    // Helper Functions

    const scaleKey = 'owavi.agenda.scale.v1';
    const scaleInput = document.getElementById('calendar-scale');
    const scaleOptions = {
        day: {slotMinTime: '07:00', slotMaxTime: '21:00', slotDuration: '00:30', slotLabelInterval:'01:00'},
        all: {slotMinTime: '00:00', slotMaxTime: '24:00', slotDuration: '01:00', slotLabelInterval:'01:00'},
        detail: {slotMinTime: '00:00', slotMaxTime: '24:00', slotDuration: '00:15', slotLabelInterval:'01:00'},
    };
    function getCalendarHeight() {
        const top = $calendar[0].getBoundingClientRect().top + window.scrollY;
        const footer = window.innerWidth >= 992 && $footer.is(':visible') ? $footer.outerHeight() : 0;
        return Math.max(335, Math.floor(window.innerHeight - top - footer - 14));
    }

    function fitScale() {
        if (!scaleInput || !fullCalendar) return;
        $calendar.attr('data-scale', scaleInput.value);
        if (scaleInput.value !== 'detail') {
            const grid = $calendar[0].querySelector('.fc-timegrid-slots');
            const scroller = grid?.closest('.fc-scroller');
            const rows = grid?.querySelectorAll('tr').length;
            if (scroller?.clientHeight && rows) {
                const px = Math.max(12, (scroller.clientHeight - 4) / rows);
                const row = px + 'px';
                if ($calendar[0].style.getPropertyValue('--hour-row') !== row) {
                    $calendar[0].style.setProperty('--hour-row', row);
                    // Re-run time-grid measurements after the CSS change. Otherwise
                    // event harnesses retain the previous slat geometry on resize.
                    grid.getBoundingClientRect();
                    fullCalendar.render();
                    requestAnimationFrame(() => fullCalendar.updateSize());
                }
            }
        }
        fullCalendar.updateSize();
    }

    function prepareScale() {
        if (!scaleInput) return;
        let saved;
        try { saved = localStorage.getItem(scaleKey); } catch {}
        scaleInput.value = Object.keys(scaleOptions).includes(saved) ? saved : 'all';
        $calendar.attr('data-scale', scaleInput.value);
        scaleInput.addEventListener('change', () => {
            const mode = scaleInput.value;
            try { localStorage.setItem(scaleKey, mode); } catch {}
            $calendar.attr('data-scale', mode);
            fullCalendar.batchRendering(() => {
                for (const [k,v] of Object.entries(scaleOptions[mode])) fullCalendar.setOption(k,v);
            });
            requestAnimationFrame(() => {
                fitScale();
                fullCalendar.scrollToTime(mode === 'detail' ? '07:00' : '00:00');
            });
        });
        let handle;
        const resize = new ResizeObserver(() => {
            cancelAnimationFrame(handle);
            handle = requestAnimationFrame(() => { if (fullCalendar) onWindowResize(); });
        });
        document.querySelectorAll('#header, #calendar-toolbar, #layer-strip, #caldav-conflict-panel, #sync-alert, #footer')
            .forEach(el => resize.observe(el));
    }


    /**
     * Get the selected filter type from the dropdown.
     *
     * @returns {string} Filter type constant.
     */
    function getSelectedFilterType() {
        return $selectFilterItem.find('option:selected').attr('type');
    }

    /**
     * Check if the selected filter is a provider.
     *
     * @returns {boolean}
     */
    function isProviderFilter() {
        return getSelectedFilterType() === FILTER_TYPE_PROVIDER;
    }

    /**
     * Find a provider by ID from available providers.
     *
     * @param {number} providerId - Provider ID to find.
     * @returns {Object|undefined} Provider object or undefined.
     */
    function findProvider(providerId) {
        return vars('available_providers').find((provider) => Number(provider.id) === Number(providerId));
    }

    /**
     * Find a service by ID from available services.
     *
     * @param {number} serviceId - Service ID to find.
     * @returns {Object|undefined} Service object or undefined.
     */
    function findService(serviceId) {
        return vars('available_services').find((service) => Number(service.id) === Number(serviceId));
    }

    /**
     * Close the current popover if open.
     */
    function closePopover() {
        if ($popoverTarget) {
            $popoverTarget.popover('dispose');
            $popoverTarget = null;
        }
    }

    /**
     * Check if the event is an unavailability.
     *
     * @param {Object} eventData - Event data object.
     * @returns {boolean}
     */
    function isUnavailability(eventData) {
        return Boolean(Number(eventData?.is_unavailability));
    }

    /**
     * Check if the event is a working plan exception.
     *
     * @param {Object} eventData - Event data object.
     * @returns {boolean}
     */
    function isWorkingPlanException(eventData) {
        return eventData?.workingPlanException !== undefined;
    }

    // Appointment Modal Helpers

    /**
     * Populate the appointments modal with appointment data.
     *
     * @param {Object} appointment - Appointment data object.
     */
    function populateAppointmentModal(appointment) {
        const customer = appointment.customer;

        App.Components.AppointmentsModal.resetModal();

        $appointmentsModal.find('.modal-header h3').text(lang('edit_appointment_title'));
        $appointmentsModal.find('#appointment-id').val(appointment.id);
        $appointmentsModal.find('#select-service').val(appointment.id_services).trigger('change');
        $appointmentsModal.find('#select-provider').val(appointment.id_users_provider);

        App.Utils.UI.setDateTimePickerValue(
            $appointmentsModal.find('#start-datetime'),
            moment(appointment.start_datetime).toDate(),
        );
        App.Utils.UI.setDateTimePickerValue(
            $appointmentsModal.find('#end-datetime'),
            moment(appointment.end_datetime).toDate(),
        );

        // Customer fields
        $appointmentsModal.find('#customer-id').val(appointment.id_users_customer);
        $appointmentsModal.find('#first-name').val(customer.first_name);
        $appointmentsModal.find('#last-name').val(customer.last_name);
        $appointmentsModal.find('#email').val(customer.email);
        $appointmentsModal.find('#phone-number').val(customer.phone_number);
        $appointmentsModal.find('#address').val(customer.address);
        $appointmentsModal.find('#city').val(customer.city);
        $appointmentsModal.find('#zip-code').val(customer.zip_code);
        $appointmentsModal.find('#language').val(customer.language);
        $appointmentsModal.find('#timezone').val(customer.timezone);
        $appointmentsModal.find('#customer-notes').val(customer.notes);
        $appointmentsModal.find('#custom-field-1').val(customer.custom_field_1);
        $appointmentsModal.find('#custom-field-2').val(customer.custom_field_2);
        $appointmentsModal.find('#custom-field-3').val(customer.custom_field_3);
        $appointmentsModal.find('#custom-field-4').val(customer.custom_field_4);
        $appointmentsModal.find('#custom-field-5').val(customer.custom_field_5);

        // Appointment fields
        $appointmentsModal.find('#appointment-location').val(appointment.location);
        $appointmentsModal.find('#appointment-meeting-link').val(appointment.meeting_link);
        $appointmentsModal.find('#appointment-status').val(appointment.status);
        $appointmentsModal.find('#appointment-notes').val(appointment.notes);
        App.Components.ColorSelection.setColor($appointmentsModal.find('#appointment-color'), appointment.color);

        $appointmentsModal.modal('show');
    }

    /**
     * Populate the unavailabilities modal with data.
     *
     * @param {Object} unavailability - Unavailability data object.
     */
    function populateUnavailabilityModal(unavailability) {
        App.Components.UnavailabilitiesModal.resetModal();
        $unavailabilitiesModal.find('.modal-header h3').text(lang('edit_unavailability_title'));

        App.Utils.UI.setDateTimePickerValue(
            $unavailabilitiesModal.find('#unavailability-start'),
            moment(unavailability.start_datetime).toDate(),
        );
        App.Utils.UI.setDateTimePickerValue(
            $unavailabilitiesModal.find('#unavailability-end'),
            moment(unavailability.end_datetime).toDate(),
        );

        $unavailabilitiesModal.find('#unavailability-id').val(unavailability.id);
        $unavailabilitiesModal.find('#unavailability-provider').val(unavailability.id_users_provider);
        $unavailabilitiesModal.find('#unavailability-notes').val(unavailability.notes);

        $unavailabilitiesModal.modal('show');
    }

    // Working Plan Exception Handlers

    /**
     * Update provider's working plan exceptions in memory.
     *
     * @param {number} providerId - Provider ID.
     * @param {Object} workingPlanExceptions - Updated exceptions object.
     */
    function updateProviderWorkingPlanExceptions(providerId, workingPlanExceptions) {
        for (const provider of vars('available_providers')) {
            if (Number(provider.id) === Number(providerId)) {
                provider.settings.working_plan_exceptions = JSON.stringify(workingPlanExceptions);
                break;
            }
        }
    }

    /**
     * Handle editing a working plan exception.
     *
     * @param {Object} data - Working plan exception data.
     */
    function handleEditWorkingPlanException(data) {
        const {workingPlanException, provider} = data;

        App.Components.WorkingPlanExceptionsModal.edit(workingPlanException).done((updatedException) => {
            const successCallback = (response) => {
                App.Layouts.Backend.displayNotification(lang('working_plan_exception_saved'));

                // Update the in-memory provider data
                let exceptions = JSON.parse(provider.settings.working_plan_exceptions || '[]');
                if (!Array.isArray(exceptions)) {
                    exceptions = [];
                }

                // Find and update the exception, or add if new
                const existingIndex = exceptions.findIndex((e) => e.id === updatedException.id);
                if (existingIndex >= 0) {
                    exceptions[existingIndex] = updatedException;
                } else {
                    if (response && response.id) {
                        updatedException.id = response.id;
                    }
                    exceptions.push(updatedException);
                }
                provider.settings.working_plan_exceptions = JSON.stringify(exceptions);

                $reloadAppointments.trigger('click');
            };
            App.Http.Calendar.saveWorkingPlanException(updatedException, provider.id, successCallback, null);
        });
    }

    /**
     * Handle deleting a working plan exception.
     */
    function handleDeleteWorkingPlanException() {
        const providerId = $selectFilterItem.val();
        const provider = findProvider(providerId);

        if (!provider) {
            throw new Error('Provider could not be found: ' + providerId);
        }

        const data = lastFocusedEventData.extendedProps.data;
        const exception = data.workingPlanException;

        if (!exception || !exception.id) {
            App.Layouts.Backend.displayNotification(lang('working_plan_exception_deleted'));
            $reloadAppointments.trigger('click');
            return;
        }

        const successCallback = () => {
            App.Layouts.Backend.displayNotification(lang('working_plan_exception_deleted'));

            // Update the in-memory provider data by removing the exception
            let exceptions = JSON.parse(provider.settings.working_plan_exceptions || '[]');
            if (Array.isArray(exceptions)) {
                exceptions = exceptions.filter((e) => e.id !== exception.id);
                provider.settings.working_plan_exceptions = JSON.stringify(exceptions);
            }

            $reloadAppointments.trigger('click');
        };
        App.Http.Calendar.deleteWorkingPlanException(exception.id, providerId, successCallback);
    }

    // Event Handlers - Popover Actions

    /**
     * Handle edit popover button click.
     */
    function onEditPopoverClick() {
        closePopover();

        const data = lastFocusedEventData.extendedProps.data;

        if (isWorkingPlanException(data)) {
            handleEditWorkingPlanException(data);
        } else if (!isUnavailability(data)) {
            populateAppointmentModal(data);
        } else {
            const unavailability = {
                ...data,
                start_datetime: moment(lastFocusedEventData.start).format('YYYY-MM-DD HH:mm:ss'),
                end_datetime: moment(lastFocusedEventData.end).format('YYYY-MM-DD HH:mm:ss'),
            };
            populateUnavailabilityModal(unavailability);
        }
    }

    /**
     * Handle delete popover button click.
     */
    function onDeletePopoverClick() {
        closePopover();

        const data = lastFocusedEventData.extendedProps.data;

        if (isWorkingPlanException(data)) {
            handleDeleteWorkingPlanException();
        } else if (!isUnavailability(data)) {
            handleDeleteAppointment(data.id);
        } else {
            App.Http.Calendar.deleteUnavailability(data.id).done(() => {
                $reloadAppointments.trigger('click');
            });
        }
    }

    /**
     * Show appointment deletion confirmation dialog.
     *
     * @param {number} appointmentId - Appointment ID to delete.
     */
    function handleDeleteAppointment(appointmentId) {
        App.Components.AppointmentsModal.cancelAppointment(appointmentId, () => {
            $reloadAppointments.trigger('click');
            $('#select-filter-item').trigger('caldav-conflicts-changed');
        });
    }
    // Calendar Event Callbacks

    /**
     * Handle calendar event click - show popover.
     *
     * @param {Object} info - FullCalendar event info.
     */
    function onEventClick(info) {
        const $target = $(info.el);
        closePopover();

        let $html;
        let displayEdit;
        let displayDelete;

        if ($target.hasClass('fc-calendar-external')) {
            // External layers have only a close button and never expose editing actions.
            $html = App.Utils.CalendarEventPopover.buildBlockedPeriodPopover(info);
        } else if ($target.hasClass('fc-blocked-period')) {
            // Blocked periods are read-only, only show close button
            $html = App.Utils.CalendarEventPopover.buildBlockedPeriodPopover(info);
        } else if ($target.hasClass('fc-working-plan-exception')) {
            displayEdit = $target.hasClass('fc-custom') && vars('privileges').appointments.edit ? '' : 'd-none';
            displayDelete = $target.hasClass('fc-custom') && vars('privileges').appointments.delete ? 'me-2' : 'd-none';
            $html = App.Utils.CalendarEventPopover.buildWorkingPlanExceptionPopover(info, displayEdit, displayDelete);
        } else if ($target.hasClass('fc-unavailability')) {
            const isCustom = $target.hasClass('fc-custom');
            displayEdit = isCustom && vars('privileges').appointments.edit ? '' : 'd-none';
            displayDelete = isCustom && vars('privileges').appointments.delete ? 'me-2' : 'd-none';
            $html = App.Utils.CalendarEventPopover.buildUnavailabilityPopover(info, displayEdit, displayDelete);
        } else {
            displayEdit = vars('privileges').appointments.edit ? '' : 'd-none';
            displayDelete = vars('privileges').appointments.delete ? 'me-2' : 'd-none';
            $html = App.Utils.CalendarEventPopover.buildAppointmentPopover(info, displayEdit, displayDelete);
        }

        $target.popover({
            placement: 'top',
            title: App.Utils.String.escapeHtml(info.event.title),
            content: $html,
            html: true,
            container: '#calendar',
            trigger: 'manual',
        });

        lastFocusedEventData = info.event;
        $target.popover('show');
        $popoverTarget = $target;

        // Fix popover position if too high
        const $popover = $calendarPage.find('.popover');

        if ($popover.length && $popover.position().top < 200) {
            $popover.css('top', '200px');
        }
    }

    /**
     * Handle calendar event resize.
     *
     * @param {Object} info - FullCalendar event info.
     */
    function onEventResize(info) {
        if (info.event.classNames?.includes('fc-calendar-external')) { info.revert(); return; }
        if (!vars('privileges').appointments.edit) {
            info.revert();
            App.Layouts.Backend.displayNotification(lang('no_privileges_edit_appointments'));
            return;
        }

        if ($notification.is(':visible')) {
            $notification.hide('bind');
        }

        const eventData = info.event.extendedProps.data;

        if (!isUnavailability(eventData)) {
            handleAppointmentResize(info, eventData);
        } else {
            handleUnavailabilityResize(info, eventData);
        }
    }

    /**
     * Handle appointment resize operation.
     *
     * @param {Object} info - FullCalendar resize info.
     * @param {Object} eventData - Event data.
     */
    function handleAppointmentResize(info, eventData) {
        eventData.end_datetime = moment(eventData.end_datetime)
            .add({days: info.endDelta.days, milliseconds: info.endDelta.milliseconds})
            .format('YYYY-MM-DD HH:mm:ss');

        const appointment = prepareAppointmentForSave(eventData);

        const successCallback = (notifyUsers) => {
            const undoFunction = () => {
                appointment.end_datetime = eventData.end_datetime = moment(appointment.end_datetime)
                    .add({days: -info.endDelta.days, milliseconds: -info.endDelta.milliseconds})
                    .format('YYYY-MM-DD HH:mm:ss');
                App.Http.Calendar.saveAppointment(appointment, null, null, null, notifyUsers).done(() =>
                    $notification.hide('blind'),
                );
                info.revert();
            };

            App.Layouts.Backend.displayNotification(lang('appointment_updated'), [
                {label: lang('undo'), function: undoFunction},
            ]);

            info.event.setProp('data', eventData);
        };

        showNotifyUsersDialog(appointment, successCallback, () => info.revert());
    }

    /**
     * Handle unavailability resize operation.
     *
     * @param {Object} info - FullCalendar resize info.
     * @param {Object} eventData - Event data.
     */
    function handleUnavailabilityResize(info, eventData) {
        const unavailability = {
            id: eventData.id,
            start_datetime: moment(info.event.start).format('YYYY-MM-DD HH:mm:ss'),
            end_datetime: moment(info.event.end).format('YYYY-MM-DD HH:mm:ss'),
            id_users_provider: eventData.id_users_provider,
        };

        eventData.end_datetime = unavailability.end_datetime;

        const successCallback = () => {
            const undoFunction = () => {
                unavailability.end_datetime = eventData.end_datetime = moment(unavailability.end_datetime)
                    .add({days: -info.endDelta.days, milliseconds: -info.endDelta.milliseconds})
                    .format('YYYY-MM-DD HH:mm:ss');
                App.Http.Calendar.saveUnavailability(unavailability, null, null, true).done(() =>
                    $notification.hide('blind'),
                );
                info.revert();
            };

            App.Layouts.Backend.displayNotification(lang('unavailability_updated'), [
                {label: lang('undo'), function: undoFunction},
            ]);

            info.event.setProp('data', eventData);
        };

        App.Http.Calendar.saveUnavailability(unavailability, successCallback, null, false, () => info.revert());
    }

    /**
     * Handle calendar event drop (drag and drop).
     *
     * @param {Object} info - FullCalendar event info.
     */
    function onEventDrop(info) {
        if (info.event.classNames.includes('fc-calendar-external')) { info.revert(); return; }
        if (!vars('privileges').appointments.edit) {
            info.revert();
            App.Layouts.Backend.displayNotification(lang('no_privileges_edit_appointments'));
            return;
        }

        if ($notification.is(':visible')) {
            $notification.hide('bind');
        }

        const eventData = info.event.extendedProps.data;

        if (!isUnavailability(eventData)) {
            handleAppointmentDrop(info, eventData);
        } else {
            handleUnavailabilityDrop(info, eventData);
        }
    }

    /**
     * Handle appointment drop operation.
     *
     * @param {Object} info - FullCalendar drop info.
     * @param {Object} eventData - Event data.
     */
    function handleAppointmentDrop(info, eventData) {
        const appointment = prepareAppointmentForSave(eventData);

        appointment.start_datetime = moment(appointment.start_datetime)
            .add({days: info.delta.days, milliseconds: info.delta.milliseconds})
            .format('YYYY-MM-DD HH:mm:ss');
        appointment.end_datetime = moment(appointment.end_datetime)
            .add({days: info.delta.days, milliseconds: info.delta.milliseconds})
            .format('YYYY-MM-DD HH:mm:ss');
        appointment.is_unavailability = 0;
        eventData.start_datetime = appointment.start_datetime;
        eventData.end_datetime = appointment.end_datetime;

        const successCallback = (notifyUsers) => {
            const undoFunction = () => {
                const delta = {days: -info.delta.days, milliseconds: -info.delta.milliseconds};

                appointment.start_datetime = moment(appointment.start_datetime)
                    .add(delta)
                    .format('YYYY-MM-DD HH:mm:ss');
                appointment.end_datetime = moment(appointment.end_datetime).add(delta).format('YYYY-MM-DD HH:mm:ss');
                eventData.start_datetime = appointment.start_datetime;
                eventData.end_datetime = appointment.end_datetime;
                App.Http.Calendar.saveAppointment(appointment, null, null, null, notifyUsers).done(() =>
                    $notification.hide('blind'),
                );
                info.revert();
            };
            App.Layouts.Backend.displayNotification(lang('appointment_updated'), [
                {label: lang('undo'), function: undoFunction},
            ]);
        };

        showNotifyUsersDialog(appointment, successCallback, () => info.revert());
    }

    /**
     * Handle unavailability drop operation.
     *
     * @param {Object} info - FullCalendar drop info.
     * @param {Object} eventData - Event data.
     */
    function handleUnavailabilityDrop(info, eventData) {
        const unavailability = {
            id: eventData.id,
            start_datetime: moment(info.event.start).format('YYYY-MM-DD HH:mm:ss'),
            end_datetime: moment(info.event.end).format('YYYY-MM-DD HH:mm:ss'),
            id_users_provider: eventData.id_users_provider,
        };

        const successCallback = () => {
            const undoFunction = () => {
                const delta = {days: -info.delta.days, milliseconds: -info.delta.milliseconds};
                unavailability.start_datetime = moment(unavailability.start_datetime)
                    .add(delta)
                    .format('YYYY-MM-DD HH:mm:ss');
                unavailability.end_datetime = moment(unavailability.end_datetime)
                    .add(delta)
                    .format('YYYY-MM-DD HH:mm:ss');
                unavailability.is_unavailability = 1;
                eventData.start_datetime = unavailability.start_datetime;
                eventData.end_datetime = unavailability.end_datetime;
                App.Http.Calendar.saveUnavailability(unavailability, null, null, true).done(() =>
                    $notification.hide('blind'),
                );
                info.revert();
            };

            App.Layouts.Backend.displayNotification(lang('unavailability_updated'), [
                {label: lang('undo'), function: undoFunction},
            ]);
        };

        App.Http.Calendar.saveUnavailability(unavailability, successCallback, null, false, () => info.revert());
    }

    /**
     * Prepare appointment object for saving (remove related data).
     *
     * @param {Object} eventData - Event data object.
     * @returns {Object} Clean appointment object.
     */
    function prepareAppointmentForSave(eventData) {
        const appointment = {...eventData};

        appointment.is_unavailability = Number(appointment.is_unavailability);

        delete appointment.customer;
        delete appointment.provider;
        delete appointment.service;
        return appointment;
    }

    /**
     * Show dialog asking whether to notify users.
     *
     * @param {Object} appointment - Appointment data.
     * @param {Function} successCallback - Callback on success.
     * @param {Function} revertCallback - Callback to revert changes.
     */
    function showNotifyUsersDialog(appointment, successCallback, revertCallback) {
        App.Utils.Message.show(lang('appointment_update'), lang('notify_users_on_update_question'), [
            {
                text: lang('no'),
                click: (event, messageModal) => {
                    messageModal.hide();
                    App.Http.Calendar.saveAppointmentWithConflictHandling(
                        appointment,
                        null,
                        () => successCallback(false),
                        null,
                        false,
                        revertCallback,
                    );
                },
            },
            {
                text: lang('yes'),
                click: (event, messageModal) => {
                    messageModal.hide();
                    App.Http.Calendar.saveAppointmentWithConflictHandling(
                        appointment,
                        null,
                        () => successCallback(true),
                        null,
                        true,
                        revertCallback,
                    );
                },
            },
        ]);
    }

    /**
     * Handle calendar date click.
     *
     * @param {Object} info - FullCalendar click info.
     */
    function onDateClick(info) {
        if (info.allDay) {
            fullCalendar.changeView('timeGridDay');
            fullCalendar.gotoDate(info.date);
        }
    }

    /**
     * Handle calendar selection (drag to create).
     *
     * @param {Object} info - FullCalendar selection info.
     */
    function onSelect(info) {
        if (info.allDay) return;

        const buttons = [
            {
                text: lang('unavailability'),
                click: (event, messageModal) => {
                    $('#insert-unavailability').trigger('click');
                    const $providerSelect = $('#unavailability-provider');
                    if (isProviderFilter()) {
                        $providerSelect.val($selectFilterItem.val());
                    } else {
                        $providerSelect.find('option:first').prop('selected', true);
                    }
                    $providerSelect.trigger('change');
                    App.Utils.UI.setDateTimePickerValue($('#unavailability-start'), info.start);
                    App.Utils.UI.setDateTimePickerValue($('#unavailability-end'), info.end);
                    messageModal.hide();
                },
            },
            {
                text: lang('appointment'),
                click: (event, messageModal) => {
                    $('#insert-appointment').trigger('click');
                    preselectServiceAndProvider();
                    App.Utils.UI.setDateTimePickerValue($('#start-datetime'), info.start);
                    App.Utils.UI.setDateTimePickerValue(
                        $('#end-datetime'),
                        App.Pages.Calendar.getSelectionEndDate(info),
                    );
                    messageModal.hide();
                },
            },
        ];

        App.Utils.Message.show(lang('add_new_event'), lang('what_kind_of_event'), buttons);

        $('#message-modal .modal-footer')
            .addClass('justify-content-between')
            .find('.btn')
            .css('width', 'calc(50% - 10px)');

        fullCalendar.unselect();

        return false;
    }

    /**
     * Preselect service and provider based on current filter.
     */
    function preselectServiceAndProvider() {
        const $serviceSelect = $appointmentsModal.find('#select-service');
        const $providerSelect = $appointmentsModal.find('#select-provider');

        if (isProviderFilter()) {
            const provider = findProvider($selectFilterItem.val());
            if (provider) {
                const service = vars('available_services').find((s) => provider.services.indexOf(s.id) !== -1);
                if (service) {
                    $serviceSelect.val(service.id);
                }
            }

            if (!$serviceSelect.val()) {
                $serviceSelect.find('option:first').prop('selected', true);
            }

            $serviceSelect.trigger('change');

            if (provider) {
                $providerSelect.val(provider.id);
            }

            if (!$providerSelect.val()) {
                $providerSelect.find('option:first').prop('selected', true);
            }

            $providerSelect.trigger('change');
        } else {
            const service = findService($selectFilterItem.val());

            if (service) {
                $serviceSelect.val(service.id).trigger('change');
            }
        }
    }

    /**
     * Handle calendar window resize.
     */
    function onWindowResize() {
        const height = getCalendarHeight();
        if (height !== fullCalendar.getOption('height')) fullCalendar.setOption('height', height);
        requestAnimationFrame(fitScale);
    }

    /**
     * Handle calendar dates change (view render).
     */
    function onDatesSet() {
        requestAnimationFrame(fitScale);
        if (!$selectFilterItem.val()) return;

        refreshCalendarAppointments(
            $calendar,
            $selectFilterItem.val(),
            getSelectedFilterType(),
            fullCalendar.view.activeStart,
            fullCalendar.view.activeEnd,
        );

        $(window).trigger('resize');

        // Close all open popovers
        $('.close-popover').each(() => closePopover());

        // Initialize new popovers
        $('.fv-events').each((index, el) => $(el).popover());
    }

    // Calendar Event Source Management

    /**
     * Refresh calendar appointments from server.
     *
     * @param {jQuery} $calendar - Calendar element.
     * @param {string} recordId - Selected filter ID.
     * @param {string} filterType - Filter type constant.
     * @param {Date} startDate - View start date.
     * @param {Date} endDate - View end date.
     */
    function refreshCalendarAppointments($calendar, recordId, filterType, startDate, endDate) {
        $('#loading').css('visibility', 'hidden');

        const formattedStartDate = moment(startDate).format('YYYY-MM-DD');
        const formattedEndDate = moment(endDate).format('YYYY-MM-DD');

        const generation = ++layerGeneration;
        layerResponse = null;
        fullCalendar.getEventSources().forEach(source => source.remove());
        const status = document.getElementById('calendar-layers-status');
        if (status) status.textContent = layerLabel('Lecture des calendriers…', 'Reading calendars…');
        App.Http.Calendar.getCalendarAppointments(recordId, formattedStartDate, formattedEndDate, filterType)
            .done((response) => {
                if (generation !== layerGeneration) return;
                layerResponse = response;
                layerRecordId = recordId;
                renderCalendarLayers();
            })
            .fail(() => {
                if (generation === layerGeneration && status) status.textContent = layerLabel('Lecture impossible ; aucune conclusion de disponibilité.', 'Unable to read; no availability conclusion.');
            })
            .always(() => {
                if (generation === layerGeneration) $('#loading').css('visibility', '');
            });
    }

    /**
     * Create appointment calendar events.
     *
     * @param {Array} appointments - Appointment data array.
     * @returns {Array} Calendar event objects.
     */
    function createAppointmentEvents(appointments, showBaikal = false) {
        return appointments.map((appointment) => {
            const customerName = [appointment.customer.first_name, appointment.customer.last_name]
                .filter(Boolean)
                .join(' ');

            const type =
                getSelectedFilterType() !== FILTER_TYPE_SERVICE
                    ? appointment.service.name
                    : [appointment.provider.first_name, appointment.provider.last_name].filter(Boolean).join(' ');

            const prefix = Number(appointment.owavi_local_restore) ? layerLabel('Restauré · local · ', 'Restored · local · ') : '';
            const organisation = appointment.owavi_organisation ? ' · ' + appointment.owavi_organisation : '';
            const title = prefix + (appointment.calendar_title || ('Easy!Appointments · ' + (customerName ? customerName + ' - ' + type : appointment.service.name))) + organisation;

            return {
                id: appointment.id,
                title: showBaikal && appointment.baikal_mirror ? title + ' · ' + (appointment.baikal_source_label || 'Baïkal') : title,
                classNames: ['fc-layer-easyappointments'].concat(showBaikal && appointment.baikal_mirror ? ['fc-layer-mirror'] : []),
                start: moment(appointment.start_datetime).toDate(),
                end: moment(appointment.end_datetime).toDate(),
                allDay: false,
                color: appointment.color,
                data: appointment,
                display: 'block',
            };
        });
    }

    /**
     * Create unavailability calendar events.
     *
     * @param {Array} unavailabilities - Unavailability data array.
     * @returns {Array} Calendar event objects.
     */
    function createUnavailabilityEvents(unavailabilities) {
        return unavailabilities.map((unavailability) => {
            let notes = unavailability.notes ? ' - ' + unavailability.notes : '';

            if (notes.length > 33) {
                notes = ' - ' + unavailability.notes.substring(0, 30) + '...';
            }

            return {
                title: (unavailability.calendar_source_label || 'Easy!Appointments') + ' · ' + lang('unavailability') + notes,
                start: moment(unavailability.start_datetime).toDate(),
                end: moment(unavailability.end_datetime).toDate(),
                allDay: false,
                color: EVENT_COLORS.unavailability,
                editable: true,
                className: 'fc-unavailability fc-custom fc-layer-easyappointments',
                data: unavailability,
                display: 'block',
            };
        });
    }

    /**
     * Create blocked period calendar events.
     *
     * @param {Array} blockedPeriods - Blocked period data array.
     * @returns {Array} Calendar event objects.
     */
    function createBlockedPeriodEvents(blockedPeriods) {
        if (!blockedPeriods) return [];

        return blockedPeriods.map((blockedPeriod) => ({
            title: 'Easy!Appointments · ' + blockedPeriod.name,
            start: moment(blockedPeriod.start_datetime).toDate(),
            end: moment(blockedPeriod.end_datetime).toDate(),
            allDay: true,
            backgroundColor: EVENT_COLORS.blockedPeriod,
            borderColor: EVENT_COLORS.blockedPeriod,
            textColor: '#ffffff',
            editable: false,
            className: 'fc-blocked-period fc-unavailability',
            data: blockedPeriod,
            display: 'block',
        }));
    }

    /**
     * Create working plan related events (exceptions, breaks, non-working periods).
     *
     * @param {string} recordId - Provider ID.
     * @returns {Array} Calendar event objects.
     */
    function createWorkingPlanEvents(recordId) {
        const events = [];
        const provider = findProvider(recordId);
        const workingPlan = JSON.parse(provider?.settings?.working_plan || vars('company_working_plan'));
        const rawExceptions = JSON.parse(provider?.settings?.working_plan_exceptions || '[]');

        // Convert array format to date-keyed lookup, expanding date ranges
        const workingPlanExceptions = {};
        const exceptionsMap = {}; // Maps dates to their original exception object

        if (Array.isArray(rawExceptions)) {
            rawExceptions.forEach((exception) => {
                const startDate = moment(exception.startDate);
                const endDate = moment(exception.endDate);

                while (startDate.isSameOrBefore(endDate)) {
                    const dateStr = startDate.format('YYYY-MM-DD');
                    workingPlanExceptions[dateStr] = {
                        start: exception.startTime,
                        end: exception.endTime,
                        breaks: exception.breaks || [],
                    };
                    exceptionsMap[dateStr] = exception;
                    startDate.add(1, 'day');
                }
            });
        } else {
            // Handle legacy date-keyed format
            Object.assign(workingPlanExceptions, rawExceptions);
        }

        const firstWeekdayNumber = App.Utils.Date.getWeekdayId(vars('first_weekday'));
        const sortedWorkingPlan = App.Utils.Date.sortWeekDictionary(workingPlan, firstWeekdayNumber);
        const calendarDate = moment(fullCalendar.view.currentStart).clone();
        const viewEnd = fullCalendar.view.currentEnd;

        while (calendarDate.toDate() < viewEnd) {
            const weekdayNumber = parseInt(calendarDate.format('d'));
            const weekdayName = App.Utils.Date.getWeekdayName(weekdayNumber);
            const weekdayDate = calendarDate.format('YYYY-MM-DD');

            // Apply working plan exception if exists
            if (workingPlanExceptions.hasOwnProperty(weekdayDate)) {
                const exceptionData = workingPlanExceptions[weekdayDate];
                // A non-working exception has no start/end times; treat the day as non-working.
                sortedWorkingPlan[weekdayName] = exceptionData && exceptionData.start ? exceptionData : null;
                const originalException = exceptionsMap[weekdayDate] || {
                    startDate: weekdayDate,
                    endDate: weekdayDate,
                    startTime: exceptionData?.start || null,
                    endTime: exceptionData?.end || null,
                    breaks: exceptionData?.breaks || [],
                };
                events.push(createWorkingPlanExceptionEvent(weekdayDate, exceptionData, provider, originalException));
            }

            // Handle non-working days
            if (!sortedWorkingPlan[weekdayName]) {
                events.push(createNonWorkingDayEvent(calendarDate));
                calendarDate.add(1, 'day');
                continue;
            }

            // Add before/after work unavailability
            const dayPlan = sortedWorkingPlan[weekdayName];
            events.push(...createWorkHoursUnavailability(calendarDate, dayPlan, viewEnd));

            // Add break periods
            events.push(...createBreakEvents(calendarDate, dayPlan.breaks));
            calendarDate.add(1, 'day');
        }

        return events;
    }

    /**
     * Create a working plan exception event.
     *
     * @param {string} date - Date string (YYYY-MM-DD).
     * @param {Object} exception - Exception data (start, end, breaks).
     * @param {Object} provider - Provider object.
     * @param {Object} originalException - Original exception object with date range info.
     * @returns {Object} Calendar event object.
     */
    function createWorkingPlanExceptionEvent(date, exception, provider, originalException) {
        const startTime = exception?.start || '00:00';
        const endTime = exception?.end || '00:00';

        return {
            title: lang('working_plan_exception'),
            start: moment(date + ' ' + startTime, 'YYYY-MM-DD HH:mm').toDate(),
            end: moment(date + ' ' + endTime, 'YYYY-MM-DD HH:mm')
                .add(1, 'day')
                .toDate(),
            allDay: true,
            color: EVENT_COLORS.unavailability,
            editable: false,
            className: 'fc-working-plan-exception fc-custom',
            display: 'block',
            extendedProps: {
                data: {workingPlanException: originalException, provider},
            },
        };
    }

    /**
     * Create a non-working day event.
     *
     * @param {moment.Moment} calendarDate - Calendar date moment object.
     * @returns {Object} Calendar event object.
     */
    function createNonWorkingDayEvent(calendarDate) {
        return {
            title: lang('not_working'),
            start: calendarDate.clone().toDate(),
            end: calendarDate.clone().add(1, 'day').toDate(),
            allDay: false,
            color: EVENT_COLORS.notWorking,
            editable: false,
            display: 'background',
            className: 'fc-unavailability',
        };
    }

    /**
     * Create unavailability events for before/after working hours.
     *
     * @param {moment.Moment} calendarDate - Calendar date moment object.
     * @param {Object} dayPlan - Day working plan.
     * @param {Date} viewEnd - Calendar view end date.
     * @returns {Array} Array of calendar event objects.
     */
    function createWorkHoursUnavailability(calendarDate, dayPlan, viewEnd) {
        const events = [];

        // Before work starts
        const [startHour, startMin] = dayPlan.start.split(':').map(Number);
        const workStart = calendarDate.clone().hour(startHour).minute(startMin);

        if (calendarDate.toDate() < workStart.toDate()) {
            events.push({
                title: lang('not_working'),
                start: calendarDate.clone().toDate(),
                // Reuse the already-parsed workStart rather than re-parsing dayPlan.start as a string: dayPlan.start
                // may be "HH:mm:ss" (the raw MySQL TIME format returned by working plan exceptions fetched fresh
                // from the server) rather than "HH:mm", and appending ":00" to the former produces a malformed
                // 4-segment time string.
                end: workStart.toDate(),
                allDay: false,
                color: EVENT_COLORS.notWorking,
                editable: false,
                display: 'background',
                className: 'fc-unavailability',
            });
        }

        // After work ends
        const [endHour, endMin] = dayPlan.end.split(':').map(Number);
        const workEnd = calendarDate.clone().hour(endHour).minute(endMin);

        if (viewEnd > workEnd.toDate()) {
            events.push({
                title: lang('not_working'),
                // See the comment above workStart's usage - same reasoning applies here.
                start: workEnd.toDate(),
                end: calendarDate.clone().add(1, 'day').toDate(),
                allDay: false,
                color: EVENT_COLORS.notWorking,
                editable: false,
                display: 'background',
                className: 'fc-unavailability',
            });
        }

        return events;
    }

    /**
     * Create break period events.
     *
     * @param {moment.Moment} calendarDate - Calendar date moment object.
     * @param {Array} breaks - Array of break periods.
     * @returns {Array} Array of calendar event objects.
     */
    function createBreakEvents(calendarDate, breaks) {
        if (!breaks) return [];

        const dateStr = calendarDate.format('YYYY-MM-DD');

        return breaks.map((breakPeriod) => ({
            title: lang('break'),
            start: moment(dateStr + ' ' + breakPeriod.start).toDate(),
            end: moment(dateStr + ' ' + breakPeriod.end).toDate(),
            allDay: false,
            color: EVENT_COLORS.notWorking,
            editable: false,
            display: 'background',
            className: 'fc-unavailability fc-break',
        }));
    }

    // Event Listeners

    /**
     * Add all page event listeners.
     */
    function addEventListeners() {
        restoreLayers();
        $('.calendar-layer-toggle').on('change', () => {
            closePopover();
            try { window.localStorage.setItem('EasyAppointments.CalendarLayers.v1', JSON.stringify(selectedLayers())); } catch (e) { /* optional preference */ }
            renderCalendarLayers();
        });

        // Reload button
        $reloadAppointments.on('click', () => {
            closePopover();
            refreshCalendarAppointments(
                $calendar,
                $selectFilterItem.val(),
                getSelectedFilterType(),
                fullCalendar.view.activeStart,
                fullCalendar.view.activeEnd,
            );
        });

        // Popover close button
        $calendarPage.on('click', '.close-popover', closePopover);

        // Popover edit button
        $calendarPage.on('click', '.edit-popover', onEditPopoverClick);

        // Popover delete button
        $calendarPage.on('click', '.delete-popover', onDeletePopoverClick);

        // Filter change
        $selectFilterItem.on('change', () => {
            const providerId = $selectFilterItem.val();
            const provider = findProvider(providerId);

            if (provider?.timezone) {
                $('.provider-timezone').text(vars('timezones')[provider.timezone]);
            }

            $('#insert-working-plan-exception').toggle(isProviderFilter());
            $reloadAppointments.trigger('click');
            window.localStorage.setItem('EasyAppointments.SelectFilterItem', providerId);
        });
    }

    // Initialization

    /**
     * Get date/time format settings for FullCalendar.
     *
     * @returns {Object} Format configuration object.
     */
    function getFormatSettings() {
        let columnFormat, timeFormat, slotTimeFormat;

        switch (vars('date_format')) {
            case 'DMY':
                columnFormat = 'ddd D/M';
                break;
            case 'MDY':
            case 'YMD':
                columnFormat = 'ddd M/D';
                break;
            default:
                throw new Error('Invalid date format setting: ' + vars('date_format'));
        }
        switch (vars('time_format')) {
            case 'military':
                timeFormat = 'HH:mm';
                slotTimeFormat = 'HH:mm';
                break;
            case 'regular':
                timeFormat = 'h:mm a';
                slotTimeFormat = 'h a';
                break;
            default:
                throw new Error('Invalid time format setting: ' + vars('time_format'));
        }

        return {columnFormat, timeFormat, slotTimeFormat};
    }

    /**
     * Populate the filter dropdown with providers and services.
     */
    function populateFilterDropdown() {
        $selectFilterItem.append(new Option(lang('all'), FILTER_TYPE_ALL, true, true));

        if (vars('available_providers').length > 0) {
            $('<optgroup/>', {
                label: lang('providers'),
                type: 'providers-group',
                html: vars('available_providers').map((provider) =>
                    $('<option/>', {
                        value: provider.id,
                        type: FILTER_TYPE_PROVIDER,
                        'google-sync': provider.settings.google_sync,
                        'caldav-sync': provider.settings.caldav_sync,
                        text: provider.first_name + ' ' + provider.last_name,
                    }),
                ),
            }).appendTo($selectFilterItem);
        }

        if (vars('available_services').length > 0) {
            $('<optgroup/>', {
                label: lang('services'),
                type: 'services-group',
                html: vars('available_services').map((service) =>
                    $('<option/>', {
                        value: service.id,
                        type: FILTER_TYPE_SERVICE,
                        text: service.name,
                    }),
                ),
            }).appendTo($selectFilterItem);
        }
    }

    /**
     * Initialize the calendar page.
     */
    function initialize() {
        const {columnFormat, timeFormat, slotTimeFormat} = getFormatSettings();
        prepareScale();
        const initialView = window.innerWidth < 740 ? 'timeGridDay' : 'timeGridWeek';
        const firstWeekdayNumber = App.Utils.Date.getWeekdayId(vars('first_weekday'));

        // Create FullCalendar instance
        fullCalendar = new FullCalendar.Calendar($calendar[0], {
            initialView,
            locale: vars('language_code'),
            nowIndicator: true,
            height: getCalendarHeight(),
            editable: true,
            firstDay: firstWeekdayNumber,
            ...scaleOptions[scaleInput?.value || 'all'],
            eventMinHeight: 15,
            expandRows: false,
            snapDuration: '00:15:00',
            scrollTime: scaleInput?.value === 'detail' ? '07:00:00' : '00:00:00',
            eventTimeFormat: timeFormat,
            eventTextColor: '#333',
            eventColor: EVENT_COLORS.default,
            slotLabelFormat: slotTimeFormat,
            allDayContent: lang('all_day'),
            selectable: true,
            selectMirror: true,
            themeSystem: 'bootstrap5',
            selectLongPressDelay: 100,
            headerToolbar: {
                left: 'prev,next today',
                center: 'title',
                right: 'timeGridDay,timeGridWeek,dayGridMonth',
            },
            buttonText: {
                today: lang('today'),
                day: lang('day'),
                week: lang('week'),
                month: lang('month'),
            },
            windowResize: onWindowResize,
            datesSet: onDatesSet,
            dateClick: onDateClick,
            eventClick: onEventClick,
            eventResize: onEventResize,
            eventDrop: onEventDrop,
            select: onSelect,
        });

        fullCalendar.render();

        $calendar.data('fullCalendar', fullCalendar);

        onWindowResize();

        // Setup filter dropdown
        populateFilterDropdown();

        $('#insert-working-plan-exception').hide();

        // Select provider if user is a provider
        if (vars('role_slug') === App.Layouts.Backend.DB_SLUG_PROVIDER) {
            $selectFilterItem.find('optgroup:eq(0) option[value="' + vars('user_id') + '"]').prop('selected', true);
        }

        addEventListeners();

        // Restore saved filter selection
        const savedFilter = window.localStorage.getItem('EasyAppointments.SelectFilterItem');

        if (savedFilter && $selectFilterItem.find('option[value="' + savedFilter + '"]').length) {
            $selectFilterItem.val(savedFilter).trigger('change');
        } else {
            $reloadAppointments.trigger('click');
        }

        // Display edit dialog if appointment hash provided
        if (vars('edit_appointment')) {
            populateAppointmentModal(vars('edit_appointment'));
            fullCalendar.gotoDate(moment(vars('edit_appointment').start_datetime).toDate());
        }

        // Disable actions if no filter options
        if (!$selectFilterItem.find('option').length) {
            $('#calendar-actions button').prop('disabled', true);
        }

        // Auto-refresh every 60 seconds
        setInterval(() => {
            if ($('.popover').length || App.Utils.CalendarSync.isCurrentlySyncing()) {
                return;
            }

            refreshCalendarAppointments(
                $calendar,
                $selectFilterItem.val(),
                getSelectedFilterType(),
                fullCalendar.view.activeStart,
                fullCalendar.view.activeEnd,
            );
        }, 60000);
    }

    // Public API

    return {
        initialize,
        FILTER_TYPE_ALL,
        FILTER_TYPE_PROVIDER,
        FILTER_TYPE_SERVICE,
    };
})();
