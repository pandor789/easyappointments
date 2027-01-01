<?php extend('layouts/backend_layout'); ?>

<?php section('content'); ?>

<div class="container-fluid backend-page pt-0 pb-0" id="calendar-page" <?= vars('show_list') ? 'hidden' : '' ?>
    <?php if (can('edit', PRIV_SYSTEM_SETTINGS) && can('edit', PRIV_USERS)): ?>
        data-baikal-settings-url="<?= html_escape(site_url('caldav_settings')) ?>"
    <?php endif; ?>>
    <div class="row mb-3 text-white py-3 bg-dark" id="calendar-toolbar">
        <div id="calendar-filter" class="col-lg-3">
            <div class="calendar-filter-items">
                <select id="select-filter-item"
                        class="form-select col mb-2 mb-lg-0"
                        data-tippy-content="<?= lang('select_filter_item_hint') ?>"
                        aria-label="Filter">
                    <!-- JS -->
                </select>
            </div>
        </div>

        <div class="rdv-switch">
            <a id="rdv-open" class="btn btn-primary" aria-controls="rdv-list" href="<?= e(site_url('calendar?view=list')) ?>">
                <i class="fas fa-list-ul me-2" aria-hidden="true"></i><?= config('language') === 'french' ? 'Liste des rendez-vous' : 'Appointment list' ?>
            </a>
        </div>
        <div id="calendar-actions" class="col-lg-9 text-md-end">
            <?php if (vars('calendar_view') === CALENDAR_VIEW_DEFAULT): ?>
                <button
                    id="enable-sync"
                    class="btn btn-light"
                    data-tippy-content="<?= lang('enable_appointment_sync_hint') ?>"
                    hidden>
                    <i class="fas fa-rotate me-2"></i>
                    <?= lang('enable_sync') ?>
                </button>

                <div class="btn-group" id="sync-button-group" hidden>
                    <button type="button" class="btn btn-light" id="trigger-sync"
                            data-tippy-content="<?= lang('trigger_sync_hint') ?>">
                        <i class="fas fa-rotate me-2"></i>
                        <?= lang('synchronize') ?>
                    </button>
                    <button type="button" class="btn btn-light dropdown-toggle dropdown-toggle-split"
                            data-bs-toggle="dropdown" aria-expanded="false">
                        <span class="visually-hidden">
                            Toggle Dropdown
                        </span>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end">
                        <li>
                            <a class="dropdown-item" href="#" id="disable-sync">
                                <?= lang('disable_sync') ?>
                            </a>
                        </li>
                    </ul>
                </div>
            <?php endif; ?>

            <?php if (can('add', PRIV_APPOINTMENTS)): ?>
                <div class="dropdown d-inline-block">
                    <button class="btn btn-light" type="button" data-bs-toggle="dropdown" aria-label="<?= lang('add') ?>">
                        <i class="fas fa-plus-square"></i>
                    </button>
                    <ul class="dropdown-menu">
                        <li>
                            <a class="dropdown-item" href="#" id="insert-appointment">
                                <?= lang('appointment') ?>
                            </a>
                        </li>
                        <li>
                            <a class="dropdown-item" href="#" id="insert-unavailability">
                                <?= lang('unavailability') ?>
                            </a>
                        </li>
                        <li>
                            <a class="dropdown-item" href="#"
                               id="insert-working-plan-exception" <?= session('role_slug') !== DB_SLUG_ADMIN
                                   ? 'hidden'
                                   : '' ?>>
                                <?= lang('working_plan_exception') ?>
                            </a>
                        </li>
                    </ul>
                </div>
            <?php endif; ?>

            <button aria-label="<?= lang('reload_appointments_hint') ?>" id="reload-appointments" class="btn btn-light"
                    data-tippy-content="<?= lang('reload_appointments_hint') ?>">
                <i class="fas fa-sync-alt"></i>
            </button>

            <?php if (vars('calendar_view') === CALENDAR_VIEW_DEFAULT): ?>
                <a class="btn btn-light mb-0" href="<?= site_url('calendar?view=table') ?>"
                   data-tippy-content="<?= lang('table') ?>">
                    <i class="fas fa-table"></i>
                </a>
            <?php endif; ?>

            <?php if (vars('calendar_view') === CALENDAR_VIEW_TABLE): ?>
                <a class="btn btn-light mb-0" href="<?= site_url('calendar?view=default') ?>"
                   data-tippy-content="<?= lang('default') ?>">
                    <i class="fas fa-calendar-alt"></i>
                </a>
            <?php endif; ?>

        </div>
    </div>

    <?php if (vars('calendar_view') === CALENDAR_VIEW_DEFAULT): ?>
        <?php $t = static fn($fr, $en) => config('language') === 'french' ? $fr : $en; ?>
        <section id="layer-strip" class="border rounded px-3 py-2 mb-3" aria-labelledby="calendar-layers-heading">
            <div class="d-flex flex-wrap gap-3 align-items-center">
                <label class="scale-label" for="calendar-scale">
                    <select class="form-select form-select-sm" id="calendar-scale" aria-label="<?= $t('Échelle horaire','Time scale') ?>">
                        <option value="day"><?= $t('Journée · 7 h – 21 h', 'Day · 07–21') ?></option>
                        <option value="all"><?= $t('24 heures','24 hours') ?></option>
                        <option value="detail"><?= $t('Détail · 15 min','Detail · 15 min') ?></option>
                    </select>
                </label>
                <strong id="calendar-layers-heading" class="visually-hidden"><?= $t('Calendriers affichés', 'Displayed calendars') ?></strong>
                <label class="form-check form-check-inline mb-0 d-flex gap-2 align-items-center">
                    <input type="checkbox" class="form-check-input calendar-layer-toggle mt-0" id="calendar-layer-ea" value="easyappointments" checked>
                    <span class="badge text-bg-primary">Easy!Appointments</span>
                </label>
                <label class="form-check form-check-inline mb-0 d-flex gap-2 align-items-center">
                    <input type="checkbox" class="form-check-input calendar-layer-toggle mt-0" id="calendar-layer-baikal" value="baikal" checked>
                    <span class="badge" style="background:#087f71;color:white">Baïkal</span>
                </label>
                <label class="form-check form-check-inline mb-0 d-flex gap-2 align-items-center">
                    <input type="checkbox" class="form-check-input calendar-layer-toggle mt-0" id="calendar-layer-outlook" value="outlook" checked>
                    <span class="badge" style="background:#7054a0;color:white">Outlook</span>
                </label>
                <label class="form-check form-check-inline mb-0 d-flex gap-2 align-items-center d-none" id="calendar-layer-other-label">
                    <input type="checkbox" class="form-check-input calendar-layer-toggle mt-0" id="calendar-layer-other" value="external_unknown" checked>
                    <span class="small"><?= $t('Liens non vérifiés / autres', 'Unverified / other') ?></span>
                </label>
                <?php if (can('edit', PRIV_SYSTEM_SETTINGS) && can('edit', PRIV_USERS)): ?>
            <?php if (session('role_slug')===DB_SLUG_ADMIN && can('view', PRIV_CUSTOMERS)): ?>
            <a class="btn btn-sm btn-outline-primary" href="<?= e(site_url('deleted_appointments')) ?>"><i class="fas fa-history me-1" aria-hidden="true"></i><?= $t('Historique des rendez-vous','Appointment history') ?></a>
            <?php endif; ?>
                    <a class="btn btn-sm btn-outline-secondary ms-lg-auto" href="<?= site_url('caldav_settings') ?>#ea-subscription">
                        <i class="fas fa-calendar-alt me-1"></i><?= $t('Abonnement ICS', 'ICS subscription') ?>
                    </a>
                <?php endif; ?>
            </div>
            <div id="calendar-layers-status" role="status" aria-live="polite" class="small text-muted mt-2"></div>
            <details class="layer-help"><summary><?= $t('À propos des filtres', 'About filters') ?></summary><div class="small text-muted"><?= $t('Les cases modifient uniquement l’affichage. Les indisponibilités de toutes les sources restent prises en compte pour les réservations.', 'Checkboxes change visibility only. Availability still accounts for every source.') ?></div></details>
        </section>
    <?php endif; ?>

    <div id="sync-alert" class="alert alert-danger alert-dismissible mb-3" role="alert" hidden>
        <h6 class="alert-heading">
            <i class="fas fa-triangle-exclamation me-2"></i>
            <span id="sync-alert-title"></span>
        </h6>
        <p id="sync-alert-hint" class="mb-1"></p>
        <small id="sync-alert-details" class="d-block text-muted"></small>
        <?php if (can('edit', PRIV_SYSTEM_SETTINGS)): ?>
            <a href="<?= site_url('caldav_settings') ?>" class="btn btn-sm btn-outline-danger mt-3">
                <i class="fas fa-cogs me-2"></i>
                <?= lang('configure') ?>
            </a>
        <?php endif; ?>
        <button type="button" class="btn-close" id="sync-alert-close" aria-label="<?= lang('close') ?>"></button>
    </div>

    <details id="caldav-conflict-panel" class="alert alert-warning mb-3 d-none"
             data-list-url="<?= html_escape(site_url('caldav/conflicts')) ?>"
             data-edit-url="<?= html_escape(site_url('calendar/reschedule')) ?>"
             data-edit-label="<?= config('language') === 'french' ? 'Modifier le rendez-vous' : 'Edit appointment' ?>"
             data-delete-label="<?= config('language') === 'french' ? 'Annuler / supprimer' : 'Cancel / delete appointment' ?>">
        <summary><span id="caldav-conflict-count"></span>
            <?= config('language') === 'french' ? ' conflit(s) CalDAV à traiter' : ' CalDAV conflict(s) to review' ?>
        </summary>
        <p class="mt-2 mb-1"><?= config('language') === 'french'
            ? 'Seuls les rendez-vous Easy!Appointments peuvent être replanifiés ou annulés. Les événements externes restent inchangés.'
            : 'Only Easy!Appointments appointments can be rescheduled or cancelled. External events stay unchanged.' ?></p>
        <ul class="mb-0" id="caldav-conflict-list"></ul>
    </details>

    <div id="calendar">
        <!-- Dynamically Generated Content -->
    </div>
</div>

<?php component('provider_agenda', ['list_providers'=>vars('list_providers'), 'show_list'=>vars('show_list'), 'calendar_view'=>vars('calendar_view')]); ?>
<!-- Page Components -->

<?php component('appointments_modal', [
    'available_services' => vars('available_services'),
    'appointment_status_options' => vars('appointment_status_options'),
    'timezones' => vars('timezones'),
    'require_first_name' => vars('require_first_name'),
    'require_last_name' => vars('require_last_name'),
    'require_email' => vars('require_email'),
    'require_phone_number' => vars('require_phone_number'),
    'require_address' => vars('require_address'),
    'require_city' => vars('require_city'),
    'require_zip_code' => vars('require_zip_code'),
    'require_notes' => vars('require_notes'),
]); ?>

<?php component('unavailabilities_modal', [
    'timezones' => vars('timezones'),
    'timezone' => vars('timezone'),
]); ?>

<?php component('working_plan_exceptions_modal'); ?>

<?php end_section('content'); ?>

<?php section('scripts'); ?>

<script src="<?= asset_url('assets/vendor/fullcalendar/index.global.min.js') ?>"></script>
<script src="<?= asset_url('assets/vendor/fullcalendar-moment/index.global.min.js') ?>"></script>
<script src="<?= asset_url('assets/vendor/jquery-jeditable/jquery.jeditable.min.js') ?>"></script>
<script src="<?= asset_url('assets/js/utils/ui.js') ?>"></script>
<script src="<?= asset_url('assets/js/utils/calendar_default_view.js') ?>"></script>
<script src="<?= asset_url('assets/js/utils/calendar_table_view.js') ?>"></script>
<script src="<?= asset_url('assets/js/utils/calendar_event_popover.js') ?>"></script>
<script src="<?= asset_url('assets/js/http/calendar_http_client.js') ?>"></script>
<script src="<?= asset_url('assets/js/http/customers_http_client.js') ?>"></script>
<?php if (vars('calendar_view') === CALENDAR_VIEW_DEFAULT): ?>
    <script src="<?= asset_url('assets/js/utils/calendar_sync.js') ?>"></script>
    <script src="<?= asset_url('assets/js/http/google_http_client.js') ?>"></script>
    <script src="<?= asset_url('assets/js/http/caldav_http_client.js') ?>"></script>
<?php endif; ?>
<script src="<?= asset_url('assets/js/pages/calendar.js') ?>"></script>
<script src="<?= e(asset_url('assets/js/pages/provider_agenda.js',null,false)) ?>"></script>

<?php end_section('scripts'); ?>

