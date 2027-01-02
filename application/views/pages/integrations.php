<?php extend('layouts/backend_layout'); ?>

<?php section('content'); ?>

<div id="integrations-page" class="container backend-page py-3">
    <div class="row">
        <div class="col-sm-3">
            <?php component('settings_nav'); ?>
        </div>
        <div id="integrations" class="col-sm-9">
            <h4 class="border-bottom py-3 mb-3 fw-light">
                <?= lang('integrations') ?>
            </h4>

            <p class="form-text text-muted mb-4">
                <?= lang('integrations_info') ?>
            </p>

            <div class="card border-primary mb-4" id="baikal-integration">
                <div class="card-body d-flex flex-column flex-md-row align-items-md-center gap-3">
                    <div class="flex-grow-1">
                        <h5 class="mb-2"><i class="fas fa-calendar-check me-2 text-primary"></i>Baïkal / CalDAV</h5>
                        <p class="mb-0 text-muted"><?= config('language') === 'french'
                            ? 'Synchronisez uniquement les rendez-vous clients. Les occupations externes bloquent les créneaux ; les indisponibilités internes restent locales.'
                            : 'Sync customer appointments only. External busy times block slots; internal restrictions stay local.' ?></p>
                    </div>
                    <?php if (can('edit', PRIV_SYSTEM_SETTINGS) && can('edit', PRIV_USERS)): ?>
                        <a href="<?= site_url('caldav_settings') ?>" class="btn btn-primary flex-shrink-0">
                            <?= lang('configure') ?>
                        </a>
                    <?php endif; ?>
                </div>
            </div>

            <div class="card border-primary mb-4" id="outlook-integration">
                <div class="card-body d-flex flex-column flex-md-row align-items-md-center gap-3">
                    <div class="flex-grow-1">
                        <h5 class="mb-2"><i class="fas fa-calendar me-2 text-primary"></i>Microsoft Outlook / ICS</h5>
                        <p class="mb-0 text-muted"><?= config('language') === 'french'
                            ? 'Abonnement en lecture seule. Déduit les occupations de vos disponibilités, sans recopier les événements dans Baïkal.'
                            : 'Read-only subscription. Excludes busy intervals from availability without copying events to Baikal.' ?></p>
                    </div>
                    <?php if (can('edit', PRIV_SYSTEM_SETTINGS) && can('edit', PRIV_USERS)): ?>
                        <a href="<?= site_url('outlook_settings') ?>" class="btn btn-primary flex-shrink-0"><?= lang('configure') ?></a>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (session('role_slug') === DB_SLUG_ADMIN && can('delete', PRIV_APPOINTMENTS) && can('delete', PRIV_CUSTOMERS)): ?>
                <div class="card mb-4">
                    <div class="card-body d-flex flex-wrap gap-3 align-items-center">
                        <div class="flex-grow-1"><h5><?= config('language') === 'french' ? 'Gestion des données LAB' : 'LAB data maintenance' ?></h5>
                        <p class="mb-0 text-muted"><?= config('language') === 'french' ? 'Prévisualiser l’annulation des rendez-vous et l’effacement des fiches clients.' : 'Preview appointment cancellations and customer erasure.' ?></p></div>
                        <a class="btn btn-outline-danger" href="<?= site_url('data_maintenance') ?>"><?= config('language') === 'french' ? 'Ouvrir' : 'Open' ?></a>
                    </div>
                </div>
            <?php endif; ?>
            <div class="card mb-4" id="google-calendar-integration">
                <div class="card-body d-flex flex-wrap gap-3 align-items-center">
                    <div class="flex-grow-1"><h5><i class="fab fa-google me-2"></i>Google Calendar</h5>
                    <p class="mb-0 text-muted"><?= config('language') === 'french' ? 'Intégration OAuth native. Alternative à Baïkal pour un organisateur. Les deux synchronisations ne peuvent pas fonctionner simultanément.' : 'Native OAuth integration. Alternative to Baikal for an organizer; not simultaneous synchronization.' ?></p></div>
                    <a class="btn btn-outline-primary" href="<?= site_url('google_calendar_settings') ?>"><?= lang('configure') ?></a>
                </div>
            </div>
            <div class="row">
                <div class="col-sm-6 mb-4">
                    <div class="card h-100">
                        <div class="card-header">
                            <h5 class="fw-light mb-0">
                                <?= lang('webhooks') ?>
                            </h5>
                        </div>
                        <div class="card-body">
                            <div class="mb-3 integration-info">
                                <small>
                                    <?= lang('webhooks_info') ?>
                                </small>
                            </div>
                        </div>
                        <div class="card-footer border-0">
                            <a href="<?= site_url('webhooks') ?>" class="btn btn-outline-primary w-100">
                                <i class="fas fa-cogs me-2"></i>
                                <?= lang('configure') ?>
                            </a>
                        </div>
                    </div>
                </div>

                <div class="col-sm-6 mb-4">
                    <div class="card h-100">
                        <div class="card-header">
                            <h5 class="fw-light mb-0">
                                <?= lang('google_analytics') ?>
                            </h5>
                        </div>
                        <div class="card-body">
                            <div class="mb-3 integration-info">
                                <small>
                                    <?= lang('google_analytics_info') ?>
                                </small>
                            </div>
                        </div>
                        <div class="card-footer border-0">
                            <a href="<?= site_url('google_analytics_settings') ?>"
                               class="btn btn-outline-primary w-100">
                                <i class="fas fa-cogs me-2"></i>
                                <?= lang('configure') ?>
                            </a>
                        </div>
                    </div>
                </div>

                <div class="col-sm-6 mb-4">
                    <div class="card h-100">
                        <div class="card-header">
                            <h5 class="fw-light mb-0">
                                <?= lang('matomo_analytics') ?>
                            </h5>
                        </div>
                        <div class="card-body">
                            <div class="mb-3 integration-info">
                                <small>
                                    <?= lang('matomo_analytics_info') ?>
                                </small>
                            </div>
                        </div>
                        <div class="card-footer border-0">
                            <a href="<?= site_url('matomo_analytics_settings') ?>"
                               class="btn btn-outline-primary w-100">
                                <i class="fas fa-cogs me-2"></i>
                                <?= lang('configure') ?>
                            </a>
                        </div>
                    </div>
                </div>

                <div class="col-sm-6 mb-4">
                    <div class="card h-100">
                        <div class="card-header">
                            <h5 class="fw-light mb-0">
                                <?= lang('api') ?>
                            </h5>
                        </div>
                        <div class="card-body">
                            <div class="mb-3 integration-info">
                                <small>
                                    <?= lang('api_info') ?>
                                </small>
                            </div>
                        </div>
                        <div class="card-footer border-0">
                            <a href="<?= site_url('api_settings') ?>" class="btn btn-outline-primary w-100">
                                <i class="fas fa-cogs me-2"></i>
                                <?= lang('configure') ?>
                            </a>
                        </div>
                    </div>
                </div>

                <div class="col-sm-6 mb-4">
                    <div class="card h-100">
                        <div class="card-header">
                            <h5 class="fw-light mb-0">
                                <?= lang('ldap') ?>
                            </h5>
                        </div>
                        <div class="card-body">
                            <div class="mb-3 integration-info">
                                <small>
                                    <?= lang('ldap_info') ?>
                                </small>
                            </div>
                        </div>
                        <div class="card-footer border-0">
                            <a href="<?= site_url('ldap_settings') ?>" class="btn btn-outline-primary w-100">
                                <i class="fas fa-cogs me-2"></i>
                                <?= lang('configure') ?>
                            </a>
                        </div>
                    </div>
                </div>


                <div class="col-sm-6 mb-4">
                    <div class="card h-100">
                        <div class="card-header">
                            <h5 class="fw-light mb-0">
                                <?= lang('jitsi') ?>
                            </h5>
                        </div>
                        <div class="card-body">
                            <div class="mb-3 integration-info">
                                <small>
                                    <?= lang('jitsi_info') ?>
                                </small>
                            </div>
                        </div>
                        <div class="card-footer border-0">
                            <a href="<?= site_url('jitsi_settings') ?>" class="btn btn-outline-primary w-100">
                                <i class="fas fa-cogs me-2"></i>
                                <?= lang('configure') ?>
                            </a>
                        </div>
                    </div>
                </div>

                <div class="col-sm-6 mb-4">
                    <div class="card h-100">
                        <div class="card-header">
                            <h5 class="fw-light mb-0">
                                <?= lang('altcha') ?>
                            </h5>
                        </div>
                        <div class="card-body">
                            <div class="mb-3 integration-info">
                                <small>
                                    <?= lang('altcha_info') ?>
                                </small>
                            </div>
                        </div>
                        <div class="card-footer border-0">
                            <a href="<?= site_url('altcha_settings') ?>" class="btn btn-outline-primary w-100">
                                <i class="fas fa-cogs me-2"></i>
                                <?= lang('configure') ?>
                            </a>
                        </div>
                    </div>
                </div>

            </div>
        </div>
    </div>
</div>

<?php end_section('content'); ?>

