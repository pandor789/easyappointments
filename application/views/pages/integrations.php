<?php extend('layouts/backend_layout'); ?>
<?php section('content'); ?>
<?php
$t=static fn($fr,$en)=>config('language')==='french'?$fr:$en;
$active=vars('connected');
$cards=[
    'baikal'=>['Baïkal / CalDAV',$t('Synchronisez les rendez-vous dans les deux sens. Les indisponibilités internes restent locales.','Sync appointments both ways. Internal blocks stay local.'),'caldav_settings','calendar-check'],
    'outlook'=>['Microsoft Outlook / ICS',$t('Bloquez les créneaux occupés en lecture seule, sans révéler le détail des événements.','Block busy times in read-only mode without revealing event details.'),'outlook_settings','calendar'],
    'mirotalk'=>['MiroTalk',$t('Créez un lien de visioconférence unique par rendez-vous et définissez le format de chaque service.','Create unique video links and set a meeting format for each service.'),'mirotalk_settings','video'],
    'google-calendar'=>['Google Calendar',$t('Synchronisation Google par organisateur, en alternative à Baïkal.','Sync each organizer with Google as an alternative to Baikal.'),'google_calendar_settings','calendar-alt'],
    'jitsi'=>['Jitsi',lang('jitsi_info'),'jitsi_settings','video'],
    'webhooks'=>[lang('webhooks'),lang('webhooks_info'),'webhooks','link'],
    'google_analytics'=>[lang('google_analytics'),lang('google_analytics_info'),'google_analytics_settings','chart-line'],
    'matomo_analytics'=>[lang('matomo_analytics'),lang('matomo_analytics_info'),'matomo_analytics_settings','chart-bar'],
    'api'=>[lang('api'),lang('api_info'),'api_settings','code'],
    'ldap'=>[lang('ldap'),lang('ldap_info'),'ldap_settings','address-book'],
    'altcha'=>[lang('altcha'),lang('altcha_info'),'altcha_settings','shield-alt'],
];
?>
<div id="integrations-page" class="container backend-page py-3">
<div class="row"><div class="col-md-3"><?php component('settings_nav'); ?></div>
<main id="integrations" class="col-md-9 text-center">
<h4 class="border-bottom py-3 mb-3"><?= lang('integrations') ?></h4>
<?php foreach ([true,false] as $main):
    $group=array_filter($cards,static fn($key)=>(in_array($key,['baikal','outlook','mirotalk'],true)||!empty($active[$key]))===$main,ARRAY_FILTER_USE_KEY);
    if (!$group) continue;
    if (!$main): ?>
<details id="other-integrations" class="mt-3"><summary class="py-2 fw-semibold"><?= $t('Autres intégrations','Other integrations') ?> · <?= count($group) ?></summary>
<?php endif; ?>
<div class="rdv-integrations">
<?php foreach ($group as $key=>[$name,$info,$url,$icon]): ?>
<section id="<?= $key ?>-integration" class="card">
<h5><i class="fas fa-<?= $icon ?> text-primary me-2" aria-hidden="true"></i><?= e($name) ?></h5>
<small class="fw-semibold <?= $active[$key]?'text-success':'text-muted' ?>"><?= $active[$key]?$t('Configuré','Configured'):$t('Non configuré','Not configured') ?></small>
<p class="small my-2"><?= e(strip_tags($info)) ?></p>
<?php if (can('edit',PRIV_SYSTEM_SETTINGS) && (!in_array($key,['baikal','outlook'],true)||can('edit',PRIV_USERS))): ?>
<a href="<?= e(site_url($url)) ?>" class="btn btn-sm btn-outline-primary mt-auto"><?= lang('configure') ?><span class="visually-hidden"> <?= e($name) ?></span></a>
<?php endif; ?>
</section>
<?php endforeach; ?>
</div>
<?php if (!$main): ?></details><?php endif; endforeach; ?>
</main></div></div>
<?php end_section('content'); ?>
