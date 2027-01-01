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
 * CalDAV Settings HTTP client.
 *
 * This module implements the CalDAV settings related HTTP requests.
 */
App.Http.CaldavSettings = (function () {
    function post(path, data) {
        return $.post(App.Utils.Url.siteUrl('caldav_settings/' + path), {
            csrf_token: vars('csrf_token'),
            ...data,
        }, null, 'json');
    }

    function status(providerId) {
        return $.getJSON(App.Utils.Url.siteUrl('caldav_settings/status'), { provider_id: providerId });
    }

    function identity(providerId, eaName, baikalName, format) {
        return post('identity', {provider_id: providerId, ea_name: eaName, baikal_name: baikalName, title_format: format});
    }
    function cancellationPolicy(providerId, enabled) {
        return post('cancellation_policy', {provider_id: providerId, enabled: enabled ? '1' : '0', confirm: enabled ? '1' : '0'});
    }
    function subscription(providerId, action) {
        return post('subscription', { provider_id: providerId, action });
    }

    function supervision(providerId, days = 30) {
        return post('supervision', { provider_id: providerId, days });
    }

    function heldInventory(providerId, page = 1) {
        return $.getJSON(App.Utils.Url.siteUrl('caldav_settings/held_inventory'), { provider_id: providerId, page });
    }

    function heldCheck(providerId, journalId) {
        return post('held_check', { provider_id: providerId, journal_id: journalId });
    }

    function discover(providerId, url, username, password) {
        return post('discover', {
            provider_id: providerId, caldav_url: url, caldav_username: username, caldav_password: password,
        });
    }

    function testSaved(providerId) {
        return post('test_saved', { provider_id: providerId });
    }

    function save(value) {
        return post('save', { caldav_settings: [{ name: 'caldav_allowed_hosts', value }] });
    }

    return { status, identity, cancellationPolicy, subscription, supervision, heldInventory, heldCheck, discover, testSaved, save };
})();
