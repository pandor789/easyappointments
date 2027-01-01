document.addEventListener('DOMContentLoaded', () => {
    const $root = $('#data-maintenance');
    if (!$root.length) return;
    const fr = $root.attr('data-fr') === '1', t = (a,b) => fr ? a : b;
    let current = null, busy = false;
    const $confirm = $('#maintenance-confirmation'), $execute = $('#maintenance-execute'),
        $status = $('#maintenance-status'), $panel = $('#maintenance-plan');
    const invalidate = () => { current = null; $panel.addClass('d-none'); $confirm.val(''); $execute.prop('disabled', true); };
    const prepare = plan => {
        current.plan = plan;
        $panel.removeClass('d-none');
        const reasons = {
            mail_disabled: t('Activez les notifications aux clients avant toute annulation future.', 'Enable customer notifications before cancelling future bookings.'),
            missing_email: t('Corrigez les adresses manquantes ou invalides.', 'Correct missing or invalid customer email addresses.'),
            google_legacy: t('Google actif : traitement en masse non validé.', 'Google active: bulk action not validated.'),
            appointments_remaining: t('Des rendez-vous existent encore.', 'Appointments remain.'),
            notifications_remaining: t('Des notifications restent à traiter.', 'Unresolved notifications remain.'),
            disable_booking_first: t('Désactivez temporairement les réservations publiques.', 'Temporarily disable public booking.'),
        };
        $('#maintenance-summary').text(t('Lot : ', 'Batch: ') + plan.batch +
            ' · ' + t('À venir : ', 'Future: ') + plan.future + ' · ' + t('Anciens / fiches : ', 'Past / records: ') + plan.prior +
            ' · ' + t('Protégés : ', 'Protected: ') + plan.blocked + (plan.reason ? ' · ' + reasons[plan.reason] : ''));
        $('#maintenance-phrase').text(plan.phrase);
        $confirm.val('').prop('disabled', Boolean(plan.reason) || !plan.batch);
        $execute.prop('disabled', true);
    };
    function request(action, data) {
        return $.post(App.Utils.Url.siteUrl('data_maintenance/' + action), {csrf_token: vars('csrf_token'), ...data});
    }
    $('#maintenance-provider').on('change', invalidate);
    $('.maintenance-preview').on('click', function () {
        if (busy) return;
        invalidate(); busy = true;
        const kind = $(this).data('kind'), provider_id = kind === 'calendar' ? $('#maintenance-provider').val() : 0;
        current = {kind, provider_id};
        request('preview', {kind, provider_id}).done(r => { if (r.success && current) prepare(r.plan); })
            .fail(() => { invalidate(); $status.text(t('Prévisualisation impossible.', 'Preview failed.')); })
            .always(() => { busy = false; });
    });
    $confirm.on('input', () => $execute.prop('disabled', !current?.plan || !current.plan.batch ||
        current.plan.reason || $confirm.val() !== current.plan.phrase || busy));
    $execute.on('click', () => {
        if (busy || !current?.plan || $confirm.val() !== current.plan.phrase) return;
        busy = true; $execute.prop('disabled', true);
        const {kind, provider_id, plan} = current;
        request('execute', {kind, provider_id, fingerprint: plan.fingerprint, confirmation: $confirm.val()})
            .done(r => { if (r.success && current) { $status.text(t('Éléments traités : ', 'Processed: ') + r.processed +
                t('. Vérifiez la synchronisation et la file de notifications.', '. Check synchronization and the notification queue.')); prepare(r.plan); } })
            .fail(() => { invalidate(); $status.text(t('Action interrompue. Refaire une prévisualisation ; un lot peut être partiellement traité.', 'Action stopped. Preview again; the batch may be partially processed.')); })
            .always(() => { busy = false; });
    });
});
