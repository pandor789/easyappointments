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
 * Calendar page.
 *
 * This module implements the functionality of the backend calendar page.
 */
App.Pages.Calendar = (function () {
    const $insertWorkingPlanException = $('#insert-working-plan-exception');

    const moment = window.moment;

    /**
     * Add the page event listeners.
     */
    function addEventListeners() {
        const $conflicts = $('#caldav-conflict-panel');
        let requestGeneration = 0;
        function refreshConflicts() {
            const generation = ++requestGeneration;
            const providerId = $('#select-filter-item').val();
            const provider = (vars('available_providers') || []).find((item) => Number(item.id) === Number(providerId));
            if (!provider || !Number(providerId) || $('#select-filter-item option:selected').attr('type') !== 'provider') {
                $conflicts.addClass('d-none');
                return;
            }
            $.getJSON($conflicts.attr('data-list-url') + '/' + encodeURIComponent(providerId))
                .done((response) => {
                    if (generation !== requestGeneration || !response.success) {
                        return;
                    }
                    const conflicts = response.conflicts || [];
                    const $list = $('#caldav-conflict-list').empty();
                    $('#caldav-conflict-count').text(conflicts.length);
                    conflicts.forEach((conflict) => {
                        const $item = $('<li>').text(
                            '#' + conflict.appointment_id + ' — ' + (conflict.start || '') +
                            ' – ' + (conflict.end || '') + ' · ' + (conflict.remote_start || '') +
                            ' – ' + (conflict.remote_end || '') + ' (' + conflict.reason + ') ',
                        );
                        if (conflict.hash) {
                            $('<a>')
                                .attr('href', $conflicts.attr('data-edit-url') + '/' + encodeURIComponent(conflict.hash))
                                .text($conflicts.attr('data-edit-label'))
                                .appendTo($item);
                            if (conflict.can_cancel && vars('privileges')?.appointments?.delete) {
                                $('<button>', {type:'button', class:'btn btn-sm btn-outline-danger ms-2 my-1'})
                                    .text($conflicts.attr('data-delete-label'))
                                    .on('click', function () {
                                        App.Components.AppointmentsModal.cancelAppointment(conflict.appointment_id, () => {
                                            $('#reload-appointments').trigger('click');
                                            refreshConflicts();
                                        }, this);
                                    }).appendTo($item);
                            }
                        }
                        $list.append($item);
                    });
                    $conflicts.toggleClass('d-none', conflicts.length === 0);
                });
        }
        $('#select-filter-item').on('change caldav-conflicts-changed', refreshConflicts);
        refreshConflicts();
        window.setInterval(refreshConflicts, 15000);

        const $calendarPage = $('#calendar-page');

        $calendarPage.on('click', '#toggle-fullscreen', (event) => {
            const $toggleFullscreen = $(event.target);
            const element = document.documentElement;
            const isFullScreen =
                document.fullScreenElement || document.mozFullScreen || document.webkitIsFullScreen || false;

            if (isFullScreen) {
                // Exit fullscreen mode.
                if (document.exitFullscreen) {
                    document.exitFullscreen();
                } else if (document.msExitFullscreen) {
                    document.msExitFullscreen();
                } else if (document.mozCancelFullScreen) {
                    document.mozCancelFullScreen();
                } else if (document.webkitExitFullscreen) {
                    document.webkitExitFullscreen();
                }

                $toggleFullscreen.removeClass('btn-success').addClass('btn-light');
            } else {
                // Switch to fullscreen mode.
                if (element.requestFullscreen) {
                    element.requestFullscreen();
                } else if (element.msRequestFullscreen) {
                    element.msRequestFullscreen();
                } else if (element.mozRequestFullScreen) {
                    element.mozRequestFullScreen();
                } else if (element.webkitRequestFullscreen) {
                    element.webkitRequestFullscreen();
                }
                $toggleFullscreen.removeClass('btn-light').addClass('btn-success');
            }
        });

        $insertWorkingPlanException.on('click', () => {
            const providerId = $('#select-filter-item').val();

            if (providerId === App.Utils.CalendarDefaultView.FILTER_TYPE_ALL) {
                return;
            }

            const provider = vars('available_providers').find((availableProvider) => {
                return Number(availableProvider.id) === Number(providerId);
            });

            if (!provider) {
                throw new Error('Provider could not be found: ' + providerId);
            }

            App.Components.WorkingPlanExceptionsModal.add().done((workingPlanException) => {
                const successCallback = (response) => {
                    App.Layouts.Backend.displayNotification(lang('working_plan_exception_saved'));

                    // Update the in-memory provider data with the new exception
                    let exceptions = JSON.parse(provider.settings.working_plan_exceptions || '[]');
                    if (!Array.isArray(exceptions)) {
                        exceptions = [];
                    }

                    // Add the new exception (with ID from response if available)
                    if (response && response.id) {
                        workingPlanException.id = response.id;
                    }
                    exceptions.push(workingPlanException);
                    provider.settings.working_plan_exceptions = JSON.stringify(exceptions);

                    $('#select-filter-item').trigger('change'); // Update the calendar.
                };

                App.Http.Calendar.saveWorkingPlanException(workingPlanException, providerId, successCallback, null);
            });
        });
    }

    /**
     * Get calendar selection end date.
     *
     * On calendar slot selection, calculate the end date based on the provided start date.
     *
     * @param {Object} info Holding the "start" and "end" props, as provided by FullCalendar.
     *
     * @return {Date}
     */
    function getSelectionEndDate(info) {
        const startMoment = moment(info.start);
        const endMoment = moment(info.end);
        const startTillEndDiff = endMoment.diff(startMoment);
        const startTillEndDuration = moment.duration(startTillEndDiff);
        const durationInMinutes = startTillEndDuration.asMinutes();
        const minDurationInMinutes = 15;

        if (durationInMinutes <= minDurationInMinutes) {
            const serviceId = $('#select-service').val();
            const service = vars('available_services').find(
                (availableService) => Number(availableService.id) === Number(serviceId),
            );

            if (service) {
                endMoment.add(service.duration - durationInMinutes, 'minutes');
            }
        }

        return endMoment.toDate();
    }

    /**
     * Initialize the module.
     *
     * This function makes the necessary initialization for the default backend calendar page.
     *
     * If this module is used in another page then this function might not be needed.
     */
    function initialize() {
        // Load and initialize the calendar view.
        if (vars('calendar_view') === 'table') {
            App.Utils.CalendarTableView.initialize();
        } else {
            App.Utils.CalendarDefaultView.initialize();
        }

        App.Pages.Calendar.addEventListeners();
    }

    document.addEventListener('DOMContentLoaded', initialize);

    return {
        addEventListeners,
        getSelectionEndDate,
    };
})();
