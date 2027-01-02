<h4 class=" py-3 mb-3 fw-light">
    <?= lang('settings') ?>
</h4>

<ul id="settings-nav" class="nav flex-column">
    <li class="nav-item mb-3">
        <a class="nav-link px-0 py-2" href="<?= site_url('general_settings') ?>">
            <?= lang('general_settings') ?>
        </a>
    </li>

    <li class="nav-item mb-3">
        <a class="nav-link px-0 py-2" href="<?= site_url('booking_settings') ?>">
            <?= lang('booking_settings') ?>
        </a>
    </li>

    <li class="nav-item mb-3">
        <a class="nav-link px-0 py-2" href="<?= site_url('business_settings') ?>">
            <?= lang('business_logic') ?>
        </a>
    </li>

    <li class="nav-item mb-3">
        <a class="nav-link px-0 py-2" href="<?= site_url('legal_settings') ?>">
            <?= lang('legal_contents') ?>
        </a>
    </li>

    <li class="nav-item mb-3">
        <a class="nav-link px-0 py-2" href="<?= site_url('integrations') ?>">
            <?= lang('integrations') ?>
        </a>
    </li>
    <?php if (session('role_slug') === DB_SLUG_ADMIN && can('edit', PRIV_SYSTEM_SETTINGS)): ?>
    <li class="nav-item mb-3"><a id="rdv-mail-nav" class="nav-link px-0 py-2" href="<?= site_url('mail_center') ?>"><?= config('language') === 'french' ? 'Messagerie et notifications' : 'Mail and notifications' ?></a></li>
    <li class="nav-item mb-3"><a id="rdv-visuals-nav" class="nav-link px-0 py-2" href="<?= site_url('mail_center/visuals') ?>"><?= config('language') === 'french' ? 'Visuels des Courriels de RDV' : 'Appointment email previews' ?></a></li>
    <?php endif; ?>
    <?php if (session('role_slug') === DB_SLUG_ADMIN && can('edit', PRIV_SYSTEM_SETTINGS) && can('delete', PRIV_CUSTOMERS) && can('delete', PRIV_APPOINTMENTS)): ?>
    <li class="nav-item mb-3"><a class="nav-link px-0 py-2" href="<?= site_url('data_maintenance') ?>"><?= config('language') === 'french' ? 'Gestion des données' : 'Data maintenance' ?></a></li>
    <?php endif; ?>
</ul>
