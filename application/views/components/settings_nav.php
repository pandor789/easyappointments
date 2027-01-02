<?php
$sectionPath=trim(uri_string(),'/');
if (in_array($sectionPath,['mirotalk_settings','jitsi_settings','caldav_settings','outlook_settings','google_calendar_settings','webhooks','google_analytics_settings','matomo_analytics_settings','api_settings','ldap_settings','altcha_settings'],true)) $sectionPath='integrations';
$currentLink=static fn($path)=>$sectionPath===$path?'aria-current="page"':'';
?>
<h4 class=" py-3 mb-3 fw-light">
    <?= lang('settings') ?>
</h4>

<ul id="settings-nav" class="nav flex-column">
    <li class="nav-item mb-3">
        <a class="nav-link px-0 py-2" <?= $currentLink('general_settings') ?> href="<?= site_url('general_settings') ?>">
            <?= lang('general_settings') ?>
        </a>
    </li>

    <li class="nav-item mb-3">
        <a class="nav-link px-0 py-2" <?= $currentLink('booking_settings') ?> href="<?= site_url('booking_settings') ?>">
            <?= lang('booking_settings') ?>
        </a>
    </li>

    <li class="nav-item mb-3">
        <a class="nav-link px-0 py-2" <?= $currentLink('business_settings') ?> href="<?= site_url('business_settings') ?>">
            <?= lang('business_logic') ?>
        </a>
    </li>

    <li class="nav-item mb-3">
        <a class="nav-link px-0 py-2" <?= $currentLink('legal_settings') ?> href="<?= site_url('legal_settings') ?>">
            <?= lang('legal_contents') ?>
        </a>
    </li>

    <li class="nav-item mb-3">
        <a class="nav-link px-0 py-2" <?= $currentLink('integrations') ?> href="<?= site_url('integrations') ?>">
            <?= lang('integrations') ?>
        </a>
    </li>
    <?php if (session('role_slug') === DB_SLUG_ADMIN && can('edit', PRIV_SYSTEM_SETTINGS)): ?>
    <li class="nav-item mb-3"><a id="rdv-mail-nav" class="nav-link px-0 py-2" <?= $currentLink('mail_center') ?> href="<?= site_url('mail_center') ?>"><?= config('language') === 'french' ? 'Messagerie et notifications' : 'Mail and notifications' ?></a></li>
    <li class="nav-item mb-3"><a id="rdv-visuals-nav" class="nav-link px-0 py-2" <?= $currentLink('mail_center/visuals') ?> href="<?= site_url('mail_center/visuals') ?>"><?= config('language') === 'french' ? 'Visuels des Courriels de RDV' : 'Appointment email previews' ?></a></li>
    <?php endif; ?>
    <?php if (session('role_slug') === DB_SLUG_ADMIN && can('edit', PRIV_SYSTEM_SETTINGS) && can('delete', PRIV_CUSTOMERS) && can('delete', PRIV_APPOINTMENTS)): ?>
    <li class="nav-item mb-3"><a class="nav-link px-0 py-2" <?= $currentLink('data_maintenance') ?> href="<?= site_url('data_maintenance') ?>"><?= config('language') === 'french' ? 'Gestion des données' : 'Data maintenance' ?></a></li>
    <?php endif; ?>
</ul>
