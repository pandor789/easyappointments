<?php extend('layouts/backend_layout'); ?>
<?php section('content'); ?>
<?php $t = static fn($fr, $en) => config('language') === 'french' ? $fr : $en; ?>

<div id="caldav-settings-page" class="container backend-page py-3">
    <div class="row g-4">
        <aside class="col-lg-3"><?php component('settings_nav'); ?></aside>
        <div class="col-lg-9" id="caldav-settings">
            <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center border-bottom pb-3 mb-4">
                <div>
                    <h4 class="mb-1">Baïkal / CalDAV</h4>
                    <p class="text-muted mb-0"><?= $t('Synchronisez les rendez-vous clients ; les indisponibilités internes restent locales.', 'Sync customer appointments; internal restrictions stay local.') ?></p>
                </div>
                <a href="<?= site_url('integrations') ?>" class="btn btn-outline-secondary">
                    <i class="fas fa-chevron-left me-2"></i><?= lang('back') ?>
                </a>
            </div>

            <div id="baikal-feedback" class="alert" role="status" aria-live="polite" hidden></div>

            <div class="card mb-4">
                <div class="card-body">
                    <label class="form-label fw-semibold" for="baikal-provider"><?= $t('Prestataire', 'Provider') ?></label>
                    <select class="form-select" id="baikal-provider" <?= empty(vars('baikal_providers')) ? 'disabled' : '' ?>>
                        <?php foreach (vars('baikal_providers') as $provider): ?>
                            <option value="<?= (int) $provider['id'] ?>" <?= $provider['id'] === vars('baikal_selected_provider') ? 'selected' : '' ?>>
                                <?= e($provider['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <?php if (empty(vars('baikal_providers'))): ?>
                        <div class="form-text"><?= $t('Créez d’abord un prestataire dans les utilisateurs.', 'Create a provider in Users first.') ?></div>
                    <?php endif; ?>
                    <div class="border-top mt-3 pt-3">
                        <div class="d-flex flex-wrap gap-2 align-items-center mb-3">
                            <span id="baikal-status" class="badge text-bg-secondary"><?= $t('État inconnu', 'Status unknown') ?></span>
                            <span id="baikal-current-url" class="text-muted small text-break"></span>
                        </div>
                        <div class="row g-3">
                            <div class="col-12 col-md-6">
                                <div class="text-muted small"><?= $t('Dernière synchronisation réussie', 'Last successful sync') ?></div>
                                <strong id="baikal-last-success">—</strong>
                            </div>
                            <div class="col-6 col-md-3">
                                <div class="text-muted small"><?= $t('En attente', 'Pending') ?></div>
                                <strong id="baikal-pending">—</strong>
                            </div>
                            <div class="col-6 col-md-3">
                                <div class="text-muted small"><?= $t('Conflits', 'Conflicts') ?></div>
                                <strong id="baikal-conflicts">—</strong>
                            </div>
                        </div>
                        <div id="baikal-held-warning" class="alert alert-warning mt-3 mb-0" hidden>
                            <?= $t('Anciennes correspondances mises de côté, sans modification de Baïkal :', 'Historical mappings held without modifying Baikal:') ?>
                            <strong id="baikal-held">—</strong>.
                            <?= $t('Un contrôle manuel est nécessaire avant tout nettoyage.', 'Manual review is required before cleanup.') ?>
                        </div>
                        <div class="d-flex flex-wrap gap-2 mt-3">
                            <button id="baikal-test" type="button" class="btn btn-outline-primary" disabled>
                                <?= $t('Tester la connexion', 'Test connection') ?>
                            </button>
                            <button id="baikal-sync" type="button" class="btn btn-primary" disabled>
                                <i class="fas fa-rotate me-2"></i><?= lang('synchronize') ?>
                            </button>
                            <button id="baikal-refresh" type="button" class="btn btn-outline-secondary"><?= $t('Actualiser l’état', 'Refresh status') ?></button>
                            <a id="baikal-calendar-link" href="<?= site_url('calendar') ?>" class="btn btn-outline-secondary"><?= $t('Ouvrir le calendrier', 'Open calendar') ?></a>
                            <button id="baikal-disconnect" type="button" class="btn btn-outline-danger ms-md-auto" disabled>
                                <?= $t('Déconnecter', 'Disconnect') ?>
                            </button>
                        </div>
                        <div class="form-text"><?= $t('Le statut « configuré » ne garantit pas que le serveur répond. Le test vérifie les identifiants et la lecture CalDAV.', 'Configured does not mean online. The test verifies credentials and CalDAV read access.') ?></div>
                    </div>
                </div>
            </div>

            <form id="baikal-connection-form" method="post" class="card mb-4">
                <div class="card-body">
                    <h5 class="mb-3"><?= $t('Connexion au calendrier', 'Calendar connection') ?></h5>
                    <fieldset id="baikal-connection-fields" disabled>
                        <div class="mb-3">
                            <label for="baikal-url" class="form-label"><?= $t('Adresse CalDAV du serveur', 'Server CalDAV address') ?></label>
                            <input id="baikal-url" class="form-control" type="url" required
                                placeholder="https://caldav.example.org/baikal/dav.php/" autocomplete="off">
                            <div class="form-text"><?= $t('Adresse du serveur Baïkal ou URL complète d’un calendrier existant. Utilisez HTTPS.', 'Baikal server address or a complete calendar URL. Use HTTPS.') ?></div>
                        </div>
                        <div class="row g-3 mb-3">
                            <div class="col-md-6">
                                <label for="baikal-username" class="form-label"><?= lang('username') ?></label>
                                <input id="baikal-username" class="form-control" type="text" required autocomplete="off">
                            </div>
                            <div class="col-md-6">
                                <label for="baikal-password" class="form-label"><?= lang('password') ?></label>
                                <input id="baikal-password" class="form-control" type="password" required autocomplete="new-password">
                            </div>
                        </div>
                        <button id="baikal-discover" type="button" class="btn btn-outline-primary">
                            <i class="fas fa-search me-2"></i><?= $t('Rechercher les calendriers', 'Find calendars') ?>
                        </button>
                        <div id="baikal-choices" class="mt-3" hidden>
                            <label for="baikal-calendar" class="form-label fw-semibold"><?= $t('Choisir le calendrier', 'Choose calendar') ?></label>
                            <select id="baikal-calendar" class="form-select"></select>
                            <div id="baikal-rights" class="form-text"></div>
                        </div>
                        <hr>
                        <button id="baikal-connect" type="submit" class="btn btn-primary">
                            <?= $t('Connecter et activer la synchronisation', 'Connect and enable synchronization') ?>
                        </button>
                        <p class="form-text mb-0 mt-2"><?= $t('Un calendrier modifiable par prestataire. Les événements externes bloquent les créneaux ; ils ne sont pas transformés en rendez-vous clients. Pour changer de calendrier, déconnectez d’abord la source actuelle.', 'One writable calendar per provider. External events block time slots; they do not become customer appointments. Disconnect the current source before choosing another calendar.') ?></p>
                    </fieldset>
                </div>
            </form>

            <details class="card mb-4">
                <summary class="card-header"><?= $t('Paramètres réseau avancés', 'Advanced network settings') ?></summary>
                <div class="card-body">
                    <label for="caldav-allowed-hosts" class="form-label"><?= lang('caldav_allowed_hosts') ?></label>
                    <textarea id="caldav-allowed-hosts" class="form-control" rows="3"><?= e(vars('baikal_allowed_hosts')) ?></textarea>
                    <div class="form-text mb-3"><?= lang('caldav_allowed_hosts_info') ?></div>
                    <button id="save-settings" type="button" class="btn btn-outline-primary"><?= lang('save') ?></button>
                </div>
            </details>
        </div>
    </div>
</div>

<?php end_section('content'); ?>
<?php section('scripts'); ?>
<script src="<?= asset_url('assets/js/http/caldav_http_client.js') ?>"></script>
<script src="<?= asset_url('assets/js/http/caldav_settings_http_client.js') ?>"></script>
<script src="<?= asset_url('assets/js/pages/caldav_settings.js') ?>"></script>
<?php end_section('scripts'); ?>
