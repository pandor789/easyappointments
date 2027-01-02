<?php extend('layouts/backend_layout'); ?>
<?php section('content'); ?>
<?php $m=vars('miro'); $t=static fn($fr,$en)=>config('language')==='french'?$fr:$en; ?>
<div class="container backend-page py-3" id="mirotalk-page">
<div class="row"><div class="col-md-3"><?php component('settings_nav'); ?></div>
<main class="col-md-9">
<h4 class="border-bottom py-3 mb-3">MiroTalk</h4>
<?php if ($m['result']): ?>
<div id="miro-result" role="status" class="alert <?= $m['result']==='ok'?'alert-success':'alert-warning' ?>">
<?= $m['result']==='ok'?$t('Configuration enregistrée.','Settings saved.'):$t('Enregistrement impossible. Vérifiez le serveur HTTPS et les services.','Could not save. Check the HTTPS origin and services.') ?>
</div>
<?php endif; ?>
<form id="miro-form" action="<?= e(site_url('mirotalk_settings/save')) ?>" method="post" class="card p-3 mx-auto">
<input type="hidden" name="csrf_token" value="<?= e(vars('csrf_token')) ?>">
<div class="form-check form-switch mx-auto mb-3">
<input type="checkbox" class="form-check-input" id="mirotalk-enabled" name="enabled" value="1" <?= $m['active']?'checked':'' ?>>
<label class="form-check-label fw-semibold" for="mirotalk-enabled"><?= $t('Activer MiroTalk','Enable MiroTalk') ?></label>
</div>
<label for="mirotalk-base" class="form-label"><?= $t('Serveur MiroTalk P2P','MiroTalk P2P server') ?></label>
<input type="url" required name="base" id="mirotalk-base" class="form-control" value="<?= e($m['url']) ?>">
<p class="form-text"><?= $t('Adresse HTTPS sans chemin. Une salle privée est générée pour chaque rendez-vous en visio. Le lien figure dans les courriels et reste identique lors d’un report sur le même serveur.','HTTPS origin without a path. Video appointments get a unique room link, included in emails and kept when rescheduling on the same server.') ?></p>
<?php if ($m['jitsi']): ?><p class="alert alert-warning small"><?= $t('Jitsi est activé. Si vous activez MiroTalk, il sera prioritaire pour les nouveaux liens. Jitsi reprendra lorsque MiroTalk sera désactivé.','Jitsi is enabled. MiroTalk takes priority for new links while enabled. Jitsi resumes when it is off.') ?></p><?php endif; ?>
<h5 class="mt-2 mb-3"><?= $t('Format par service','Meeting format by service') ?></h5>
<?php foreach ($m['services'] as $s): $id=(int)$s['id']; ?>
<div class="row align-items-center g-2 mb-2">
<label class="col-sm-6" for="miro-<?= $id ?>"><?= e($s['name']) ?></label>
<div class="col-sm-6"><select id="miro-<?= $id ?>" name="modes[<?= $id ?>]" class="form-select">
<?php foreach (['onsite'=>$t('Présentiel uniquement','In person only'),'choice'=>$t('Au choix du client','Customer chooses'),'video'=>$t('Visioconférence uniquement','Video only')] as $value=>$label): ?>
<option value="<?= $value ?>" <?= $s['mode']===$value?'selected':'' ?>><?= $label ?></option>
<?php endforeach; ?>
</select></div></div>
<?php endforeach; ?>
<?php if (!$m['services']): ?><p><?= $t('Ajoutez un service pour proposer la visio.','Add a service to offer video meetings.') ?></p><?php endif; ?>
<input type="hidden" name="complete" value="1">
<div class="d-flex justify-content-center flex-wrap gap-2 mt-3">
<a href="<?= e(site_url('integrations')) ?>" class="btn btn-outline-secondary"><?= lang('integrations') ?></a>
<button type="submit" class="btn btn-primary"><?= lang('save') ?></button>
</div>
</form>
</main></div></div>
<?php end_section('content'); ?>
