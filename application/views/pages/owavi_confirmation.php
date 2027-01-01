<!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#f4f8fc">
<meta name="referrer" content="no-referrer">
<title>OWAVI · Réserver un rendez-vous</title>
<link rel="icon" href="data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCA0OCA0OCIgZmlsbD0ibm9uZSI+CiA8cGF0aCBmaWxsPSIjMTM1RUVDIiBkPSJNMiAyNWEyMiAyMiAwIDAgMSA0My03QzMwIDkgMjIgMzggMiAyNVoiLz4KIDxwYXRoIGZpbGw9IiMwNTlGQjciIGQ9Ik0zIDMwYzIwIDEwIDMwLTE5IDQzLThhMjIgMjIgMCAwIDEtNDMgOFoiLz4KIDxwYXRoIGZpbGw9IiMwMjRERDMiIGQ9Ik0xMiA0MmMxNyAyIDIyLTE4IDM0LTE4YTIyIDIyIDAgMCAxLTM0IDE4WiIvPgo8L3N2Zz4K">
<link rel="stylesheet" href="<?= e(asset_url('assets/owavi/owavi-v4.min.css')) ?>">
</head>
<body>

<div class="shell">
<header class="top">
  <div class="brand"><img width="40" height="40" alt="" src="data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCA0OCA0OCIgZmlsbD0ibm9uZSI+CiA8cGF0aCBmaWxsPSIjMTM1RUVDIiBkPSJNMiAyNWEyMiAyMiAwIDAgMSA0My03QzMwIDkgMjIgMzggMiAyNVoiLz4KIDxwYXRoIGZpbGw9IiMwNTlGQjciIGQ9Ik0zIDMwYzIwIDEwIDMwLTE5IDQzLThhMjIgMjIgMCAwIDEtNDMgOFoiLz4KIDxwYXRoIGZpbGw9IiMwMjRERDMiIGQ9Ik0xMiA0MmMxNyAyIDIyLTE4IDM0LTE4YTIyIDIyIDAgMCAxLTM0IDE4WiIvPgo8L3N2Zz4K"><span>owavi</span></div>
  
</header>
<?php $details=vars('confirmation_details'); $start=vars('owavi_start'); $end=vars('owavi_end'); ?>
<main id="completed">
    <aside><div class="overline">Votre rendez-vous</div><h1><?= e($details['service']) ?></h1></aside>
    <div class="content">
        <div class="stamp">✓</div>
        <h2>Votre rendez-vous est confirmé</h2>
        <p id="endDate"><?= e($start->format('d/m/Y')) ?></p>
        <p id="endTime"><?= e($start->format('H:i')) ?> – <?= e($end->format($start->format('Ymd') === $end->format('Ymd') ? 'H:i' : 'd/m/Y H:i')) ?> · <?= e($start->getTimezone()->getName()) ?></p>
        <div class="done-actions">
            <a class="primary" id="download-appointment-ics" href="<?= e(vars('appointment_download_url')) ?>">Ajouter à mon agenda (.ics)</a>
            <?php if (vars('display_add_to_google_calendar') === '1'): ?>
                <a class="link" href="<?= e(vars('add_to_google_url')) ?>" rel="noreferrer noopener" target="_blank">Ajouter à Google Agenda</a>
            <?php endif; ?>
            <?php if (!empty($details['meeting_link']) && filter_var($details['meeting_link'],FILTER_VALIDATE_URL) && parse_url($details['meeting_link'],PHP_URL_SCHEME) === 'https'): ?>
                <a class="link" href="<?= e($details['meeting_link']) ?>" rel="noreferrer noopener" target="_blank">Rejoindre la visioconférence</a>
            <?php endif; ?>
            <?php if (vars('appointment_manage_url')): ?>
                <a class="link" id="manage-confirmed-appointment" href="<?= e(vars('appointment_manage_url')) ?>">Modifier ou annuler ce rendez-vous</a>
            <?php endif; ?>
        </div>
        <p id="farewell">Les idées prennent forme au fil des échanges.</p>
    </div>
</main>
<footer><a href="<?= e(site_url('booking').'?owavi=1') ?>">Retour à la réservation</a></footer>
</div></body></html>
