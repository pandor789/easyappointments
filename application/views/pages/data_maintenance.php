<?php extend('layouts/backend_layout'); ?>
<?php section('content'); ?>
<?php
$fr = config('language') === 'french';
$t = static fn($f,$e) => $fr ? $f : $e;
$list_url = site_url('calendar?view=list');
?>
<div class="container backend-page py-4" id="data-maintenance" data-fr="<?= (int)$fr ?>" data-agenda="<?= e($list_url) ?>">
    <div class="row"><div class="col-sm-3"><?php component('settings_nav'); ?></div><div class="col-sm-9">
    <h3 class="mb-3"><?= $t('Gestion des données','Data maintenance') ?></h3>
    <?php if (can('view', PRIV_APPOINTMENTS)): ?>
    <section class="card p-3 p-md-4 mb-4" id="ea-reset" aria-labelledby="ea-reset-title">
        <h4 id="ea-reset-title"><?= $t('Vider les rendez-vous Easy!Appointments','Clear Easy!Appointments bookings') ?></h4>
        <p><?= $t('Tous les organisateurs, toutes les dates. Les clients, les réglages, les indisponibilités et les événements personnels restent en place.',
            'All providers and dates. Customer records, settings, blocked time and personal events are kept.') ?></p>
        <div class="d-flex align-items-center gap-3 flex-wrap">
            <button type="button" class="btn btn-outline-danger" id="reset-preview"><?= $t('Voir ce qui sera supprimé','Preview removals') ?></button>
            <a href="#customer-archive"><?= $t('Exporter une sauvegarde','Export a backup') ?></a>
        </div>
        <p tabindex="-1" id="reset-status" role="status" class="mt-3 mb-0"></p>
        <div id="reset-panel" hidden>
            <div class="row g-2 my-2 text-center">
            <?php foreach (['total'=>$t('Rendez-vous','Bookings'),'notices'=>$t('Clients à notifier','Client notices'),
                'mirrors'=>$t('Copies Baïkal à retirer','Mirrors to remove')] as $key=>$label): ?>
                <div class="col-12 col-sm-4"><div class="p-3 rounded bg-light h-100">
                    <strong class="d-block fs-4" id="reset-<?= $key ?>"></strong><?= $label ?>
                </div></div>
            <?php endforeach; ?>
            </div>
            <p id="reset-impact"></p>
            <div id="reset-details" class="mb-3"></div>
            <div id="reset-consent" hidden>
                <label id="reset-exception" class="mb-3" hidden>
                    <input type="checkbox" class="form-check-input me-2" id="reset-waive"><span id="reset-missing"></span>
                </label>
                <p class="mb-2"><strong><?= $t('Suppression irréversible.','Permanent removal.') ?></strong>
                <?= $t('Les copies Baïkal vérifiées, même anciennes, seront retirées lors de la synchronisation si elles sont inchangées. Les autres peuvent rester visibles comme créneaux occupés.',
                    'Verified Baikal copies, including older ones, will be removed on sync if unchanged. Other events may remain visible as busy time.') ?></p>
                <label for="reset-code"><?= $t('Pour confirmer, saisissez','To confirm, type') ?> <strong id="reset-phrase"></strong></label>
                <input type="text" autocomplete="off" spellcheck="false" id="reset-code" class="form-control mt-2 mb-3">
                <button id="reset-submit" type="button" disabled class="btn btn-danger me-2 mb-2"><?= $t('Vider tous les agendas EA','Clear all EA bookings') ?></button>
            </div>
            <button id="reset-close" type="button" class="btn btn-outline-secondary"><?= $t('Fermer','Close') ?></button>
        </div>
    </section>
    <?php if (can('view', PRIV_CUSTOMERS)): ?>
    <section class="card p-3 p-md-4 mb-4 border-danger" id="reset-data" aria-labelledby="purge-title">
        <h4 id="purge-title"><?= $t('Effacer les clients et les rendez-vous','Erase customers and appointments') ?></h4>
        <p><?= $t('Tous les organisateurs et toutes les dates, même si les agendas sont déjà vides. Aucun e-mail d’annulation. Les notifications restantes seront abandonnées.',
            'All providers and dates, even if the calendars are already empty. No cancellation emails. Outstanding notifications will be discarded.') ?></p>
        <div class="d-flex flex-wrap gap-3 align-items-center">
            <button type="button" class="btn btn-outline-danger" id="purge-preview" aria-controls="purge-panel"><?= $t('Prévisualiser l’effacement complet','Preview full reset') ?></button>
            <a href="#customer-archive"><?= $t('Exporter une sauvegarde','Export a backup') ?></a>
        </div>
        <p role="status" id="purge-status" tabindex="-1" class="mt-3 mb-0"></p>
        <div id="purge-panel" hidden>
            <div class="row g-2 my-3 text-center">
                <?php foreach (['customers'=>$t('Fiches clients','Customers'),'count'=>$t('Rendez-vous','Bookings'),
                    'pending'=>$t('Notifications abandonnées','Outstanding notifications')] as $key=>$label): ?>
                <div class="col-12 col-sm-4"><div class="border rounded p-2 h-100">
                    <strong class="d-block fs-4" id="purge-<?= $key ?>"></strong><?= $label ?>
                </div></div>
                <?php endforeach; ?>
            </div>
            <p id="purge-mail"></p>
            <p id="purge-dav"></p>
            <p><?= $t('Les comptes du personnel, les réglages, les indisponibilités et les événements externes sont conservés. Les consentements associés sont anonymisés. Les sauvegardes et journaux techniques restent en place.',
                'Staff accounts, settings, blocked time and external events are kept. Linked consents are anonymised. Backups and technical logs remain in place.') ?></p>
            <p class="fw-semibold text-danger"><?= $t('Effacement irréversible. Aucun nouvel e-mail ne sera envoyé. Les messages déjà transmis ne peuvent pas être rappelés.',
                'This action is irreversible. No new mail will be sent. Messages already submitted cannot be recalled.') ?></p>
            <label for="purge-code"><?= $t('Pour confirmer, saisissez','To confirm, type') ?> <strong id="purge-phrase"></strong></label>
            <input id="purge-code" type="text" autocomplete="off" spellcheck="false" class="form-control mt-2 mb-3">
            <div class="d-flex gap-2 flex-wrap">
                <button id="purge-close" type="button" class="btn btn-outline-secondary"><?= $t('Annuler','Cancel') ?></button>
                <button id="purge-submit" type="button" disabled class="btn btn-danger"><?= $t('Tout effacer sans envoi','Erase all without sending') ?></button>
            </div>
        </div>
    </section>
    <?php endif; ?>
    <section class="card p-3 p-md-4 mb-4" id="provider-directory" aria-labelledby="directory-title">
        <h4 id="directory-title"><?= $t('Rendez-vous par organisateur','Appointments by organizer') ?></h4>
        <p><?= $t('Ouvrez une liste pour consulter ou modifier les rendez-vous. La zone « Vider l’agenda » permet de prévisualiser les annulations sans effacer les fiches clients.',
            'Open a list to view or edit bookings. Use “Clear calendar” to preview cancellations without erasing any customer records.') ?></p>
        <div class="list-group">
        <?php foreach (vars('maintenance_providers') as $p): ?>
            <a class="list-group-item list-group-item-action d-flex flex-wrap gap-2 justify-content-between align-items-center py-3"
               data-provider="<?= $p['id'] ?>" href="<?= e($list_url.'&provider_id='.$p['id']) ?>">
                <span class="text-break"><strong><?= e($p['name']) ?></strong> · n° <?= $p['id'] ?></span>
                <span class="text-primary fw-semibold"><?= (int)$p['count'] ?> <?= $t('rendez-vous','appointments') ?> · <?= $t('Voir la liste','View list') ?> →</span>
            </a>
        <?php endforeach; ?>
        <?php if (!vars('maintenance_providers')): ?>
            <p class="mb-0"><?= $t('Aucun organisateur accessible.', 'No accessible organizer.') ?></p>
        <?php endif; ?>
        </div>
    </section>
    <?php endif; ?>
    <?php component('customer_archive'); ?>
    <section class="card p-3 p-md-4 mb-3" id="erase-customers" aria-labelledby="erase-title">
        <h4 id="erase-title"><?= $t('Effacer les fiches clients','Erase customer records') ?></h4>
        <p><?= $t('Cette action irréversible concerne toutes les fiches clients. Pour annuler des rendez-vous, utilisez la liste de l’organisateur. Sauvegardez vos données avant tout effacement.',
            'This irreversible action affects all customer records. To cancel bookings, use the provider list. Back up your data before erasing records.') ?></p>
        <div class="d-flex flex-wrap gap-2">
            <?php if (can('view', PRIV_APPOINTMENTS)): ?>
            <a id="maintenance-appointments" class="btn btn-primary" href="<?= e($list_url) ?>"><?= $t('Liste des rendez-vous','Appointment list') ?></a>
            <?php endif; ?>
            <button type="button" class="btn btn-outline-secondary maintenance-preview" data-kind="customers" aria-controls="maintenance-plan">
                <?= $t('Vérifier si les fiches peuvent être effacées','Check whether records can be erased') ?>
            </button>
        </div>
        <div id="maintenance-plan" class="mt-4 border-top pt-3" aria-live="polite" hidden>
            <h5 id="maintenance-title" tabindex="-1"></h5>
            <p id="maintenance-summary"></p>
            <div class="d-flex flex-wrap gap-2" id="maintenance-links"></div>
            <?php if (can('view', PRIV_APPOINTMENTS) && can('view', PRIV_CUSTOMERS)): ?>
            <button type="button" hidden id="purge-shortcut" class="btn btn-outline-danger mt-3"><?= $t('Prévisualiser l’effacement des clients et des rendez-vous sans envoi','Preview erasing customers and bookings without sending') ?></button>
            <?php endif; ?>
            <div id="maintenance-confirm-controls" hidden>
                <label for="maintenance-confirmation"><?= $t('Pour effacer ce lot de fiches, saisissez','To erase this batch of records, type') ?>
                    <strong id="maintenance-phrase"></strong></label>
                <input id="maintenance-confirmation" class="form-control my-2" autocomplete="off" disabled>
                <button id="maintenance-execute" type="button" disabled class="btn btn-danger"></button>
            </div>
        </div>
        <p id="maintenance-status" class="mt-3 mb-0" role="status"></p>
    </section>
    </div></div>
</div>
<?php end_section('content'); ?>
<?php section('scripts'); ?>
<script src="<?= asset_url('assets/js/pages/data_maintenance.js') ?>"></script>
<script src="<?= asset_url('assets/js/pages/customer_archive.js', null, false) ?>"></script>
<?php end_section('scripts'); ?>
