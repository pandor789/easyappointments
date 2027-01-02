<?php defined('BASEPATH') or exit('No direct script access allowed');
$tasks=['sync'=>'Baïkal / CalDAV · 60 s','outlook'=>'Outlook ICS · 5 min','notifications'=>$t('File d’envoi · 15 s','Mail queue · 15 s')];
$checks=static function(bool $setup) use($m,$tasks,$smtp,$t) { ?>
    <div class="row g-2">
    <?php foreach ($tasks as $key=>$name): $task=$m['workers'][$key]; ?>
        <div class="col-md-4"><label class="p-2 border rounded w-100 h-100">
        <input type="checkbox" class="form-check-input me-1" name="<?= $key ?>" value="1"
            <?= ($setup && !$smtp['managed'] && !$smtp['configured']) || $task['enabled']?'checked':'' ?>
            <?= !$setup && !$smtp['managed'] && !$smtp['configured'] && $key==='notifications'?'disabled':'' ?>>
        <strong><?= e($name) ?></strong>
        <?php if (!$setup): ?>
            <small class="d-block mt-1 <?= $task['enabled'] && !$task['recent']?'mail-review':'mail-hint' ?>">
            <?= !$task['enabled'] ? $t('En pause','Paused') : ($task['recent']?$t('Minuteur actif','Timer active'):$t('Minuteur à vérifier','Check timer')) ?>
            </small>
            <small class="d-block"><?= $task['last']?gmdate('d/m H:i:s',$task['last']).' UTC':$t('Aucun passage observé','No tick observed') ?></small>
        <?php endif; ?>
        </label></div>
    <?php endforeach; ?>
    </div>
<?php }; ?>
<section class="mail-panel" id="rdv-relay">
<details <?= !$smtp['configured']?'open':'' ?>>
<summary class="fw-semibold"><?= $smtp['configured']?$t('Modifier le relais et l’expéditeur','Change relay and sender'):$t('Configurer l’envoi et les synchronisations','Set up mail and calendar sync') ?></summary>
<form method="post" class="mt-3" action="<?= e(site_url('mail_center/configure')) ?>" id="rdv-activate" autocomplete="off">
<input type="hidden" name="csrf_token" value="<?= e(vars('csrf_token')) ?>">
<input type="hidden" name="action" value="activate">
<label class="d-block"><?= $t('Serveur d’envoi','Delivery server') ?>
<select class="form-select mt-1" id="rdv-relay-mode" name="relay">
<?php if ($smtp['managed']): ?>
<option value="yunohost" <?= $smtp['local']?'selected':'' ?>><?= $t('YunoHost · Identité de l’application','YunoHost · Application identity') ?></option>
<?php else: ?>
<option value="local" <?= $smtp['local']?'selected':'' ?>>Postfix · Local (127.0.0.1)</option>
<?php endif; ?>
<option value="external" <?= !$smtp['local']?'selected':'' ?>><?= $t('Relais SMTP externe','External SMTP relay') ?></option>
</select></label>
<div id="rdv-identity" class="mail-hint mt-2" data-sender="<?= e($smtp['identity_sender']) ?>" data-reply="<?= e($smtp['identity_reply']) ?>" <?= $smtp['managed'] && $smtp['local']?'':'hidden' ?>>
<?= $t('Compte SMTP géré par YunoHost · STARTTLS 587. L’adresse technique reste utilisée pour le transport et les retours d’erreur.','YunoHost manages the SMTP account over STARTTLS 587. The technical address is kept for transport and bounces.') ?>
<b><?= e($smtp['envelope']) ?></b>
</div>
<fieldset id="rdv-remote" class="border-0 p-0" <?= $smtp['local']?'hidden disabled':'' ?>>
<div class="row g-2 mt-1">
<label class="col-md-6"><?= $t('Serveur SMTP','SMTP server') ?><input class="form-control" name="host" required placeholder="smtp.example.org" value="<?= $smtp['local']?'':e($smtp['host']) ?>"></label>
<label class="col-md-6"><?= $t('Chiffrement et port','Encryption and port') ?><select name="security" class="form-select"><option value="tls">STARTTLS · 587</option><option value="ssl" <?= $smtp['security']==='SMTPS'?'selected':'' ?>>SMTPS · 465</option></select></label>
<label class="col-md-6"><?= $t('Identifiant SMTP','SMTP username') ?><input class="form-control" name="username" required autocomplete="off"></label>
<label class="col-md-6"><?= $t('Mot de passe SMTP','SMTP password') ?><input type="password" class="form-control" name="password" required autocomplete="new-password"></label>
</div>
<small><?= $t('Renseignez de nouveau les identifiants à chaque modification du relais.','Re-enter credentials when changing the relay.') ?></small>
</fieldset>
<div class="row g-2 mt-1 mb-3">
<label class="col-md-6"><?= $t('Nom affiché','Sender name') ?><input class="form-control" name="sender_name" maxlength="120" value="<?= e($smtp['name']) ?>" placeholder="<?= e(setting('company_name')) ?>"></label>
<label class="col-md-6"><?= $t('Adresse visible dans « De »','Visible From address') ?><input class="form-control" type="email" name="sender" maxlength="254" required value="<?= e($smtp['sender']) ?>" placeholder="rdv@example.org"></label>
<div id="rdv-sender-options" class="col-12 mail-hint" <?= $smtp['managed'] && $smtp['local']?'':'hidden' ?>>
<?= $t('Utilisez une adresse autorisée du domaine','Use an authorized address on') ?> <b><?= e(substr(strstr($smtp['identity_sender'],'@') ?: '',1)) ?></b>.
<div class="d-flex flex-wrap gap-2 mt-2">
<button class="btn btn-sm btn-outline-secondary" type="button" data-rdv-from="<?= e($smtp['identity_sender']) ?>"><?= $t('Adresse par défaut','Default address') ?></button>
<button class="btn btn-sm btn-outline-secondary" type="button" data-rdv-from="<?= e($smtp['envelope']) ?>"><?= $t('Revenir à l’adresse technique','Restore technical address') ?></button>
</div></div>
<label class="col-12"><?= $t('Adresse de réponse · facultatif','Reply address · optional') ?><input class="form-control" name="reply" type="email" maxlength="254" value="<?= e($smtp['reply']) ?>" placeholder="<?= $t('Par défaut, adresse visible','Defaults to visible sender') ?>"></label>
</div>
<div class="p-3 mb-3 bg-light rounded" id="rdv-sender-preview" aria-live="polite">
<small class="mail-hint"><?= $t('Aperçu du message','Message preview') ?></small>
<div><span><?= $t('De','From') ?></span> · <strong id="rdv-preview-name"></strong> <span id="rdv-preview-from"></span></div>
<div><?= $t('Répondre à','Reply to') ?> · <span id="rdv-preview-reply"></span></div>
</div>
<h4><?= $t('Après réussite du test','After a successful test') ?></h4>
<?php $checks(true); ?>
<label class="d-block mt-3"><input type="checkbox" class="form-check-input me-2" name="customers" value="1" <?= (!$smtp['managed'] && !$smtp['configured']) || $m['enabled']?'checked':'' ?>><?= $t('Activer les notifications clients dans les paramètres de réservation','Enable customer notifications in booking settings') ?></label>
<p class="mail-hint mt-2"><?= $t('Les tâches sélectionnées reprendront les opérations en attente pour tous les organisateurs connectés. La synchronisation peut écrire dans Baïkal, même si le calendrier est partagé. Outlook reste en lecture seule.', 'Selected tasks resume pending work for all connected organizers. Sync can write to shared Baikal calendars. Outlook remains read-only.') ?></p>
<label class="d-block mb-3"><input type="checkbox" class="form-check-input me-2" required name="confirm" value="self"><?= $t('Envoyer le test à mon compte administrateur','Send test to my administrator account') ?> (<?= e($smtp['recipient']) ?>)</label>
<div class="d-flex flex-wrap gap-2">
<button class="btn btn-primary" type="submit" name="scope" value="identity"><?= $t('Tester et enregistrer l’expéditeur','Test and save sender') ?></button>
<button class="btn btn-outline-primary" type="submit" name="scope" value="all"><?= $t('Tester et activer les tâches choisies','Test and activate selected tasks') ?></button>
</div>
<small class="d-block mail-hint mt-2"><?= $t('Le premier bouton conserve les tâches et notifications actuelles. Les réglages du relais et de l’expéditeur sont enregistrés après acceptation du test.','The first button leaves tasks and notifications unchanged. Relay and sender settings are saved once the test is accepted.') ?></small>
</form>
</details>
</section>
<section class="mail-panel" id="rdv-jobs">
<h4><?= $t('Tâches automatiques','Automatic tasks') ?></h4>
<form method="post" action="<?= e(site_url('mail_center/configure')) ?>">
<input type="hidden" name="csrf_token" value="<?= e(vars('csrf_token')) ?>">
<input type="hidden" name="action" value="workers">
<?php $checks(false); ?>
<input type="hidden" name="reminder_form" value="1">
<div class="mt-2 border-top pt-2">
<label class="d-flex align-items-center gap-2" for="rdv-reminders">
    <input type="checkbox" class="form-check-input m-0" name="reminders" id="rdv-reminders" value="1" <?= $m['reminders']?'checked':'' ?>>
    <strong><?= $t('Rappel client 24 h avant le rendez-vous','Customer reminder 24 hours before the appointment') ?></strong>
</label>
<p class="mail-hint mb-0"><?= $t('Un e-mail par créneau confirmé plus de 24 h à l’avance. La file d’envoi et les e-mails clients doivent être actifs. Après une interruption, les rappels de plus d’une heure sont ignorés.', 'One email per time slot confirmed more than 24 hours ahead. Requires an active queue and customer emails. Reminders more than one hour late are skipped.') ?></p>
</div>
<p class="mail-hint mt-2"><?= $t('Heure du dernier réveil du minuteur, même en pause. Vérifiez le résultat par organisateur dans les intégrations. Les tâches actives traitent aussi les opérations en attente des agendas partagés. Une pause laisse finir le traitement en cours.', 'Last timer wake-up, including while paused. Check organizer results in Integrations. Active tasks include pending operations on shared calendars. Pausing lets current work finish.') ?></p>
<div class="d-flex flex-wrap gap-2"><button class="btn btn-outline-primary" type="submit"><?= $t('Enregistrer les tâches','Save tasks') ?></button>
<a class="btn btn-light" href="<?= e(site_url('caldav_settings')) ?>">Baïkal</a>
<a class="btn btn-light" href="<?= e(site_url('outlook_settings')) ?>">Outlook</a>
<a class="btn btn-light" href="<?= e(site_url('deleted_appointments?tab=moves')) ?>"><?= $t('Déplacements','Rescheduled') ?></a></div>
</form>
</section>
