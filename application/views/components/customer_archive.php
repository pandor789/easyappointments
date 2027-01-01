<?php $tr = static fn($fr,$en) => config('language') === 'french' ? $fr : $en; ?>
<section id="customer-archive" class="card p-3 p-md-4 mb-4" aria-labelledby="archive-title">
    <h4 id="archive-title"><?= $tr('Clients et rendez-vous', 'Customers and appointments') ?></h4>
    <p><?= $tr('L’archive chiffrée comprend les fiches et les rendez-vous EA passés et futurs. Conservez la phrase secrète séparément. La restauration nécessite le même LAB et la même URL et le même mot de passe de base de données.', 'The encrypted archive includes customers and all past and future EA appointments. Keep your passphrase separately. Restore requires the same LAB URL and database password.') ?></p>
    <fieldset id="archive-fields">
        <label for="archive-pass" class="form-label"><?= $tr('Phrase secrète de l’archive (16 caractères minimum)', 'Archive passphrase (at least 16 characters)') ?></label>
        <input id="archive-pass" type="password" class="form-control mb-2" minlength="16" maxlength="512" autocomplete="new-password">
        <div class="d-flex flex-wrap gap-2 mb-3">
            <input id="archive-repeat" autocomplete="new-password" class="form-control" type="password" maxlength="512"
                aria-label="<?= $tr('Répéter pour exporter','Repeat to export') ?>" placeholder="<?= $tr('Répéter la phrase pour exporter', 'Repeat your passphrase to export') ?>">
            <button type="button" class="btn btn-primary" id="archive-export"><?= $tr('Exporter les clients et leurs rendez-vous', 'Export customers and appointments') ?></button>
        </div>
        <h5><?= $tr('Restaurer une archive', 'Restore an archive') ?></h5>
        <p><?= $tr('Aucun remplacement. Les rendez-vous restaurés restent locaux, occupent les créneaux et disposent de nouveaux liens de gestion. Aucun email ne sera envoyé. Les calendriers externes, comptes, consentements et paramètres ne sont pas restaurés.', 'No overwrites. Restored appointments occupy their slots, remain local and have new management links. No emails are sent. External calendars, accounts, consents and settings are excluded.') ?></p>
        <input type="file" id="archive-file" class="form-control mb-2" accept=".owavi" aria-label="<?= $tr('Archive chiffrée','Encrypted archive') ?>">
        <button type="button" id="archive-preview" class="btn btn-outline-primary"><?= $tr('Prévisualiser la restauration','Preview restore') ?></button>
        <div id="archive-plan" hidden class="mt-3">
            <label for="archive-confirm"><?= $tr('Saisir RESTAURER pour valider cet aperçu', 'Type RESTAURER to confirm this preview') ?></label>
            <input class="form-control my-2" id="archive-confirm" autocomplete="off">
            <button type="button" id="archive-restore" class="btn btn-warning" disabled><?= $tr('Restaurer les données manquantes','Restore missing records') ?></button>
        </div>
    </fieldset>
    <p role="status" id="archive-status" class="mb-0 mt-2"></p>
</section>
