<!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#f4f8fc">
<meta name="referrer" content="no-referrer">
<title>Gestion du rendez-vous</title>
<link rel="icon" type="image/png" href="<?= e(asset_url('assets/img/logo.png')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('assets/owavi/owavi-v4.min.css')) ?>">
</head>
<body>

<div class="shell">
<main id="completed">
    <aside><div class="booking-domain">owavi.com</div><div class="overline">Prise de rendez-vous</div></aside>
    <div class="content">
        <?php if (vars('cancelled')): ?><div class="stamp">✓</div><?php endif; ?>
        <h2><?= e(vars('message_title')) ?></h2>
        <div class="lead"><?= pure_html((string) vars('message_text')) ?></div>
        <div class="done-actions"><a class="primary" href="<?= e(site_url('booking')) ?>">Retour à la réservation</a></div>
    </div>
</main></div></body></html>
