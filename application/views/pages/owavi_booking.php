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
<main>
  <aside>
    <div class="overline">Prise de rendez-vous</div>
    <h1 id="serviceName">Votre échange</h1>
    <div class="facts">
      <div><svg class="icon clock" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9.3"/><path d="M12 6.7V12l3.6 2.2"/></svg><span id="duration"></span></div>
      <div><svg class="icon video" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="2" y="5" width="14" height="14" rx="3"/><path d="m16 10 6-4v12l-6-4z"/></svg><span id="format"></span></div>
      <div id="price" hidden></div><div id="recap" hidden><svg class="icon calendar" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M3 10h18M8 3v4m8-4v4M8 14h.2M12 14h.2M16 14h.2M8 17.5h.2M12 17.5h.2"/></svg><span></span></div>
    </div>
  </aside>
  <div class="content">
    <?php $managed = vars('manage_mode') ? vars('appointment_data') : null;
    if ($managed):
        $local = new DateTimeZone(vars('provider_data')['timezone']);
        $zone = new DateTimeZone(vars('customer_data')['timezone'] ?: $local->getName());
        $original = (new DateTimeImmutable($managed['start_datetime'], $local))->setTimezone($zone); ?>
        <details id="manage-booking" class="manage-booking" open>
            <summary>Rendez-vous du <?= e($original->format('d/m/Y à H:i')) ?> · <?= e($zone->getName()) ?></summary>
            <p>Pour le déplacer, choisissez un nouveau créneau ci-dessous.</p>
            <button type="button" class="link cancel-action" id="cancel-open">Annuler le rendez-vous</button>
            <dialog id="cancel-dialog" aria-labelledby="cancel-heading">
                <form method="post" action="<?= e(site_url('booking_cancellation/of/'.$managed['hash'])) ?>">
                    <input type="hidden" name="csrf_token" value="<?= e(vars('csrf_token')) ?>">
                    <input type="hidden" name="cancellation_reason" value="Annulation demandée par la personne ayant réservé.">
                    <h2 id="cancel-heading">Annuler ce rendez-vous ?</h2>
                    <p>Le créneau du <?= e($original->format('d/m/Y à H:i')) ?> sera libéré.</p>
                    <button class="back" type="button" id="cancel-back" autofocus>Conserver le rendez-vous</button>
                    <button type="submit" class="primary">Confirmer l’annulation</button>
                </form>
            </dialog>
        </details>
    <?php endif; ?>
    <ol class="steps" aria-label="Étapes de la réservation">
      <li aria-current="step"><span class="num">1</span><span class="step-name">Créneau</span></li>
      <li><span class="num">2</span><span class="step-name">Coordonnées</span></li>
      <li><span class="num">3</span><span class="step-name">Confirmation</span></li>
    </ol>
    <noscript>Activez JavaScript pour accéder aux disponibilités.</noscript>
    <section id="schedule" aria-labelledby="slotTitle">
      <h2 tabindex="-1" id="slotTitle">Nos prochaines disponibilités</h2>
      <p class="lead" id="instructions">Choisissez le créneau qui vous convient.</p>
      <div class="filters">
        <label id="serviceBox" hidden>Prestation<select id="service"></select></label>
        <label id="providerBox" hidden>Interlocuteur<select id="provider"></select></label>
        <fieldset id="formatBox" hidden><legend>Modalité</legend><div class="modes">
          <label><input type="radio" name="meeting" value="onsite" checked>En Présentiel</label>
          <label><input type="radio" name="meeting" value="video">Visioconférence</label>
        </div></fieldset>
      </div>
      <p class="notice" role="status" id="status" hidden></p>
      <button class="link" id="retry" type="button" hidden>Réessayer</button>
      <div id="short">
        <fieldset id="three" aria-labelledby="slotTitle"></fieldset>
        <button type="button" class="link mode" id="more" aria-controls="planner" aria-expanded="false"><svg class="icon calendar" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M3 10h18M8 3v4m8-4v4M8 14h.2M12 14h.2M16 14h.2M8 17.5h.2M12 17.5h.2"/></svg>Voir les autres dates<svg class="icon next" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 5 7 7-7 7"/></svg></button>
      </div>
      <div id="planner" hidden>
        <div class="pair">
          <div class="cal">
            <div class="monthbar">
              <button type="button" id="prev" aria-label="Mois précédent"><svg class="icon previous" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 5-7 7 7 7"/></svg></button>
              <h3 id="month" aria-live="polite"></h3>
              <button type="button" id="next" aria-label="Mois suivant"><svg class="icon next" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m9 5 7 7-7 7"/></svg></button>
            </div>
            <div class="week" aria-hidden="true"><span>Lun</span><span>Mar</span><span>Mer</span><span>Jeu</span><span>Ven</span><span>Sam</span><span>Dim</span></div>
            <div id="days" role="group" aria-labelledby="month"></div>
          </div>
          <div class="hours">
            <h3 id="chosenDay">Horaires de début</h3>
            <fieldset id="times" aria-labelledby="chosenDay"></fieldset>
          </div>
        </div>
        <p class="chosenInfo" id="chosenInfo" role="status"></p>
        <button type="button" id="fewer" class="link mode"><svg class="icon back" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12H4M11 5l-7 7 7 7"/></svg>Revenir aux suggestions</button>
      </div>
      <div class="actions">
        <div class="timezone">
          <svg class="icon globe" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9.2"/><ellipse cx="12" cy="12" rx="4" ry="9.2"/><path d="M3 12h18"/></svg><span id="cityName"></span><svg class="icon down" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
          <select aria-label="Fuseau horaire" id="zones">
            <option value="Europe/Paris">Paris</option>
            <option value="Europe/Zurich">Zurich</option>
            <option value="Europe/Brussels">Bruxelles</option>
            <option value="Europe/London">Londres</option>
            <option value="America/Toronto">Montréal</option>
            <option value="America/New_York">New York</option>
            <option value="UTC">UTC</option>
          </select>
        </div>
        <button type="button" id="go" class="primary" disabled>Continuer <svg class="icon arrow" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12h17M13 5l7 7-7 7"/></svg></button>
      </div>
    </section>
    <section id="contact" aria-labelledby="detailsTitle" hidden>
      <h2 id="detailsTitle" tabindex="-1">Vos coordonnées</h2>
      <p class="lead">Pour recevoir les informations pratiques de votre rendez-vous.</p>
      <form id="details" method="post" autocomplete="on">
        <div class="fields">
          <label id="orgField">Organisation <small>(facultatif)</small><input name="org" autocomplete="organization" maxlength="100" placeholder="Entreprise ou institution"></label>
          <label class="wide" id="topicField">Quel sujet souhaitez-vous aborder ? <small>(facultatif)</small><textarea name="topic" rows="5" maxlength="400" placeholder="Quelques mots suffisent pour préparer notre échange."></textarea></label>
        </div>
        <div class="actions">
          <button type="button" class="back" id="back1"><svg class="icon back" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12H4M11 5l-7 7 7 7"/></svg>Retour</button>
          <button class="primary" type="submit">Continuer <svg class="icon arrow" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 12h17M13 5l7 7-7 7"/></svg></button>
        </div>
      </form>
    </section>
    <section id="confirm" aria-labelledby="checkTitle" hidden>
      <h2 id="checkTitle" tabindex="-1">Vérifiez votre rendez-vous</h2>
      <p class="lead">Un dernier coup d’œil avant la confirmation.</p>
      <div class="summary">
        <div><h3 id="dateFinal"></h3><p id="hourFinal"></p><p id="modalityFinal"></p><p id="serviceFinal"></p><p id="locationFinal"></p></div>
        <button class="link edit" id="changeTime" type="button">Modifier le créneau</button>
      </div>
      <div class="summary">
        <div><h3 id="who"></h3><p id="mail"></p><p id="company"></p><p id="extra"></p><p id="subject"></p></div>
        <button class="link edit" id="changeContact" type="button">Modifier les coordonnées</button>
      </div>
      <div id="checks">
<?php foreach (['terms_and_conditions'=>'les conditions générales','privacy_policy'=>'la politique de confidentialité'] as $name=>$label): ?>
    <?php if (vars('display_'.$name)): ?>
        <details><summary>Consulter <?= $label ?></summary><?= pure_html(vars($name.'_content')) ?></details>
        <label><input type="checkbox" required name="<?= $name ?>"> J’accepte <?= $label ?></label>
    <?php endif; ?>
<?php endforeach; ?>
<?php if (setting('require_captcha')): ?>
    <?php if (setting('altcha_enabled') === '1'): ?>
        <div id="altcha-widget"></div><input type="hidden" id="altcha-payload">
    <?php else: ?>
        <div class="security"><img id="captcha-img" src="<?= e(site_url('captcha')) ?>" alt="Code de vérification">
        <button id="refreshCaptcha" type="button" class="link">Changer de code</button>
        <label>Recopiez le code <input id="captcha" required autocomplete="off"></label></div>
    <?php endif; ?>
<?php endif; ?>
</div>
      <p role="alert" class="notice" id="bookingError" tabindex="-1" hidden></p>
      <div class="actions">
        <button type="button" class="back" id="back2" ><svg class="icon back" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12H4M11 5l-7 7 7 7"/></svg>Retour</button>
        <button type="button" class="primary" id="book"><?= $managed ? "Enregistrer la modification" : "Confirmer le rendez-vous" ?> <svg class="icon check" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 12 4.5 4.5L19 7"/></svg></button>
      </div>
    </section>
  </div>
</main>
<footer>
<?php if (vars('legal_notice_url')): ?><a href="<?= e(vars('legal_notice_url')) ?>" target="_blank" rel="noopener">Mentions légales</a><?php endif; ?>
<?php if (vars('imprint_url')): ?><a href="<?= e(vars('imprint_url')) ?>" target="_blank" rel="noopener">Informations légales</a><?php endif; ?>
<?php if (vars('display_cookie_notice')): ?><details><summary>Cookies</summary><?= pure_html(vars('cookie_notice_content')) ?></details><?php endif; ?>
</footer>
</div>
<?php
$fields = [];
foreach (['first_name'=>'Prénom','last_name'=>'Nom','email'=>'E-mail','phone_number'=>'Téléphone',
    'address'=>'Adresse','zip_code'=>'Code postal','city'=>'Ville'] as $name=>$label) {
    if (vars('display_'.$name) || vars('require_'.$name)) $fields[] = [$name,$label,(bool) vars('require_'.$name)];
}
for ($i=1;$i<=5;$i++) {
    if (setting('display_custom_field_'.$i)) $fields[] = ['custom_field_'.$i,
        setting('label_custom_field_'.$i) ?: 'Champ '.$i,(bool) setting('require_custom_field_'.$i)];
}
$options = [
    'manage'=>$managed ? [
        'id'=>(int)$managed['id'], 'hash'=>$managed['hash'], 'service'=>(int)$managed['id_services'],
        'provider'=>(int)$managed['id_users_provider'], 'org'=>$managed['owavi_organisation'] ?? '',
        'topic'=>vars('display_notes') ? ($managed['notes'] ?? '') : '',
        'video'=>!empty($managed['meeting_link']), 'zone'=>$zone->getName(),
        'contact'=>array_intersect_key(vars('customer_data'),array_flip(array_column($fields,0)))
    ] : null,
    'services'=>array_map(static fn($s)=>array_intersect_key($s,array_flip(['id','name','duration','meeting_mode','price','currency','location'])), vars('available_services')),
    'providers'=>array_map(static fn($p)=>array_intersect_key($p,array_flip(['id','first_name','last_name','services'])), vars('available_providers')),
    'any'=>(bool) vars('display_any_provider'), 'fields'=>$fields, 'displayNotes'=>(bool) vars('display_notes'),
    'requireNotes'=>(bool) vars('require_notes'), 'zones'=>array_keys(vars('timezones')),
    'timezone'=>setting('default_timezone'), 'jitsi'=>setting('jitsi_enabled') === '1' && setting('owavi_mirotalk_enabled') !== '1',
    'slotsUrl'=>site_url('booking/owavi_slots'), 'registerUrl'=>site_url('booking/register'),
    'confirmationUrl'=>site_url('booking_confirmation/of/'), 'csrf'=>vars('csrf_token'),
];
?>
<script type="application/json" id="portal-data"><?= json_encode($options, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_QUOT|JSON_HEX_APOS|JSON_THROW_ON_ERROR) ?></script>
<?php if (setting('require_captcha') && setting('altcha_enabled') === '1'): ?>
<script src="<?= e(asset_url('assets/vendor/jquery/jquery.min.js')) ?>"></script>
<script src="<?= e(asset_url('assets/js/app.js')) ?>"></script>
<?php component('js_vars_script'); component('js_lang_script'); ?>
<script src="<?= e(asset_url('assets/js/utils/url.js')) ?>"></script>
<script src="<?= e(asset_url('assets/js/utils/altcha.js')) ?>"></script>
<?php endif; ?>
<script src="<?= e(asset_url('assets/js/pages/owavi_booking.js', null, false)) ?>"></script>
</body></html>
