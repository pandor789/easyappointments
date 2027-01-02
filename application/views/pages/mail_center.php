<?php extend('layouts/backend_layout'); ?>
<?php section('content'); ?>
<?php
$fr = config('language') === 'french';
$t = static fn($f,$en) => $fr ? $f : $en;
$m = vars('mail_info');
$smtp = $m['transport'];
$counts = $m['counts'];
$labels = [
    'reset'=>$t('Effacement global','Full reset'),
    'discarded'=>$t('File vidée sans envoi','Queue cleared without sending'),
    'local_only'=>$t('Action locale · aucun envoi associé à cette ligne','Local action · no mail for this entry'),
    'local_delete'=>$t('Suppression locale','Local removal'),
    'waived'=>$t('Sans envoi · dérogation confirmée','Explicitly skipped'),
    'external'=>$t('Test externe','External test'),
    'reminder'=>$t('Rappel à 24 h','24-hour reminder'), 'stale'=>$t('Coordonnées ou horaire modifiés','Address or time changed'),
    'resend'=>$t('Renvoi de confirmation','Resent confirmation'),
    'disabled'=>$t('Notifications désactivées','Notifications off'),
    'no_address'=>$t('Adresse absente ou invalide','Missing or invalid address'),
    'customer'=>$t('Client','Customer'), 'provider'=>$t('Organisateur','Organizer'),
    'secretary'=>$t('Secrétariat','Secretary'), 'admin'=>'Admin',
    'create'=>$t('Création','Booking'), 'update'=>$t('Modification','Change'),
    'save'=>$t('Réservation','Booking'), 'delete'=>$t('Annulation','Cancellation'), 'test'=>'Test SMTP',
    'accepted'=>$t('Transmis','Submitted'), 'uncertain'=>$t('À vérifier','Check delivery'),
    'started'=>$t('Sans confirmation','Unconfirmed'), 'sending'=>$t('En cours','Sending'),
    'waiting'=>$t('En attente','Waiting'), 'verified'=>$t('Vérification en cours','Verifying'),
];
$issues = [
    'identity'=>$t('Identité SMTP indisponible. Vérifiez le provisionnement YunoHost du LAB ou sélectionnez un relais externe.','Application SMTP identity unavailable. Check provisioning or select an external relay.'),
    'locked'=>$t('Profil SMTP illisible. Saisissez de nouveau les réglages.','Cannot read the SMTP profile. Re-enter settings.'),
    'protocol'=>$t('Le transport actif est différent de SMTP.','SMTP is not the active transport.'),
    'host'=>$t('Le serveur ou le port SMTP est absent, invalide ou neutralisé.','SMTP host or port missing, invalid or disabled.'),
    'security'=>$t('Mode de chiffrement à vérifier.','Check encryption mode.'),
    'auth'=>$t('Identifiants SMTP incomplets.','SMTP credentials incomplete.'),
    'sender'=>$t('Vérifiez les adresses d’expédition et de réponse.','Check sender and reply-to addresses.'),
    'account'=>$t('Vérifiez l’adresse de votre compte.','Check your account address.'),
];
$results = [
    'identity_saved'=>$t('Test accepté par le relais. Expéditeur enregistré, tâches et notifications inchangées.','Relay accepted the test. Sender saved, tasks and notifications unchanged.'),
    'sender_domain'=>$t('Utilisez une adresse de votre domaine autorisé ou l’adresse technique proposée.','Use your permitted sender domain or the technical address shown.'),
    'activated'=>$t('Test accepté par le relais. Paramètres enregistrés. Vérifiez la réception et les tâches sélectionnées.','Relay accepted the test. Settings saved. Check your inbox and selected tasks.'),
    'workers'=>$t('Tâches enregistrées. Les changements prennent effet au prochain passage.','Tasks saved. Changes apply on the next timer tick.'),
    'sender'=>$t('Vérifiez les adresses et le nom de l’expéditeur.','Check sender name and addresses.'),
    'relay'=>$t('Vérifiez le nom du serveur, le chiffrement et les identifiants.','Check hostname, encryption and credentials.'),
    'invalid'=>$t('Configuration impossible. Réglages inchangés.','Could not save settings.'),
    'probe_failed'=>$t('Test non confirmé. Vérifiez le relais, ses identifiants et les adresses autorisées. Réglages inchangés.','Test not confirmed. Check relay, login and authorized sender. Settings unchanged.'),
    'save_failed'=>$t('Test transmis, mais enregistrement non confirmé.','Test submitted, but settings not confirmed.'),
    'unconfigured'=>$t('Testez et activez un relais pour démarrer la file.','Test and activate a relay before starting the queue.'),
    'accepted'=>$t('Test transmis au relais SMTP. Vérifiez la réception dans votre boîte.','Test submitted to SMTP. Check your inbox.'),
    'limited'=>$t('Un test a déjà été demandé. Attendez une minute entre deux essais.','Wait one minute between test requests.'),
    'uncertain'=>$t('Remise non confirmée. Vérifiez votre boîte et le relais avant un nouvel essai.','Submission unconfirmed. Verify the inbox and relay before retrying.'),
];
?>
<style>
#rdv-mail{color:#193552;overflow-wrap:anywhere;max-width:1260px}
#rdv-mail .mail-panel{border:1px solid #dce5ef;border-radius:16px;padding:clamp(12px,1.6vw,19px);background:white;margin-bottom:18px}
#rdv-mail .mail-numbers{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px;margin-bottom:18px}
#rdv-mail .mail-numbers div{padding:14px;border-radius:13px;background:#eef5ff;color:#1b5388}
#rdv-mail .mail-numbers strong{display:block;font-size:1.24rem}
#rdv-mail .mail-numbers .flag{background:#fff1df;color:#874807}
#rdv-mail h4{font-size:1.1rem;font-weight:650;margin-bottom:14px}
#rdv-mail .mail-meta{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
#rdv-mail .mail-meta b{display:block}
#rdv-mail .mail-hint{font-size:.855rem;color:#455e77}
#rdv-mail table{font-size:.9rem;white-space:nowrap;overflow-wrap:normal}
#rdv-mail .mail-state{font-weight:600;color:#087056}
#rdv-mail .mail-review{font-weight:600;color:#8f4b00}
@media(max-width:540px){#rdv-mail .mail-meta{grid-template-columns:1fr}#rdv-mail .mail-numbers div{font-size:.8rem;padding:10px}}
</style>
<div id="rdv-mail" class="container backend-page py-4">
<div class="row"><div class="col-md-3"><?php component('settings_nav'); ?></div><div class="col-md-9">
<div class="d-flex flex-wrap justify-content-center align-items-center gap-2 mb-3">
<h3 class="h5 m-0"><?= $t('Messagerie et notifications','Mail and notifications') ?></h3>
<a href="<?= e(site_url('mail_center')) ?>" class="btn btn-outline-primary btn-sm"><?= $t('Actualiser','Refresh') ?></a>
</div>
<?php if (isset($results[$m['result']])): ?>
<div id="probe-result" role="status" class="alert <?= in_array($m['result'],['accepted','activated','identity_saved','workers'],true)?'alert-success':'alert-warning' ?>"><?= $results[$m['result']] ?></div>
<?php endif; ?>
<div class="mail-numbers">
<div><strong><?= (int)($counts['waiting']??0) ?></strong><?= $labels['waiting'] ?></div>
<div><strong><?= (int)($counts['verified']??0)+(int)($counts['sending']??0) ?></strong><?= $t('En traitement','In progress') ?></div>
<div class="<?= empty($counts['uncertain'])?'':'flag' ?>"><strong><?= (int)($counts['uncertain']??0) ?></strong><?= $labels['uncertain'] ?></div>
</div>
<?php require APPPATH.'views/components/rdv_operations.php'; ?>
<section class="mail-panel">
<?php if (!$m['workers']['notifications']['enabled']): ?>
<div class="alert alert-warning" id="rdv-queue-paused">
<strong><?= $t('File d’envoi en pause','Mail queue paused') ?></strong>
<p class="my-1"><?= $t('Les tests SMTP fonctionnent indépendamment. Les notifications en attente ne partiront pas automatiquement. Vérifiez la liste avant de reprendre les envois.','SMTP tests work independently. Pending notifications will stay queued. Review pending jobs before resuming.') ?></p>
<a href="#rdv-jobs"><?= $t('Gérer la file dans Tâches automatiques','Manage queued delivery in Automatic tasks') ?></a>
</div>
<?php endif; ?>
<h4><?= $t('État des notifications','Notification status') ?></h4>
<div class="mail-meta">
<div><?= $t('Dernier passage de la tâche','Last worker completion') ?><b><?= $m['last'] ? gmdate('d/m/Y H:i:s',$m['last']).' UTC' : $t('Aucun passage observé','No run observed') ?></b></div>
<div><?= $t('E-mails clients','Customer emails') ?><b><?= $m['enabled']?$t('Activés','Enabled'):$t('Désactivés','Disabled') ?></b>
<a class="small" href="<?= e(site_url('booking_settings')) ?>"><?= $t('Paramètres de réservation','Booking settings') ?></a></div>
</div>
<?php if ($m['workers']['notifications']['enabled'] && (!$m['last'] || time()-$m['last']>120)): ?>
<p class="alert alert-warning mt-3 mb-0"><?= $t('Aucun passage récent détecté. Vérifiez le minuteur de notification avant de compter sur les envois.','No recent run detected. Check the notification timer before relying on delivery.') ?></p>
<?php endif; ?>
<?php if ($m['pending']): ?>
<details class="mt-3"><summary><?= $t('Voir les 30 traitements non terminés les plus anciens','Show the 30 oldest unresolved jobs') ?></summary>
<ul class="mt-2"><?php foreach ($m['pending'] as $row): ?>
<li><a href="<?= e(site_url('mail_center?appointment='.(int)$row['appointment_id'])) ?>#mail-history">#<?= (int)$row['appointment_id'] ?></a>
 · <?= e($labels[$row['kind']]??'—') ?> · <?= e($labels[$row['state']]??'—') ?> · <?= e($row['updated_at']) ?> UTC</li>
<?php endforeach; ?></ul></details>
<?php endif; ?>
</section>
<section class="mail-panel">
<h4><?= $t('Configuration d’envoi','Delivery configuration') ?></h4>
<div class="mail-meta mb-3">
<div><?= $t('Relais SMTP','SMTP relay') ?><b><?= $smtp['smtp'] ? e($smtp['host']).' · '.(int)$smtp['port'] : '—' ?></b></div>
<div><?= $t('Chiffrement demandé','Requested encryption') ?><b><?= e($smtp['security'] ?: $t('Non imposé','Not enforced')) ?></b></div>
<div><?= $t('Authentification SMTP','SMTP authentication') ?><b><?= $smtp['auth']?$t('Activée','Enabled'):$t('Désactivée','Disabled') ?></b></div>
<div><?= $t('Destinataire du test','Test recipient') ?><b><?= e($smtp['recipient']) ?></b></div>
</div>
<p class="mail-hint"><?= $smtp['configured'] ? $t('Expéditeur du profil actif','Active profile sender').' · '.e($smtp['sender']) : $t('Profil par défaut. Testez et enregistrez votre expéditeur avant d’activer la file.','Default profile. Test and save your sender before enabling queued delivery.') ?></p>
<?php if ($smtp['clearAuth']): ?>
<p class="alert alert-warning"><?= $t('Le relais distant demande une authentification sans chiffrement obligatoire. Vérifiez TLS avant le test.','Authentication to a remote relay without enforced encryption. Check TLS before testing.') ?></p>
<?php endif; ?>
<?php if ($smtp['issue']): ?>
<div class="alert alert-warning mb-0" id="mail-disabled"><?= $issues[$smtp['issue']] ?></div>
<?php else: ?>
<form action="<?= e(site_url('mail_center/probe')) ?>" method="post" id="rdv-probe">
<input type="hidden" name="csrf_token" value="<?= e(vars('csrf_token')) ?>">
<label class="d-block mb-3"><input type="checkbox" class="form-check-input me-2" name="confirm" required value="self"><?= $t('Envoyer un seul e-mail réel à mon compte administrateur, sans traiter la file ni synchroniser les calendriers.','Send one real email to my administrator account without processing the queue or syncing calendars.') ?></label>
<button type="submit" class="btn btn-primary" id="mail-probe"><?= $t('Tester l’envoi SMTP','Send SMTP test') ?></button>
</form>
<details class="mt-3">
<summary><?= $t('Tester la réception sur une autre boîte','Test delivery to another mailbox') ?></summary>
<form action="<?= e(site_url('mail_center/probe')) ?>" method="post" class="mt-2" id="rdv-external-probe">
<input type="hidden" name="csrf_token" value="<?= e(vars('csrf_token')) ?>">
<label class="d-block"><?= $t('Boîte de test','Test mailbox') ?><input type="email" name="test_recipient" class="form-control" maxlength="254" required autocomplete="off"></label>
<label class="d-block my-2"><input type="checkbox" class="form-check-input me-2" required name="confirm" value="external"><?= $t('J’ai accès à cette boîte. Envoyer un seul test avec le profil actif, sans données client.','I control this mailbox. Send one test with the active profile and no customer data.') ?></label>
<button class="btn btn-outline-primary" type="submit"><?= $t('Envoyer le test externe','Send external test') ?></button>
<small class="d-block mail-hint mt-1"><?= $t('Un test par minute. Contrôlez la réception, le dossier indésirables et les résultats SPF, DKIM et DMARC dans le message reçu.','One test per minute. Check the inbox, spam folder and SPF, DKIM and DMARC results in the received message.') ?></small>
</form>
</details>
<?php endif; ?>
</section>
<section class="mail-panel" id="mail-history">
<h4><?= $t('Journal par destinataire','Recipient history') ?></h4>
<p class="mail-hint"><?= $t('Les 100 dernières tentatives sur 30 jours, depuis cette mise à jour. « Transmis » signale une remise au transport, sans garantie de réception. En cas de doute, vérifiez le relais avant tout nouvel envoi.','Last 100 attempts within 30 days since this upgrade. Submitted means transport handoff, not inbox delivery. Check the relay before attempting to resend.') ?></p>
<form class="d-flex flex-wrap justify-content-center align-items-center gap-2 mb-3" method="get" action="<?= e(site_url('mail_center')) ?>#mail-history">
<label for="mail-rdv"><?= $t('N° de RDV','Booking ID') ?></label>
<input id="mail-rdv" type="number" class="form-control" style="max-width:9rem" name="appointment" min="1" value="<?= $m['filter']>0?(int)$m['filter']:'' ?>">
<button class="btn btn-outline-primary" type="submit"><?= $t('Filtrer','Filter') ?></button>
<a href="<?= e(site_url('mail_center')) ?>#mail-history"><?= $t('Tout voir','Show all') ?></a>
</form>
<?php if ($m['cleared']!==null): ?>
<div class="alert alert-success py-2" role="status" id="journal-result"><?= $t('Lignes supprimées','Removed entries') ?> · <?= (int)$m['cleared'] ?></div>
<?php endif; ?>
<?php if ($m['attempts']): ?>
<details class="mb-3 text-center" id="journal-clear">
<summary class="btn btn-outline-danger btn-sm"><i class="fas fa-trash-alt me-1"></i><?= $m['filter']?$t('Vider le journal de ce rendez-vous','Clear this appointment’s log'):$t('Vider le journal','Clear log') ?></summary>
<form method="post" class="border rounded-3 p-3 mt-2" action="<?= e(site_url('mail_center/clear_history')) ?>">
<input type="hidden" name="csrf_token" value="<?= e(vars('csrf_token')) ?>">
<input type="hidden" name="last" value="<?= (int)$m['attempts'][0]['id'] ?>">
<input type="hidden" name="appointment" value="<?= (int)$m['filter'] ?>">
<input type="hidden" name="token" value="<?= e($m['purgeToken']) ?>">
<p class="small"><?= $m['filter'] ? $t('Uniquement le rendez-vous','Appointment only').' n° '.(int)$m['filter'] : $t('Tous les rendez-vous et tests, y compris au-delà des 100 dernières lignes.','All appointments and tests, including entries beyond the latest 100.') ?>
<?= $t('Les statuts correspondants disparaîtront aussi de la liste des rendez-vous. La file, les historiques de déplacement et d’annulation, les envois en cours et les tests et renvois de moins d’une minute sont conservés.','This also removes the associated delivery statuses from the appointment list. The queue, move and cancellation history, active sends, tests and resends under one minute old are kept.') ?></p>
<button type="submit" class="btn btn-danger btn-sm" name="confirm" value="clear"><?= $t('Confirmer l’effacement définitif','Permanently clear entries') ?></button>
</form>
</details>
<?php endif; ?>
<?php if (!$m['attempts']): ?>
<p class="mb-0"><?= $t('Aucune tentative enregistrée pour cette sélection.','No attempts recorded for this selection.') ?></p>
<?php else: ?>
<div class="table-responsive" tabindex="0"><table class="table align-middle mb-0">
<thead><tr><th>UTC</th><th><?= $t('Objet','Type') ?></th><th><?= $t('Destinataire','Recipient') ?></th><th><?= $t('État','Status') ?></th></tr></thead>
<tbody><?php foreach ($m['attempts'] as $row): ?>
<tr><td><?= e($row['created_at']) ?></td>
<td><?= e($labels[$row['kind']]??'—') ?> #<?= (int)($row['appointment_id']??$row['id']) ?></td>
<td><?= e($labels[$row['audience']]??'—') ?> <?= $row['staff_id']?'#'.(int)$row['staff_id']:'' ?></td>
<td class="<?= $row['state']==='accepted'?'mail-state':'mail-review' ?>"><?= e($labels[$row['state']]??'—') ?></td></tr>
<?php endforeach; ?></tbody></table></div>
<?php endif; ?>
</section>
</div></div></div>
<?php end_section('content'); ?>

<?php section('scripts'); ?>
<script src="<?= e(asset_url('assets/js/pages/rdv_operations.js',null,false)) ?>"></script>
<?php end_section('scripts'); ?>
