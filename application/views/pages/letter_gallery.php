<?php extend('layouts/backend_layout'); ?>
<?php section('content'); ?>
<?php $t=static fn($f,$e)=>config('language')==='french'?$f:$e; $samples=vars('samples'); ?>
<div class="container backend-page py-3" id="rdv-gallery">
<div class="row"><div class="col-md-3"><?php component('settings_nav'); ?></div>
<main class="col-md-9 text-center">
<h4 class="border-bottom py-3 mb-3"><?= e(vars('page_title')) ?></h4>
<p class="text-muted small"><?= $t('Modèles utilisés lors de l’envoi. Les rendez-vous sont fictifs et les liens désactivés.','Actual sending templates with fictional appointments and disabled links.') ?></p>
<?php foreach (['customer'=>$t('Client','Customer'),'provider'=>$t('Organisateur','Organizer')] as $role=>$title): ?>
<div class="letter-group" role="group" aria-label="<?= $title ?>">
<strong><?= $title ?></strong>
<?php foreach ($samples as $i=>$item): if ($item['role']!==$role) continue; ?>
<button type="button" class="btn btn-sm btn-outline-primary" data-letter="<?= $item['key'] ?>" aria-pressed="<?= $i?'false':'true' ?>"><?= $item['label'] ?></button>
<template id="<?= $item['key'] ?>" data-subject="<?= e($item['subject']) ?>"><div><?= htmlspecialchars($item['html'],ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8') ?></div><pre><?= e($item['plain']) ?></pre></template>
<?php endforeach; ?>
</div>
<?php endforeach; ?>
<div class="d-flex flex-wrap justify-content-center align-items-center gap-3 my-3">
<button class="btn btn-outline-secondary btn-sm" type="button" id="letter-phone" aria-pressed="false"><i class="fas fa-mobile-alt me-1"></i><?= $t('Format mobile','Phone view') ?></button>
<button class="btn btn-outline-secondary btn-sm" type="button" id="letter-plain" aria-pressed="false"><?= $t('Texte brut','Plain text') ?></button>
</div>
<p class="small fw-semibold" id="letter-subject" aria-live="polite"></p>
<div id="letter-preview">
<iframe id="letter-frame" title="<?= $t('Aperçu du courriel','Email preview') ?>" sandbox="allow-same-origin" referrerpolicy="no-referrer"></iframe>
<pre id="letter-text" class="text-start p-3" hidden></pre>
</div>
</main></div></div>
<?php end_section('content'); ?>
<?php section('scripts'); ?>
<script src="<?= e(asset_url('assets/js/pages/letter_gallery.js',null,false)) ?>"></script>
<?php end_section('scripts'); ?>
