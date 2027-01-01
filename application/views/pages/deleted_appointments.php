<?php extend('layouts/backend_layout'); ?>
<?php section('content'); ?>
<?php
$fr = config('language')==='french';
$t = static fn($f,$e) => $fr ? $f : $e;
$history = vars('history');
$labels = [
    'waiting'=>$t('En attente · aucune tentative','Queued · no attempt'),
    'verified'=>$t('Vérifié · en attente d’envoi','Verified · queued'),
    'past'=>$t('Déjà commencé · aucun envoi','Already started · no mail'),
    'no_address'=>$t('Adresse absente ou invalide · aucun envoi','No valid address · no mail'),
    'disabled'=>$t('Notifications désactivées · aucun envoi','Notifications disabled · no mail'),
    'superseded'=>$t('Envoi abandonné','Superseded'),
    'accepted'=>$t('Transmis au serveur de messagerie','Submitted to mail server'),
    'sending'=>$t('Envoi en cours','Sending'),
    'sent'=>$t('Traitement terminé · remise au client non vérifiée','Processed · customer delivery unverified'),
    'started'=>$t('Tentative sans confirmation','Unconfirmed attempt'),
    'uncertain'=>$t('Échec ou remise incertaine','Failed or uncertain'),
];
?>
<div class="container backend-page py-4" id="deleted-bookings" data-fr="<?= (int)$fr ?>">
    <a class="btn btn-link px-0 mb-2" href="<?= e(site_url('calendar')) ?>">← <?= $t('Calendrier','Calendar') ?></a>
    <div class="d-flex align-items-center gap-3 flex-wrap mb-2">
        <h3 class="mb-0"><?= $t('Historique des suppressions','Deletion history') ?></h3>
        <span class="badge rounded-pill bg-primary"><?= (int)$history['total'] ?></span>
        <a class="btn btn-light ms-auto" href="<?= e(site_url('deleted_appointments?page='.$history['page'])) ?>"><?= $t('Actualiser','Refresh') ?></a>
    </div>
    <p><?= $t('Rendez-vous EA annulés depuis Baïkal, y compris via Thunderbird. Une remise au serveur de messagerie ne garantit ni la réception ni la lecture.', 'EA bookings cancelled through Baikal, including Thunderbird. Submission to the mail server does not guarantee delivery or reading.') ?></p>
    <div id="history-result" tabindex="-1" role="status" hidden></div>
    <?php if (!$history['records']): ?>
        <p class="card p-4 text-center"><?= $t('Aucune suppression reçue de Baïkal.','No deletions received from Baikal.') ?></p>
    <?php else: ?>
    <div class="card overflow-hidden shadow-sm">
    <div class="d-none d-lg-flex row g-0 bg-light py-3 px-3 fw-semibold">
        <div class="col-lg-4"><?= $t('Rendez-vous supprimé','Deleted appointment') ?></div>
        <div class="col-lg-2"><?= $t('Suppression','Cancellation') ?></div>
        <div class="col-lg-3"><?= $t('E-mail au client','Customer email') ?></div>
        <div class="col-lg-3"><?= $t('Actions','Actions') ?></div>
    </div>
    <?php foreach ($history['records'] as $r): $id=$r['appointment_id']; $d=$r['details']; ?>
    <article class="p-3 border-top" data-booking="<?= $id ?>" data-revision="<?= e($r['revision']) ?>">
        <div class="row gy-3 gx-0 align-items-start text-break">
            <div class="col-12 col-lg-4 pe-3">
                <strong>#<?= $id ?> · <?= e($r['customer']) ?></strong>
                <div><?= e($r['provider']) ?> · <?= e($r['service']['name']??'—') ?></div>
                <?php if ($d): ?>
                <small><?= e(substr($d['start_datetime'],0,16).' – '.substr($d['end_datetime'],11,5).' · '.$d['timezone']) ?></small>
                <?php elseif ($r['restored']): ?>
                <strong class="text-success"><?= $t('Restauré','Restored') ?> #<?= (int)$r['restored'] ?></strong>
                <?php else: ?><small><?= $t('Détails non conservés','Details unavailable') ?></small><?php endif; ?>
            </div>
            <div class="col-12 col-lg-2 pe-2">
                <span>Baïkal · <?= $r['origin']==='cancelled'?$t('Annulé','Cancelled'):$t('Supprimé','Deleted') ?></span>
                <div class="small text-muted"><?= e($r['at']) ?> UTC</div>
            </div>
            <div class="col-12 col-lg-3 pe-3">
                <span class="d-lg-none fw-bold"><?= $t('E-mail au client','Customer email') ?> · </span>
                <span class="<?= $r['mail']==='accepted'?'text-success':'text-body' ?>"><?= e($labels[$r['mail']]??$t('État inconnu','Unknown')) ?></span>
                <?php if ($r['attempt']): ?><div class="small"><?= e($r['attempt']) ?> UTC</div><?php endif; ?>
                <?php if (can('edit',PRIV_SYSTEM_SETTINGS)): ?><a class="small" href="<?= e(site_url('mail_center?appointment='.$id)) ?>"><?= $t('Journal des envois','Mail log') ?></a><?php endif; ?>
            </div>
            <div class="col-12 col-lg-3 d-flex gap-2 flex-wrap">
                <?php if ($r['can_notify']): ?>
                <button type="button" class="btn btn-sm btn-outline-primary" data-open="notify" aria-controls="notify-<?= $id ?>" aria-expanded="false"><?= $t('Prévenir le client','Notify customer') ?></button>
                <?php endif; ?>
                <?php if ($r['can_restore']): ?>
                <button type="button" class="btn btn-sm btn-outline-primary" data-open="restore" aria-controls="restore-<?= $id ?>" aria-expanded="false"><?= $t('Modifier et restaurer','Edit and restore') ?></button>
                <?php endif; ?>
                <?php if (can('delete',PRIV_APPOINTMENTS)): ?>
                <button type="button" class="btn btn-sm btn-outline-danger" data-open="purge" aria-controls="purge-<?= $id ?>" aria-expanded="false"><?= $t('Effacer la trace','Erase history') ?></button>
                <?php endif; ?>
            </div>
        </div>
        <?php if ($r['can_notify']): ?>
        <form id="notify-<?= $id ?>" data-mode="notify" class="rounded bg-light p-3 mt-3" method="post" hidden>
            <p><?= $t('Envoyer l’annulation à l’adresse actuelle du client ?','Send the cancellation to the current customer address?') ?></p>
            <button type="submit" class="btn btn-primary"><?= $t('Envoyer','Send') ?></button>
            <button type="button" data-close class="btn btn-light"><?= $t('Annuler','Cancel') ?></button>
        </form>
        <?php endif; ?>
        <?php if ($r['can_restore']): ?>
        <form id="restore-<?= $id ?>" data-mode="restore" class="rounded bg-light p-3 mt-3" method="post" hidden>
            <label for="when-<?= $id ?>"><?= $t('Nouveau créneau','New start') ?> · <?= e($d['timezone']) ?> · <?= (int)$r['service']['duration'] ?> min</label>
            <input id="when-<?= $id ?>" class="form-control my-2" type="datetime-local" name="when" required value="<?= e(str_replace(' ','T',substr($d['start_datetime'],0,16))) ?>">
            <label for="notes-<?= $id ?>"><?= $t('Notes du rendez-vous','Appointment notes') ?></label>
            <textarea id="notes-<?= $id ?>" class="form-control my-2" rows="3" name="notes"><?= e($d['notes']??'') ?></textarea>
            <p><?= $t('Un nouveau rendez-vous sera créé si le créneau est disponible. L’annulation encore en attente sera abandonnée. La synchronisation et la confirmation suivront les réglages habituels.', 'A new booking will be created if the slot is available. Any queued cancellation will be retired. Normal sync and confirmation settings apply.') ?></p>
            <button type="submit" class="btn btn-primary"><?= $t('Restaurer le rendez-vous','Restore appointment') ?></button>
            <button type="button" data-close class="btn btn-light"><?= $t('Annuler','Cancel') ?></button>
        </form>
        <?php endif; ?>
        <?php if (can('delete',PRIV_APPOINTMENTS)): ?>
        <form id="purge-<?= $id ?>" data-mode="purge" class="rounded border border-danger p-3 mt-3" method="post" hidden>
            <p><?= $t('Effacer définitivement cette ligne, ses données de récupération, ses traces d’envoi et abandonner tout envoi restant pour ce numéro ? Le client, les autres rendez-vous et Baïkal restent inchangés.', 'Permanently remove this entry, its recovery data and mail log, and discard any outstanding message for this ID? The customer, other bookings and Baikal are unchanged.') ?></p>
            <button type="submit" class="btn btn-danger"><?= $t('Effacer définitivement','Erase permanently') ?> #<?= $id ?></button>
            <button type="button" data-close class="btn btn-light"><?= $t('Annuler','Cancel') ?></button>
        </form>
        <?php endif; ?>
        <p class="text-danger mt-2 mb-0" role="alert"></p>
    </article>
    <?php endforeach; ?>
    </div>
    <nav class="mt-3 d-flex justify-content-center align-items-center gap-3">
        <?php foreach ([-1,1] as $dir): $n=$history['page']+$dir; if ($n<1 || $n>$history['pages']) continue; ?>
            <a class="btn btn-light" href="<?= e(site_url('deleted_appointments?page='.$n)) ?>"><?= $dir<0?$t('Précédent','Previous'):$t('Suivant','Next') ?></a>
        <?php endforeach; ?>
        <span><?= (int)$history['page'] ?> / <?= (int)$history['pages'] ?></span>
    </nav>
    <?php endif; ?>
</div>
<?php end_section('content'); ?>
<?php section('scripts'); ?>
<script src="<?= e(asset_url('assets/js/pages/deleted_appointments.js',null,false)) ?>"></script>
<?php end_section('scripts'); ?>
