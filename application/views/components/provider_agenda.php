<?php
$fr = config('language') === 'french';
$t = static fn($f,$e) => $fr ? $f : $e;
$bulk = session('role_slug') === DB_SLUG_ADMIN && can('edit', PRIV_SYSTEM_SETTINGS)
    && can('delete', PRIV_APPOINTMENTS) && can('delete', PRIV_CUSTOMERS);
?>
<section id="rdv-list" <?= vars('show_list') ? '' : 'hidden' ?> aria-labelledby="rdv-heading" data-fr="<?= (int)$fr ?>" data-edit="<?= (int)can('edit', PRIV_APPOINTMENTS) ?>">
    <header class="rdv-header">
        <div><a id="rdv-back" class="btn btn-link" href="<?= e(site_url(vars('calendar_view') === CALENDAR_VIEW_TABLE ? 'calendar?view=table' : 'calendar')) ?>"><i class="fas fa-arrow-left me-2" aria-hidden="true"></i><?= $t('Retour à l’agenda','Back to calendar') ?></a>
            <?php if (session('role_slug')===DB_SLUG_ADMIN && can('view', PRIV_CUSTOMERS)): ?>
            <a class="btn btn-sm btn-outline-primary" href="<?= e(site_url('deleted_appointments')) ?>"><i class="fas fa-history me-1" aria-hidden="true"></i><?= $t('Historique des rendez-vous','Appointment history') ?></a>
            <?php endif; ?>
            <h1 id="rdv-heading" tabindex="-1"><?= $t('Liste des rendez-vous','Appointment list') ?></h1></div>
        <label for="rdv-provider"><?= lang('provider') ?>
            <select id="rdv-provider" class="form-select mt-1">
                <option value=""><?= $t('Sélectionnez un organisateur','Choose an organizer') ?></option>
                <?php foreach (vars('list_providers') as $p): ?>
                    <option value="<?= (int)$p['id'] ?>"><?= e($p['label']) ?> · n° <?= (int)$p['id'] ?></option>
                <?php endforeach; ?>
            </select>
        </label>
    </header>
    <noscript><?= $t('Activez JavaScript pour consulter les rendez-vous.', 'Enable JavaScript to view appointments.') ?></noscript>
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
    <?php if ($bulk): ?>
    <aside id="rdv-danger" hidden aria-labelledby="rdv-danger-title">
        <div><h2 id="rdv-danger-title"><i class="fas fa-triangle-exclamation me-2" aria-hidden="true"></i><?= $t('Zone de danger','Danger zone') ?></h2>
            <p><?= $t('Ce bouton ouvre un aperçu pour toutes les pages. Les filtres ne limitent pas la suppression. Les fiches clients, indisponibilités et événements externes sont conservés.',
                'Preview all pages, including filtered appointments. Customer records, blocked times and external events are preserved.') ?></p>
            <a href="<?= e(site_url('data_maintenance')) ?>#customer-archive"><?= $t('Exporter une sauvegarde','Export a backup') ?></a>
            <span aria-hidden="true"> · </span>
            <a href="<?= e(site_url('data_maintenance')) ?>#ea-reset"><?= $t('Vider tous les agendas EA','Clear all EA bookings') ?></a>
        </div>
        <button id="rdv-clear" type="button" class="btn btn-danger btn-lg" disabled><i class="fas fa-trash-can me-2" aria-hidden="true"></i><?= $t('Vider l’agenda','Clear calendar') ?></button>
    </aside>
    <?php endif; ?>
    <div id="rdv-results"></div>
    <nav id="rdv-pages" hidden aria-label="Pagination">
        <button id="rdv-prev" type="button" class="btn btn-outline-primary"><?= $t('Précédent','Previous') ?></button>
        <span id="rdv-position"></span>
        <button id="rdv-next" type="button" class="btn btn-outline-primary"><?= $t('Suivant','Next') ?></button>
    </nav>
    <?php if ($bulk): ?>
    <dialog id="rdv-review" aria-labelledby="rdv-review-title" aria-describedby="rdv-warning">
        <h2 id="rdv-review-title"><?= $t('Vider cet agenda ?','Clear this calendar?') ?></h2>
        <p id="rdv-owner"></p>
        <label for="rdv-mode" class="fw-semibold"><?= $t('Rendez-vous à supprimer','Bookings to remove') ?></label>
        <select id="rdv-mode" class="form-select my-2">
            <option value="standard"><?= $t('Rendez-vous non protégés','Unprotected bookings') ?></option>
            <option value="protected"><?= $t('Protégés uniquement · suppression locale','Protected only · local removal') ?></option>
            <option value="all"><?= $t('Tous les rendez-vous, y compris les protégés','All bookings, including protected') ?></option>
        </select>
        <div class="rdv-summary">
            <div><strong id="rdv-prior"></strong><?= $t('Déjà commencés','Already started') ?></div>
            <div><strong id="rdv-future"></strong><?= $t('À venir','Upcoming') ?></div>
            <div><strong id="rdv-kept"></strong><?= $t('Protégés conservés','Protected and kept') ?></div>
        </div>
        <p id="rdv-warning"><?= $t('Action irréversible sur toutes les pages. Les filtres changent uniquement l’affichage. Seules les copies Baïkal vérifiées indiquées dans le détail sont à retirer lors de la synchronisation.',
            'Irreversible across all pages. Filters only change the display. Only the marked verified Baikal copies are scheduled for removal during sync.') ?></p>
        <div class="rdv-audit-head">
            <label for="rdv-scope"><?= $t('Détail des rendez-vous','Appointment details') ?></label>
            <select id="rdv-scope" class="form-select form-select-sm">
                <option value="all"><?= $t('Tous','All') ?></option>
                <option value="missing"><?= $t('Sans e-mail valide','Missing or invalid email') ?></option>
                <option value="protected"><?= $t('Protégés','Protected') ?></option>
                <option value="selected"><?= $t('Sélectionnés','Selected') ?></option>
            </select>
        </div>
        <div id="rdv-audit" tabindex="0" role="region" aria-labelledby="rdv-owner"></div>
        <div id="rdv-fix" hidden>
            <p id="rdv-fix-note"></p>
            <label for="rdv-fix-input"><?= $t('Pour rétablir uniquement le lien local, saisissez','To restore only the local link, enter') ?> <strong id="rdv-fix-phrase"></strong></label>
            <input id="rdv-fix-input" class="form-control my-2" autocomplete="off">
            <button type="button" class="btn btn-primary" id="rdv-fix-apply" disabled><?= $t('Vérifier et rétablir le lien','Verify and restore link') ?></button>
            <button type="button" class="btn btn-light" id="rdv-fix-back"><?= $t('Annuler','Cancel') ?></button>
        </div>
        <label id="rdv-waiver" hidden>
            <input class="form-check-input" type="checkbox" id="rdv-include">
            <span id="rdv-waiver-text"></span>
        </label>
        <label id="rdv-exception" hidden>
            <input id="rdv-ack" type="checkbox" class="form-check-input">
            <span id="rdv-ack-text"></span>
        </label>
        <p id="rdv-mail" aria-live="polite"></p>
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
