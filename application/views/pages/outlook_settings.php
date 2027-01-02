<?php extend('layouts/backend_layout'); ?>
<?php section('content'); ?>
<?php
$t = static fn($fr, $en) => config('language') === 'french' ? $fr : $en;
$status = vars('outlook_status');
$selected = (int) vars('outlook_selected');
$security = get_instance()->security;
$csrfName = $security->get_csrf_token_name();
$csrfToken = $security->get_csrf_hash();
$feedback = vars('outlook_feedback');
$messages = [
    'connected' => $t('Calendrier connecté et premier relevé validé.', 'Calendar connected and first snapshot verified.'),
    'renamed' => $t('Nom du calendrier enregistré.', 'Calendar name saved.'),
    'rename_failed' => $t('Nom du calendrier invalide ou abonnement absent.', 'Invalid calendar name or no subscription.'),
    'refreshed' => $t('Disponibilités actualisées.', 'Busy intervals refreshed.'),
    'disconnected' => $t('Abonnement retiré. Aucun événement Outlook ou Baïkal n’a été modifié.', 'Subscription removed. No Outlook or Baikal events were changed.'),
    'connect_failed' => $t('Connexion impossible. Vérifiez le lien ICS publié (HTTPS), le réseau et le partage. La configuration précédente est conservée.', 'Could not connect. Check the published HTTPS ICS link, network and sharing. Previous setup is preserved.'),
    'refresh_failed' => $t('Actualisation impossible ou déjà en cours. Le dernier relevé valide est conservé.', 'Refresh failed or is already running. The last valid snapshot is retained.'),
    'disconnect_failed' => $t('Déconnexion impossible.', 'Could not disconnect.'),
];
?>
<div id="outlook-settings-page" class="container backend-page py-3">
    <div class="row g-4">
        <aside class="col-lg-3"><?php component('settings_nav'); ?></aside>
        <main class="col-lg-9">
            <div class="d-flex flex-wrap gap-2 justify-content-between align-items-center border-bottom pb-3 mb-4">
                <div>
                    <h4 class="mb-1">Microsoft Outlook / ICS</h4>
                    <p class="text-muted mb-0"><?= $t('Abonnement en lecture seule. Seuls les créneaux occupés sont utilisés.', 'Read-only subscription. Only busy intervals are used.') ?></p>
                </div>
                <a class="btn btn-outline-secondary" href="<?= site_url('integrations') ?>"><?= lang('back') ?></a>
            </div>
            <?php if (isset($messages[$feedback])): ?>
                <div class="alert <?= in_array($feedback, ['connected','refreshed','disconnected','renamed'], true) ? 'alert-success' : 'alert-warning' ?>" role="status"><?= e($messages[$feedback]) ?></div>
            <?php endif; ?>
            <form method="get" action="<?= site_url('outlook_settings') ?>" class="card card-body mb-4">
                <label class="form-label fw-semibold" for="outlook-provider"><?= $t('Organisateur', 'Organizer') ?></label>
                <div class="d-flex flex-wrap gap-2">
                    <select class="form-select flex-grow-1 w-auto" name="provider_id" id="outlook-provider" <?= !$selected ? 'disabled' : '' ?>>
                        <?php foreach (vars('outlook_providers') as $provider): ?>
                            <option value="<?= (int) $provider['id'] ?>" <?= $selected === $provider['id'] ? 'selected' : '' ?>><?= e($provider['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button class="btn btn-outline-primary" <?= !$selected ? 'disabled' : '' ?>><?= $t('Afficher', 'Show') ?></button>
                </div>
            </form>
            <?php if ($selected): ?>
                <div class="card card-body mb-4">
                    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                        <h5 class="mb-0"><?= $t('État de l’abonnement', 'Subscription status') ?></h5>
                        <?php if (!$status['enabled']): ?>
                            <span class="badge text-bg-secondary"><?= $t('Non connecté', 'Not connected') ?></span>
                        <?php elseif (!$status['fresh']): ?>
                            <span class="badge text-bg-warning"><?= $t('Disponibilités non vérifiées', 'Unverified availability') ?></span>
                        <?php else: ?>
                            <span class="badge text-bg-success"><?= $t('Relevé récent', 'Recent snapshot') ?></span>
                        <?php endif; ?>
                    </div>
                    <?php if ($status['enabled']): ?>
                        <form method="post" action="<?= site_url('outlook_settings/rename') ?>" class="mb-3">
                            <input type="hidden" name="<?= e($csrfName) ?>" value="<?= e($csrfToken) ?>">
                            <input type="hidden" name="provider_id" value="<?= $selected ?>">
                            <label class="form-label" for="outlook-calendar-name"><?= $t('Nom du calendrier affiché', 'Displayed calendar name') ?></label>
                            <div class="input-group">
                                <input class="form-control" id="outlook-calendar-name" name="calendar_name" maxlength="60" value="<?= e($status['name'] ?? 'Outlook') ?>">
                                <button class="btn btn-outline-primary"><?= $t('Enregistrer', 'Save') ?></button>
                            </div>
                        </form>
                        <div class="row g-3">
                            <div class="col-md-6"><div class="text-muted small"><?= $t('Dernière lecture réussie (UTC)', 'Last successful read (UTC)') ?></div><strong><?= e($status['last_success'] ?? '—') ?></strong></div>
                            <div class="col-md-6"><div class="text-muted small"><?= $t('Créneaux occupés consolidés', 'Merged busy intervals') ?></div><strong><?= (int) $status['interval_count'] ?></strong></div>
                            <div class="col-md-6"><div class="text-muted small"><?= $t('Dernière tentative (UTC)', 'Last attempt (UTC)') ?></div><strong><?= e($status['last_attempt'] ?? '—') ?></strong></div>
                            <div class="col-md-6"><div class="text-muted small"><?= $t('Couverture jusqu’au (UTC)', 'Coverage until (UTC)') ?></div><strong><?= e($status['covered_end'] ?? '—') ?></strong></div>
                        </div>
                        <?php if ($status['last_error']): ?><p class="text-warning mt-3 mb-0"><?= $t('Dernière actualisation en échec.', 'Last refresh failed.') ?></p><?php endif; ?>
                        <form method="post" action="<?= site_url('outlook_settings/refresh') ?>" class="mt-3">
                            <input type="hidden" name="<?= e($csrfName) ?>" value="<?= e($csrfToken) ?>">
                            <input type="hidden" name="provider_id" value="<?= $selected ?>">
                            <button class="btn btn-primary"><?= $t('Actualiser les disponibilités', 'Refresh availability') ?></button>
                        </form>
                        <p class="form-text mt-2 mb-0"><?= $t('Lecture recommandée toutes les 5 minutes. Après 20 minutes sans relevé valide, les nouveaux créneaux non vérifiés sont bloqués. Outlook peut publier les changements avec un délai.', 'Polling every five minutes is recommended. After twenty minutes without a valid snapshot, unverified new slots are blocked. Outlook publication can be delayed.') ?></p>
                    <?php endif; ?>
                </div>
                <form method="post" action="<?= site_url('outlook_settings/connect') ?>" class="card card-body mb-4" autocomplete="off">
                    <h5><?= $status['enabled'] ? $t('Remplacer le lien', 'Replace link') : $t('Connecter un calendrier Outlook', 'Connect an Outlook calendar') ?></h5>
                    <input type="hidden" name="<?= e($csrfName) ?>" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="provider_id" value="<?= $selected ?>">
                    <label class="form-label" for="outlook-ics-url"><?= $t('Lien ICS publié depuis Outlook', 'Published Outlook ICS link') ?></label>
                    <input class="form-control" type="password" id="outlook-ics-url" name="ics_url" autocomplete="new-password" maxlength="4096" required>
                    <p class="form-text"><?= $t('Collez le lien HTTPS ICS, et non le lien HTML. Ce lien donne accès au calendrier : il est confidentiel, chiffré sur le serveur et jamais réaffiché.', 'Paste the HTTPS ICS link, not an HTML link. It grants calendar access: it is confidential, encrypted on the server and never displayed again.') ?></p>
                    <div><button class="btn btn-primary"><?= $t('Vérifier et connecter', 'Verify and connect') ?></button></div>
                </form>
                <?php if ($status['enabled']): ?>
                    <form method="post" action="<?= site_url('outlook_settings/disconnect') ?>" class="card card-body">
                        <h5><?= $t('Déconnecter Outlook', 'Disconnect Outlook') ?></h5>
                        <input type="hidden" name="<?= e($csrfName) ?>" value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="provider_id" value="<?= $selected ?>">
                        <p class="form-text"><?= $t('Retire les occupations Outlook du calcul des disponibilités. Ne modifie aucun calendrier externe.', 'Removes Outlook occupancy from availability. Does not modify any external calendar.') ?></p>
                        <div class="form-check mb-3"><input type="checkbox" class="form-check-input" required name="confirm_disconnect" value="1" id="outlook-confirm"><label class="form-check-label" for="outlook-confirm"><?= $t('Confirmer le retrait de cette source', 'Confirm removing this source') ?></label></div>
                        <div><button class="btn btn-outline-danger"><?= $t('Déconnecter', 'Disconnect') ?></button></div>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
        </main>
    </div>
</div>
<?php end_section('content'); ?>
