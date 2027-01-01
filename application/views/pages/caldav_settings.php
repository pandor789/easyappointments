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
                            <?= $t('Ces éléments sont protégés et ne bloquent pas la synchronisation normale.', 'These entries are held and do not block normal synchronization.') ?>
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

            <section class="card mb-4" aria-labelledby="calendar-identity-heading">
                <div class="card-body">
                    <h5 id="calendar-identity-heading"><?= $t('Identité des calendriers et libellé des rendez-vous', 'Calendar identity and appointment titles') ?></h5>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label for="calendar-ea-name" class="form-label"><?= $t('Nom du calendrier Easy!Appointments', 'Easy!Appointments calendar name') ?></label>
                            <input id="calendar-ea-name" class="form-control" maxlength="60" placeholder="Easy!Appointments" disabled>
                        </div>
                        <div class="col-md-6">
                            <label for="calendar-baikal-name" class="form-label"><?= $t('Nom du calendrier Baïkal connecté', 'Connected Baikal calendar name') ?></label>
                            <input id="calendar-baikal-name" class="form-control" maxlength="60" placeholder="Baïkal" disabled>
                        </div>
                        <div class="col-md-8">
                            <label for="calendar-title-format" class="form-label"><?= $t('Titre des rendez-vous locaux et de leurs miroirs Baïkal', 'Local appointment and Baikal mirror titles') ?></label>
                            <select class="form-select" id="calendar-title-format" disabled>
                                <option value="service"><?= $t('Nom du calendrier · Service', 'Calendar name · Service') ?></option>
                                <option value="service_client"><?= $t('Nom du calendrier · Service · Client', 'Calendar name · Service · Customer') ?></option>
                                <option value="client_service"><?= $t('Nom du calendrier · Client · Service', 'Calendar name · Customer · Service') ?></option>
                                <option value="private"><?= $t('Nom du calendrier · Rendez-vous (sans détail)', 'Calendar name · Appointment (no details)') ?></option>
                            </select>
                        </div>
                        <div class="col-md-4 d-flex align-items-end"><button class="btn btn-outline-primary" type="button" id="calendar-identity-save" disabled><?= $t('Enregistrer les noms', 'Save names') ?></button></div>
                    </div>
                    <p class="form-text mb-0"><?= $t('La vue agenda change immédiatement. Les titres Baïkal changent lors des prochaines créations ou modifications normales, sans réécriture en masse. Le nom du client n’est inclus que si vous le choisissez. Le flux ICS privé reste anonymisé.', 'The calendar view changes immediately. Baikal titles change on subsequent normal saves, without bulk rewriting. Customer names are included only if selected. The private ICS feed remains anonymous.') ?></p>
                </div>
            </section>
            <section class="card mb-4" aria-labelledby="remote-cancel-heading">
                <div class="card-body">
                    <h5 id="remote-cancel-heading"><?= $t('Annulations depuis Baïkal / Thunderbird', 'Cancellations from Baikal / Thunderbird') ?></h5>
                    <p class="mb-2"><?= $t('Pour une suppression de rendez-vous depuis le calendrier Baïkal, annuler dans Easy!Appointments et notifier le client après vérification. La politique est désactivée par défaut.', 'For a deleted booking in Baikal, cancel in Easy!Appointments and notify the customer after verification. Disabled by default.') ?></p>
                    <div class="form-check">
                        <input class="form-check-input" id="remote-cancel-enabled" type="checkbox" disabled>
                        <label class="form-check-label" for="remote-cancel-enabled"><?= $t('Autoriser les annulations automatiques confirmées sur ce calendrier', 'Allow confirmed automatic cancellations on this calendar') ?></label>
                    </div>
                    <button class="btn btn-outline-primary mt-2" id="remote-cancel-save" type="button" disabled><?= $t('Appliquer la politique', 'Apply policy') ?></button>
                    <p class="form-text mb-0"><?= $t('Après activation, effectuer une synchronisation réussie avant de supprimer un rendez-vous. Deux lectures espacées d’au moins une minute sont nécessaires. Les historiques, conflits, rendez-vous passés et suppressions de plus de trois rendez-vous à la fois restent en revue manuelle. Aucune écriture distante n’est faite par cette réception. Les notifications clients doivent être actives et l’adresse du client valide. Vérifiez le SMTP et le travailleur de notifications avant activation.', 'After activation, run a successful sync before deleting an appointment. Two reads at least one minute apart are required. Historical items, conflicts, past appointments and more than three simultaneous deletions stay in manual review. Inbound handling does not write remotely. Customer notifications and a valid customer email are required. Verify SMTP and the notification worker before enabling.') ?></p>
                    <h6 class="mt-3 mb-2"><?= $t('Dernières annulations reçues et état de notification', 'Recent inbound cancellations and notification status') ?></h6>
                    <ul id="remote-cancellations-list" class="list-group list-group-flush small" aria-live="polite"></ul>
                </div>
            </section>

            <section class="card mb-4" id="ea-subscription" aria-labelledby="ea-subscription-heading">
                <div class="card-body">
                    <div class="d-flex flex-wrap gap-2 justify-content-between align-items-start">
                        <div>
                            <h5 id="ea-subscription-heading" class="mb-1"><?= $t('Abonnement ICS Easy!Appointments', 'Easy!Appointments ICS subscription') ?></h5>
                            <p class="text-muted mb-1"><?= $t('Lisez les rendez-vous de ce prestataire dans Thunderbird ou un autre agenda. Lecture seule, indépendante de Baïkal et Outlook.', 'Read this provider’s appointments in Thunderbird or another calendar. Read-only, independent of Baikal and Outlook.') ?></p>
                            <p class="small mb-2"><?= $t('Seuls les rendez-vous clients, sans noms, notes ni liens privés, sont inclus. Les blocages internes et événements externes ne sont pas publiés.', 'Only customer appointments, without names, notes or private links, are included. Internal restrictions and external events are not published.') ?></p>
                            <strong id="ea-subscription-status" class="small" role="status" aria-live="polite">—</strong>
                        </div>
                        <div class="d-flex flex-wrap gap-2">
                            <button id="ea-subscription-create" type="button" class="btn btn-outline-primary" disabled><?= $t('Créer le lien privé', 'Create private link') ?></button>
                            <button id="ea-subscription-revoke" type="button" class="btn btn-outline-danger" disabled><?= $t('Révoquer le lien', 'Revoke link') ?></button>
                        </div>
                    </div>
                    <div id="ea-subscription-link-box" class="mt-3" hidden>
                        <label for="ea-subscription-link" class="form-label fw-semibold"><?= $t('Lien à copier dans Thunderbird', 'Link to copy into Thunderbird') ?></label>
                        <div class="input-group">
                            <input type="text" id="ea-subscription-link" class="form-control" readonly autocomplete="off" spellcheck="false">
                            <button id="ea-subscription-copy" type="button" class="btn btn-outline-secondary"><?= $t('Copier', 'Copy') ?></button>
                        </div>
                        <p class="form-text"><?= $t('Ce lien est un secret d’accès. Il n’est affiché qu’à sa création. Le régénérer rend l’ancien lien inutilisable.', 'This link is an access secret. It is displayed only when issued. Regenerating invalidates the previous link.') ?></p>
                    </div>
                </div>
            </section>
            <section class="card mb-4" aria-labelledby="supervision-heading">
                <div class="card-body">
                    <div class="d-flex flex-wrap gap-3 justify-content-between align-items-start">
                        <div>
                            <h5 id="supervision-heading" class="mb-1"><?= $t('Centre de supervision des calendriers', 'Calendar supervision') ?></h5>
                            <p class="text-muted mb-0"><?= $t('Diagnostic du prestataire sélectionné, sans déclencher de synchronisation.', 'Diagnostic for the selected provider without triggering synchronization.') ?></p>
                        </div>
                        <div class="d-flex flex-wrap gap-2">
                            <select class="form-select w-auto" id="supervision-days" aria-label="<?= $t('Horizon du diagnostic', 'Diagnostic horizon') ?>">
                                <option value="7"><?= $t('7 jours', '7 days') ?></option>
                                <option value="30" selected><?= $t('30 jours', '30 days') ?></option>
                                <option value="90"><?= $t('90 jours', '90 days') ?></option>
                            </select>
                            <button id="supervision-run" class="btn btn-primary" type="button" disabled><?= $t('Lancer le diagnostic', 'Run diagnostic') ?></button>
                        </div>
                    </div>
                    <div class="row g-2 mt-3">
                        <div class="col-md-4"><div class="border rounded p-3 h-100">
                            <div class="small text-muted">Baïkal · CalDAV</div><strong id="supervision-baikal">—</strong>
                            <div class="small"><?= $t('Rendez-vous clients uniquement en sortie', 'Only customer appointments exported') ?></div>
                        </div></div>
                        <div class="col-md-4"><div class="border rounded p-3 h-100">
                            <div class="small text-muted">Outlook · ICS</div><strong id="supervision-outlook">—</strong>
                            <div class="small"><?= $t('Lecture seule · disponibilité', 'Read-only · availability') ?></div>
                            <a class="small" href="<?= site_url('outlook_settings') ?>"><?= $t('Configurer', 'Configure') ?></a>
                        </div></div>
                        <div class="col-md-4"><div class="border rounded p-3 h-100">
                            <div class="small text-muted"><?= $t('Notifications', 'Notifications') ?></div>
                            <div id="supervision-notification-policy" class="small">—</div>
                            <div id="supervision-notification-counts" class="small mt-1">—</div>
                        </div></div>
                    </div>
                    <p class="small mt-3 mb-2"><i class="fas fa-shield-alt me-1"></i><?= $t('Les plages internes, pauses et blocages Easy!Appointments restent locaux. Les événements occupés de Baïkal et Outlook empêchent une réservation.', 'Internal restrictions, breaks and blocks stay local. Busy events from Baikal and Outlook prevent booking.') ?></p>
                    <div id="supervision-results" hidden>
                        <p id="supervision-scope" class="small fw-semibold" role="status" aria-live="polite"></p>
                        <div id="supervision-summary" class="border rounded p-3 mb-3"></div>
                        <h6><?= $t('Prévisualisation des vérifications et corrections', 'Review and correction preview') ?></h6>
                        <p class="small text-muted"><?= $t('Créneaux identiques : candidats à examiner, jamais des doublons prouvés. Outlook ne conserve que des intervalles occupés fusionnés. Aucun bouton d’application ni suppression.', 'Identical slots are review candidates, never proven duplicates. Outlook retains merged busy intervals only. No apply or deletion action.') ?></p>
                        <div class="table-responsive">
                            <table class="table table-sm align-middle">
                                <thead><tr><th><?= $t('Constat', 'Finding') ?></th><th><?= $t('Premier élément', 'First record') ?></th><th><?= $t('Second élément', 'Second record') ?></th><th><?= $t('Plan proposé', 'Proposed review') ?></th></tr></thead>
                                <tbody id="supervision-findings"></tbody>
                            </table>
                        </div>
                        <button class="btn btn-outline-secondary btn-sm" type="button" id="supervision-export"><?= $t('Exporter la synthèse sans détails d’agenda', 'Export redacted summary') ?></button>
                    </div>
                </div>
            </section>

            <section class="card mb-4" aria-labelledby="held-review-heading">
                <div class="card-body">
                    <div class="d-flex flex-wrap gap-2 justify-content-between align-items-start">
                        <div>
                            <h5 id="held-review-heading" class="mb-1"><?= $t('Audit et régularisation des correspondances', 'Mapping audit and reconciliation') ?></h5>
                            <p class="text-muted mb-2"><?= $t('Inventaire local, vérification groupée, détection des doublons et prévisualisation. Aucune modification ni suppression.', 'Local inventory, grouped checks, duplicate detection and plan preview. No changes or deletions.') ?></p>
                        </div>
                        <button id="held-review-load" type="button" class="btn btn-outline-primary" disabled>
                            <i class="fas fa-search me-2"></i><?= $t('Auditer les correspondances', 'Audit mappings') ?>
                        </button>
                    </div>
                    <div id="held-review-results" hidden>
                        <div id="held-review-summary" class="small fw-semibold my-3" role="status" aria-live="polite"></div>
                        <p class="small text-muted"><?= $t('La révision Baïkal est comparée à la dernière révision connue. Une correspondance inchangée ne constitue pas une autorisation de nettoyage. Les anciennes sources ne sont jamais contactées.', 'The Baikal revision is compared with the last known revision. An unchanged mapping is not permission to clean up. Historical sources are never contacted.') ?></p>
                        <div class="d-flex flex-wrap gap-2 align-items-center mb-3">
                            <button id="held-review-all" type="button" class="btn btn-primary" disabled>
                                <i class="fas fa-search me-2"></i><?= $t('Vérifier toutes les lignes de cette page', 'Verify all rows on this page') ?>
                            </button>
                            <button id="held-review-stop" type="button" class="btn btn-outline-secondary" hidden>
                                <?= $t('Arrêter après la lecture en cours', 'Stop after the current read') ?>
                            </button>
                        </div>
                        <div id="held-review-progress" class="mb-3" role="status" aria-live="polite" hidden>
                            <progress id="held-review-progress-bar" class="w-100" max="1" value="0"></progress>
                            <div id="held-review-progress-text" class="small text-muted"></div>
                        </div>
                        <div class="border rounded p-3 mb-3 bg-light bg-opacity-10">
                            <h6><?= $t('Prévisualisation du plan de régularisation', 'Reconciliation plan preview') ?></h6>
                            <p id="held-review-plan-summary" class="small mb-2" role="status" aria-live="polite"></p>
                            <ul id="held-review-plan-groups" class="small mb-2"></ul>
                            <p class="small text-muted mb-0"><?= $t('Il s’agit uniquement de propositions à partir d’un instantané de lecture. Aucune action n’est exécutable ici. Les doublons sont comptés par correspondance, pas comme un nombre d’événements à supprimer.', 'These are proposals from a read-only snapshot. No action can be executed here. Duplicates are counted by mapping, not as events to delete.') ?></p>
                        </div>
                        <div class="table-responsive">
                            <table class="table table-sm align-middle">
                                <thead>
                                    <tr>
                                        <th scope="col"><?= $t('Correspondance', 'Mapping') ?></th>
                                        <th scope="col"><?= $t('Situation locale et doublons', 'Local evidence and duplicates') ?></th>
                                        <th scope="col"><?= $t('Vérification Baïkal', 'Baikal check') ?></th>
                                        <th scope="col"><?= $t('Traitement recommandé', 'Proposed handling') ?></th>
                                    </tr>
                                </thead>
                                <tbody id="held-review-rows"></tbody>
                            </table>
                        </div>
                        <div class="d-flex flex-wrap gap-2 align-items-center">
                            <button id="held-review-prev" type="button" class="btn btn-sm btn-outline-secondary"><?= $t('Précédent', 'Previous') ?></button>
                            <span id="held-review-page" class="small"></span>
                            <button id="held-review-next" type="button" class="btn btn-sm btn-outline-secondary"><?= $t('Suivant', 'Next') ?></button>
                            <button id="held-review-export" type="button" class="btn btn-sm btn-outline-secondary ms-md-auto"><?= $t('Exporter le rapport sans données d’agenda', 'Export report without calendar details') ?></button>
                        </div>
                    </div>
                </div>
            </section>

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
