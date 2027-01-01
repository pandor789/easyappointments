<!doctype html>
<html lang="fr">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#f4f8fc">
<meta name="referrer" content="no-referrer">
<title>OWAVI · Réserver un rendez-vous</title>
<link rel="icon" type="image/png" href="<?= e(asset_url('assets/img/logo.png')) ?>">
<link rel="stylesheet" href="<?= e(asset_url('assets/owavi/owavi-v4.min.css')) ?>">
</head>
<body>

<div class="shell">
<header class="top">
  <div class="brand"><img width="40" height="40" alt="" src="data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjAgMCA0OCA0OCIgZmlsbD0ibm9uZSI+CiA8cGF0aCBmaWxsPSIjMTM1RUVDIiBkPSJNMiAyNWEyMiAyMiAwIDAgMSA0My03QzMwIDkgMjIgMzggMiAyNVoiLz4KIDxwYXRoIGZpbGw9IiMwNTlGQjciIGQ9Ik0zIDMwYzIwIDEwIDMwLTE5IDQzLThhMjIgMjIgMCAwIDEtNDMgOFoiLz4KIDxwYXRoIGZpbGw9IiMwMjRERDMiIGQ9Ik0xMiA0MmMxNyAyIDIyLTE4IDM0LTE4YTIyIDIyIDAgMCAxLTM0IDE4WiIvPgo8L3N2Zz4K"><span>owavi</span></div>
</header>
<main id="completed">
    <aside><div class="overline">Prise de rendez-vous</div></aside>
    <div class="content">
        <?php if (vars('cancelled')): ?><div class="stamp">✓</div><?php endif; ?>
        <h2><?= e(vars('message_title')) ?></h2>
        <div class="lead"><?= pure_html((string) vars('message_text')) ?></div>
        <div class="done-actions"><a class="primary" href="<?= e(site_url('booking')) ?>">Retour à la réservation</a></div>
    </div>
</main></div></body></html>
