<?php extend('layouts/backend_layout'); ?>
<?php section('content'); ?>
<?php $tr = static fn($fr,$en) => config('language') === 'french' ? $fr : $en; ?>
<article id="rdv-credits-page" class="container py-4 py-lg-5">
    <div class="card mx-auto shadow-sm border-0 rounded-4 p-4 p-md-5" style="max-width: 46rem">
        <div class="d-flex flex-wrap justify-content-center align-items-center gap-3 mb-4">
            <img src="<?= e(asset_url('assets/img/logo.png')) ?>" width="60" height="60" alt="">
            <div>
                <span class="text-primary fw-semibold"><?= $tr('À propos','About') ?> · LAB <?= e(config('lab_version')) ?></span>
                <h1 class="h3 mt-1 mb-0">Gestionnaire de RDV</h1>
            </div>
        </div>
        <h2 class="h5"><?= $tr('Projet d’origine','Original project') ?></h2>
        <p><?= $tr('Ce gestionnaire de rendez-vous repose en grande partie sur','This appointment manager is based extensively on') ?>
            <a href="https://easyappointments.org/" rel="noreferrer" target="_blank">Easy!Appointments</a>,
            <?= $tr('le logiciel libre créé par','the open-source software created by') ?>
            <a href="https://alextselegidis.com/" rel="noreferrer" target="_blank">Alex Tselegidis</a>
            <?= $tr('et développé avec les contributions de sa communauté.', 'and developed with contributions from its community.') ?></p>
        <h2 class="h5 mt-3"><?= $tr('Adaptations et contributions','Adaptations and contributions') ?></h2>
        <p><?= $tr('Cette version a été adaptée et enrichie avec l’aide de l’intelligence artificielle (IA). Les évolutions portent notamment sur le parcours de réservation, la gestion des rendez-vous par organisateur et les intégrations Baïkal et Outlook.',
            'This version was adapted and extended with the help of artificial intelligence (AI). Changes include the booking experience, appointment management by provider, and Baikal and Outlook integrations.') ?></p>
        <hr>
        <p class="small mb-2">Easy!Appointments <?= e(config('version')) ?> © Alex Tselegidis ·
            <a href="https://www.gnu.org/licenses/gpl-3.0.html" rel="noreferrer" target="_blank">GNU GPL v3</a></p>
        <div class="d-flex justify-content-center flex-wrap gap-3 small">
            <a href="https://github.com/alextselegidis/easyappointments" rel="noreferrer" target="_blank"><?= $tr('Code source original','Original source') ?></a>
            <a href="https://github.com/pandor789/easyappointments/tree/lab/rdv-console-v20" rel="noreferrer" target="_blank"><?= $tr('Code source de cette version','Source for this version') ?></a>
        </div>
        <?php if (can('view', PRIV_APPOINTMENTS)): ?>
            <div class="mt-4 text-center"><a class="btn btn-outline-primary" href="<?= e(site_url('calendar')) ?>"><?= $tr('Retour au calendrier','Back to calendar') ?></a></div>
        <?php endif; ?>
    </div>
</article>
<?php end_section('content'); ?>
