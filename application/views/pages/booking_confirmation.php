<?php extend('layouts/message_layout'); ?>

<?php section('content'); ?>
<?php $fr = config('language') === 'french'; $details = vars('confirmation_details'); ?>
<div class="text-center py-3 px-1">
    <div class="d-flex align-items-center justify-content-center rounded-circle bg-success bg-opacity-10 mx-auto mb-4" style="width: 84px; height: 84px;">
        <i class="fas fa-calendar-check fa-2x text-success" aria-hidden="true"></i>
    </div>
    <h2 class="text-success fw-semibold mb-3"><?= lang('appointment_registered') ?></h2>
    <div class="border rounded-3 bg-body-tertiary p-3 p-md-4 text-start my-4">
        <h4 class="mb-3"><?= e($details['service']) ?></h4>
        <p class="mb-2"><i class="fas fa-calendar-day me-2" aria-hidden="true"></i><?= e($details['start']) ?> – <?= e(substr($details['end'], 11, 5)) ?></p>
        <p class="small text-muted mb-0"><?= e($details['timezone']) ?></p>
        <?php if (!empty($details['meeting_link']) && filter_var($details['meeting_link'], FILTER_VALIDATE_URL) && parse_url($details['meeting_link'], PHP_URL_SCHEME) === 'https'): ?>
            <a class="d-inline-flex mt-3 align-items-center gap-2" href="<?= e($details['meeting_link']) ?>" rel="noreferrer noopener" target="_blank"><i class="fas fa-video"></i><?= $fr ? 'Rejoindre la visioconférence' : 'Join the video meeting' ?></a>
        <?php endif; ?>
    </div>
    <p class="text-muted"><?= $fr ? 'Si les notifications sont activées, un courriel de confirmation sera envoyé après vérification.' : 'If notifications are enabled, a confirmation email will be sent after verification.' ?></p>
    <div class="d-grid gap-2">
        <a href="<?= e(vars('appointment_download_url')) ?>" id="download-appointment-ics" class="btn btn-primary px-4 py-2">
            <i class="fas fa-calendar-plus me-2"></i><?= $fr ? 'Ajouter à mon agenda (.ics)' : 'Add to my calendar (.ics)' ?>
        </a>
        <?php if (vars('display_add_to_google_calendar') === '1'): ?>
            <a href="<?= e(vars('add_to_google_url')) ?>" id="add-to-google-calendar" class="btn btn-outline-primary px-4 py-2" rel="noreferrer noopener" target="_blank">
                <i class="fab fa-google me-2"></i><?= lang('add_to_google_calendar') ?>
            </a>
        <?php endif; ?>
        <?php if (vars('appointment_manage_url')): ?>
            <a href="<?= e(vars('appointment_manage_url')) ?>" id="manage-confirmed-appointment" class="btn btn-outline-secondary"><?= $fr ? 'Modifier ou annuler mon rendez-vous' : 'Reschedule or cancel my appointment' ?></a>
        <?php endif; ?>
        <a href="<?= site_url() ?>" class="btn btn-link mt-1"><?= lang('go_to_booking_page') ?></a>
    </div>
    <p class="small text-muted mt-3 mb-0"><?= $fr ? 'Conservez votre lien de gestion de rendez-vous en privé.' : 'Keep your appointment management link private.' ?></p>
</div>
<?php end_section('content'); ?>
