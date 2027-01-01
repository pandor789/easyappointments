/** Customer records only. Calendar previews and cancellations live in the provider list. */
document.addEventListener('DOMContentLoaded', () => {
    const root = document.getElementById('data-maintenance');
    if (!root) return;
    const t = (fr,en) => root.dataset.fr === '1' ? fr : en;
    const el = key => document.getElementById('maintenance-'+key);
    const preview = root.querySelector('.maintenance-preview');
    const confirm = el('confirmation'), execute = el('execute'), panel = el('plan');
    let ready = null, busy = false;
    function invalidate() {
        ready = null;
        panel.hidden = el('confirm-controls').hidden = true;
        confirm.value = el('phrase').textContent = execute.textContent = '';
        execute.disabled = confirm.disabled = true;
        el('links').replaceChildren();
    }
    function render(plan) {
        invalidate();
        panel.hidden = false;
        const reason = plan.reason;
        const total = plan.blocked + plan.prior;
        const protectedText = t('Fiches clients protégées','Protected customer records')+' · '+total+'. ';
        const summaries = {
            appointments_remaining: t('Rendez-vous restants, tous prestataires confondus','Remaining appointments across all providers')+' · '+plan.appointments+'. '+
                t('Ouvrez les listes concernées pour consulter les rendez-vous.', 'Open the relevant lists to review the bookings.'),
            notifications_remaining: t('Notifications en attente ou à vérifier','Notifications pending or requiring review')+' · '+plan.notifications+'. '+
                t('Vérifiez la synchronisation et la file d’envoi.', 'Check synchronization and the notification queue.'),
            disable_booking_first: t('Désactivez temporairement la réservation publique avant tout effacement.', 'Temporarily disable public booking before erasing records.'),
        };
        if (reason) {
            el('title').textContent = t('Effacement des fiches bloqué','Customer erasure blocked');
            el('summary').textContent = protectedText+(summaries[reason] || t('Vérification requise.', 'Review required.'));
            if (reason === 'appointments_remaining') {
                let shown = 0;
                for (const p of plan.providers || []) {
                    if (!p.count) continue;
                    const link = document.createElement('a'), url = new URL(root.dataset.agenda);
                    url.searchParams.set('provider_id', p.id);
                    link.href = url.href;
                    link.dataset.provider = p.id;
                    link.className = 'btn btn-outline-primary text-break';
                    link.textContent = p.name+' · n° '+p.id+' · '+p.count+t(' rendez-vous · Voir la liste →',' appointments · View list →');
                    el('links').append(link);
                    shown += p.count;
                }
                if (shown < plan.appointments) el('summary').textContent += ' '+t('Certains rendez-vous nécessitent une vérification administrative.', 'Some bookings require an administrative review.');
            }
        } else if (!plan.batch || !plan.phrase) {
            el('title').textContent = t('Aucune fiche à effacer','No records to erase');
            el('summary').textContent = '';
        } else {
            ready = plan;
            el('title').textContent = t('Effacement définitif des fiches clients','Permanently erase customer records');
            el('summary').textContent = t('Fiches restantes','Remaining records')+' · '+total+' — '+t('Ce lot','This batch')+' · '+plan.batch;
            el('phrase').textContent = plan.phrase;
            execute.textContent = t('Effacer les fiches de ce lot','Erase these records')+' ('+plan.batch+')';
            el('confirm-controls').hidden = confirm.disabled = false;
        }
        el('title').focus();
    }
    function request(apply) {
        if (busy || (apply && (!ready || confirm.value !== ready.phrase))) return;
        const data = {csrf_token:vars('csrf_token'),kind:'customers',provider_id:0};
        if (apply) Object.assign(data,{fingerprint:ready.fingerprint, confirmation:confirm.value});
        busy = preview.disabled = true;
        invalidate();
        el('status').textContent = t('Vérification en cours…','Checking…');
        $.post(App.Utils.Url.siteUrl('data_maintenance/'+(apply?'execute':'preview')),data)
            .done(result => {
                if (!result.success || !result.plan) {
                    el('status').textContent = t('Actualisez la page et refaites un aperçu.', 'Refresh this page and try a new preview.');
                    return;
                }
                el('status').textContent = apply ? t('Fiches effacées','Records erased')+' · '+result.processed : '';
                render(result.plan);
            })
            .fail(() => {
                invalidate();
                el('status').textContent = apply ? t('Traitement interrompu. Vérifiez les fiches restantes avant un nouvel aperçu.', 'Interrupted. Check remaining records before requesting a fresh preview.') :
                    t('Aperçu indisponible. Aucun changement.', 'Preview unavailable. No changes made.');
            })
            .always(() => { busy = preview.disabled = false; });
    }
    preview.onclick = () => request(false);
    confirm.oninput = () => { execute.disabled = busy || !ready || confirm.value !== ready.phrase; };
    execute.onclick = () => request(true);
    window.addEventListener('pageshow', event => { if (event.persisted) invalidate(); });
});
