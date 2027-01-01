<?php extend('layouts/backend_layout'); ?>
<?php section('content'); ?>
<?php $fr = config('language') === 'french'; ?>
<div class="container backend-page py-4" id="data-maintenance" data-fr="<?= $fr ? '1' : '0' ?>">
    <div class="row"><div class="col-sm-3"><?php component('settings_nav'); ?></div><div class="col-sm-9">
    <h3 class="mb-3"><?= $fr ? 'Gestion des données' : 'Data maintenance' ?></h3>
    <?php component('customer_archive'); ?>
    <div class="alert alert-warning"><?= $fr ? 'Actions irréversibles sur les données locales. Faites une sauvegarde LAB avant toute opération. Les événements externes, les indisponibilités et les historiques protégés ne seront jamais effacés ici.' : 'Irreversible local data actions. Back up the LAB first. External events, local restrictions and protected historical mappings are excluded.' ?></div>
    <div class="card p-3 p-md-4 mb-3">
        <h4><?= $fr ? 'Vider les rendez-vous d’un prestataire' : 'Clear a provider’s appointments' ?></h4>
        <p><?= $fr ? 'Annule tous les rendez-vous EA éligibles, par lots de 100. Les rendez-vous futurs génèrent des notifications ; les anciens n’en génèrent pas. Les miroirs Baïkal détenus sont traités par le journal de synchronisation.' : 'Cancel eligible EA appointments in batches of 100. Only future appointments generate notifications. Owned Baikal mirrors are handled by the synchronization journal.' ?></p>
        <label for="maintenance-provider" class="form-label"><?= lang('provider') ?></label>
        <select id="maintenance-provider" class="form-select mb-3"><?php foreach (vars('maintenance_providers') as $p): ?><option value="<?= (int) $p['id'] ?>"><?= e($p['name']) ?></option><?php endforeach; ?></select>
        <button type="button" class="btn btn-outline-primary mx-auto maintenance-preview" data-kind="calendar"><?= $fr ? 'Prévisualiser' : 'Preview' ?></button>
    </div>
    <div class="card p-3 p-md-4 mb-3" id="erase-customers">
        <h4><?= $fr ? 'Effacer les fiches clients' : 'Erase customer records' ?></h4>
        <p><?= $fr ? 'Disponible uniquement lorsque tous les rendez-vous sont supprimés, aucune notification non résolue ne subsiste et les réservations publiques sont désactivées. Tous les clients sont concernés ; les autres comptes sont protégés.' : 'Available only after all appointments are removed, notifications are settled, and public booking is disabled. All customers are included; other accounts are protected.' ?></p>
        <button type="button" class="btn btn-outline-primary mx-auto maintenance-preview" data-kind="customers"><?= $fr ? 'Prévisualiser' : 'Preview' ?></button>
    </div>
    <section id="maintenance-plan" class="card p-3 p-md-4 d-none" aria-live="polite">
        <h4><?= $fr ? 'Plan de traitement' : 'Action preview' ?></h4>
        <p id="maintenance-summary"></p>
        <label for="maintenance-confirmation"><?= $fr ? 'Pour confirmer ce lot, saisir exactement : ' : 'To confirm this batch, enter exactly: ' ?><strong id="maintenance-phrase"></strong></label>
        <input id="maintenance-confirmation" class="form-control my-2" autocomplete="off">
        <button id="maintenance-execute" type="button" disabled class="btn btn-danger mx-auto"><?= $fr ? 'Exécuter le lot' : 'Execute batch' ?></button>
    </section>
    <p id="maintenance-status" class="mt-3" role="status"></p>
    </div></div>
</div>
<?php end_section('content'); ?>
<?php section('scripts'); ?>
<script src="<?= asset_url('assets/js/pages/data_maintenance.js') ?>"></script>
<script src="<?= asset_url('assets/js/pages/customer_archive.js', null, false) ?>"></script>
<?php end_section('scripts'); ?>
