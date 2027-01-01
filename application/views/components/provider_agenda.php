<?php
$fr = config('language') === 'french';
$t = static fn($f,$e) => $fr ? $f : $e;
$bulk = session('role_slug') === DB_SLUG_ADMIN && can('edit', PRIV_SYSTEM_SETTINGS)
    && can('delete', PRIV_APPOINTMENTS) && can('delete', PRIV_CUSTOMERS);
?>
<section id="rdv-list" hidden aria-labelledby="rdv-heading" data-fr="<?= (int)$fr ?>" data-edit="<?= (int)can('edit', PRIV_APPOINTMENTS) ?>">
    <header class="rdv-header">
        <div><button id="rdv-back" class="btn btn-link" type="button"><i class="fas fa-arrow-left me-2" aria-hidden="true"></i><?= $t('Retour à l’agenda','Back to calendar') ?></button>
            <h1 id="rdv-heading" tabindex="-1"><?= $t('Liste des rendez-vous','Appointment list') ?></h1></div>
        <label for="rdv-provider"><?= lang('provider') ?>
            <select id="rdv-provider" class="form-select mt-1">
                <option value=""><?= $t('Sélectionnez un prestataire','Choose a provider') ?></option>
                <?php foreach (vars('list_providers') as $p): ?>
                    <option value="<?= (int)$p['id'] ?>"><?= e($p['label']) ?> · n° <?= (int)$p['id'] ?></option>
                <?php endforeach; ?>
            </select>
        </label>
    </header>
    <div class="rdv-filters">
        <div class="rdv-periods" role="group" aria-label="<?= $t('Période','Period') ?>">
            <?php foreach (['all'=>$t('Tous','All'), 'future'=>$t('À venir','Upcoming'), 'past'=>$t('Historique','History')] as $value=>$label): ?>
                <button type="button" class="btn" aria-pressed="<?= $value==='all'?'true':'false' ?>" data-period="<?= $value ?>"><?= $label ?> <span id="rdv-count-<?= $value ?>"></span></button>
            <?php endforeach; ?>
        </div>
        <label class="rdv-find"><i class="fas fa-search" aria-hidden="true"></i>
            <input id="rdv-search" class="form-control" type="search" maxlength="100" autocomplete="off"
            aria-label="<?= $t('Rechercher un rendez-vous','Search appointments') ?>" placeholder="<?= $t('Client, prestation, organisation ou n°','Customer, service, company or ID') ?>"></label>
        <button id="rdv-refresh" type="button" class="btn btn-light" aria-label="<?= $t('Actualiser','Refresh') ?>"><i class="fas fa-sync" aria-hidden="true"></i></button>
    </div>
    <div id="rdv-feedback" tabindex="-1" role="status" hidden></div>
    <p id="rdv-status" class="mb-2" role="status"></p>
    <div id="rdv-results"></div>
    <nav id="rdv-pages" hidden aria-label="Pagination">
        <button id="rdv-prev" type="button" class="btn btn-outline-primary"><?= $t('Précédent','Previous') ?></button>
        <span id="rdv-position"></span>
        <button id="rdv-next" type="button" class="btn btn-outline-primary"><?= $t('Suivant','Next') ?></button>
    </nav>
    <?php if ($bulk): ?>
    <aside id="rdv-danger" hidden>
        <div><h2><i class="fas fa-triangle-exclamation me-2" aria-hidden="true"></i><?= $t('Zone de danger','Danger zone') ?></h2>
            <p><?= $t('Tous les rendez-vous EA du prestataire, y compris ceux masqués par les filtres. Les fiches clients, indisponibilités et événements externes sont conservés.',
                'All EA appointments for this provider, including filtered rows. Customer records, blocked times and external events are preserved.') ?></p>
            <a href="<?= e(site_url('data_maintenance')) ?>#customer-archive"><?= $t('Exporter une sauvegarde','Export a backup') ?></a>
        </div>
        <button id="rdv-clear" type="button" class="btn btn-danger btn-lg" disabled><i class="fas fa-trash-can me-2" aria-hidden="true"></i><?= $t('Vider l’agenda','Clear calendar') ?></button>
    </aside>
    <dialog id="rdv-review" aria-labelledby="rdv-review-title" aria-describedby="rdv-warning">
        <h2 id="rdv-review-title"><?= $t('Vider cet agenda ?','Clear this calendar?') ?></h2>
        <p id="rdv-owner"></p>
        <div class="rdv-summary">
            <div><strong id="rdv-prior"></strong><?= $t('Déjà commencés','Already started') ?></div>
            <div><strong id="rdv-future"></strong><?= $t('À venir','Upcoming') ?></div>
            <div><strong id="rdv-kept"></strong><?= $t('Protégés','Protected') ?></div>
        </div>
        <p id="rdv-warning"><?= $t('Cette action irréversible couvre toutes les pages, même les rendez-vous masqués par les filtres. La synchronisation retirera les copies Baïkal vérifiées des rendez-vous supprimés, passés comme futurs. Seuls les rendez-vous à venir déclenchent un e-mail d’annulation.',
            'This irreversible action affects all pages, including filtered appointments. Sync will remove verified Baikal copies of deleted bookings, past and future. Only future appointments trigger cancellation emails.') ?></p>
        <p id="rdv-mail"></p>
        <div id="rdv-check">
            <label for="rdv-confirm"><?= $t('Pour confirmer, saisissez','To confirm, type') ?> <strong id="rdv-phrase"></strong></label>
            <input id="rdv-confirm" class="form-control mt-2" type="text" autocomplete="off" spellcheck="false">
        </div>
        <div id="rdv-progress" role="status" aria-live="polite"></div>
        <div class="rdv-foot">
            <button type="button" id="rdv-dismiss" class="btn btn-outline-secondary" autofocus><?= $t('Revenir à la liste','Back to list') ?></button>
            <button type="button" id="rdv-apply" class="btn btn-danger" disabled><?= $t('Supprimer les rendez-vous','Delete appointments') ?></button>
        </div>
    </dialog>
    <?php endif; ?>
</section>
