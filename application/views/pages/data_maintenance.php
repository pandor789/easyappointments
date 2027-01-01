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
    <section class="card p-3 p-md-4 mb-4" id="provider-directory" aria-labelledby="directory-title">
        <h4 id="directory-title"><?= $t('Rendez-vous par prestataire','Appointments by provider') ?></h4>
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
            <p class="mb-0"><?= $t('Aucun prestataire accessible.', 'No accessible provider.') ?></p>
        <?php endif; ?>
        </div>
    </section>
    <?php endif; ?>
    <?php component('customer_archive'); ?>
    <section class="card p-3 p-md-4 mb-3" id="erase-customers" aria-labelledby="erase-title">
        <h4 id="erase-title"><?= $t('Effacer les fiches clients','Erase customer records') ?></h4>
        <p><?= $t('Cette action irréversible concerne toutes les fiches clients. Pour annuler des rendez-vous, utilisez la liste du prestataire. Sauvegardez vos données avant tout effacement.',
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
