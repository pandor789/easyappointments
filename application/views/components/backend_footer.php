<?php
/**
 * Local variables.
 *
 * @var string $user_display_name
 */
?>
<div id="footer" class="d-lg-flex justify-content-lg-center gap-3 flex-wrap align-items-lg-center p-2 text-center text-lg-left mt-auto bg-body border-top" style="font-size: .82rem;">
    <div class="mb-2  mb-lg-0">
        <a id="rdv-credits" href="<?= e(site_url('about')) ?>" class="fw-semibold">
            <?= config('language') === 'french' ? 'À propos' : 'About' ?>
        </a>
        <span class="ms-2">LAB · <?= e(config('lab_version')) ?></span>
    </div>

    <div class="mb-3  mb-lg-0">
        <?= lang('licensed_under') ?>
        <a href="https://www.gnu.org/licenses/gpl-3.0.en.html" target="_blank">
            GPL-3.0
        </a>
    </div>

    <div class="mb-3  mb-lg-0">
        <span id="select-language" class="badge bg-dark">
            <i class="fas fa-language me-2"></i>
        	<?= ucfirst(config('language')) ?>
        </span>
    </div>

    <div class="mb-3  mb-lg-0">
        <a href="<?= site_url('booking') ?>">
            <?= lang('go_to_booking_page') ?>
        </a>
    </div>

    <div class="small">
        <strong id="footer-user-display-name">
            <?= e($user_display_name) ?>
        </strong>
    </div>
</div>


