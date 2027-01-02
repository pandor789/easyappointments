/** Customer records only. Calendar previews and cancellations live in the provider list. */
document.addEventListener('DOMContentLoaded', () => {
    const root = document.getElementById('data-maintenance');
    if (!root) return;
    const t = (fr,en) => root.dataset.fr === '1' ? fr : en;
    const el = key => document.getElementById('maintenance-'+key);
    const preview = root.querySelector('.maintenance-preview');
    const confirm = el('confirmation'), execute = el('execute'), panel = el('plan');
    const shortcut = document.getElementById('purge-shortcut');
    let ready = null, busy = false;
    function invalidate() {
        ready = null;
        if (shortcut) shortcut.hidden = true;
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
        const protectedText = t('Fiches clients','Protected customer records')+' · '+total+'. ';
        const summaries = {
            appointments_remaining: t('Rendez-vous restants, tous organisateurs confondus','Remaining appointments across all organizers')+' · '+plan.appointments+'. '+
                t('Ouvrez les listes concernées pour consulter les rendez-vous.', 'Open the relevant lists to review the bookings.'),
            notifications_remaining: t('Notifications en attente ou à vérifier','Notifications pending or requiring review')+' · '+plan.notifications+'. '+
                t('Pour conserver ces envois, vérifiez la file. Pour les abandonner, utilisez l’effacement complet.', 'Check synchronization and the notification queue.'),
            disable_booking_first: t('Désactivez temporairement la réservation publique pour effacer uniquement les fiches.', 'Temporarily disable public booking before erasing records.'),
        };
        if (reason) {
            if (shortcut) shortcut.hidden = false;
            el('title').textContent = t('Effacement des fiches seules','Customer records only');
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

// Global booking cancellation is independent from customer record erasure.
document.addEventListener('DOMContentLoaded', () => {
    if (!document.getElementById('ea-reset')) return;
    const get = key => document.getElementById('reset-'+key);
    const t = (fr,en) => document.getElementById('data-maintenance').dataset.fr==='1' ? fr : en;
    const code=get('code'), waive=get('waive'), submit=get('submit'), details=get('details');
    let plan=null, busy=false;
    const show = value => {get('status').textContent=value;};
    const check = () => {
        submit.disabled=busy || !plan?.phrase || code.value!==plan.phrase || (plan.missing>0 && !waive.checked);
        get('preview').disabled=get('close').disabled=code.disabled=waive.disabled=busy;
    };
    const reset = () => {
        plan=null; code.value=''; waive.checked=false;
        get('panel').hidden=get('consent').hidden=true;
        details.replaceChildren(); check();
    };
    const node = (name,text,cls='') => {
        const element=document.createElement(name);
        element.textContent=text; element.className=cls;
        return element;
    };
    function render(data) {
        plan=data;
        if (!plan.count) {
            show(t('Aucun rendez-vous EA à supprimer. Aucun calendrier externe ne sera modifié par cette commande.',
                'No EA bookings to remove. This action will not change any external calendar.'));
            return;
        }
        show(t('Aperçu de tous les organisateurs. Aucun changement effectué.','All organizers preview. No changes made.'));
        get('panel').hidden=false;
        get('total').textContent=plan.count;
        get('notices').textContent=plan.notify;
        get('mirrors').textContent=plan.mirrors;
        get('impact').textContent=t('Déjà commencés, sans notification','Already started, no mail')+' · '+plan.prior+
            '  /  '+t('Anciennes copies vérifiées incluses','Verified legacy copies included')+' · '+plan.legacy+
            '  /  '+t('Protégés, suppression locale uniquement','Protected, local removal only')+' · '+plan.preserved;
        for (const p of plan.summary) {
            const group=node('details','','border rounded p-2 mb-2');
            group.append(node('summary',p.name+' · '+p.zone+' · '+p.count+t(' rendez-vous',' bookings'),'text-break fw-semibold'));
            const list=node('ul','','my-2 ps-4');
            list.style.maxHeight='17rem'; list.style.overflowY='auto'; list.tabIndex=0;
            const mail={past:t('déjà commencé','started'),notify:t('notification','notify'),disabled:t('envoi désactivé','mail disabled'),
                absent:t('e-mail absent','no email'),invalid:t('e-mail invalide','invalid email')};
            for (const row of p.rows) {
                const effect = row.identity==='instance'?t('copie Baïkal de cette installation à retirer','remove this installation’s mirror'):
                    row.identity==='legacy'?t('ancienne copie vérifiée à retirer','remove verified older copy'):
                    row.problem?t('protégé, retrait local uniquement','protected, local removal only'):t('local uniquement','local only');
                const [y,m,d]=row.start.slice(0,10).split('-');
                list.append(node('li','#'+row.id+' · '+[d,m,y].join('/')+' '+row.start.slice(11,16)+' · '+effect+' · '+mail[row.mail],'py-1 text-break'));
            }
            group.append(list); details.append(group);
        }
        if (plan.mailOff) {
            show(t('Activez les e-mails clients dans les paramètres de réservation puis actualisez cet aperçu.',
                'Enable customer notifications in Booking settings and refresh this preview.'));
            return;
        }
        get('consent').hidden=false;
        get('exception').hidden=!plan.missing;
        get('missing').textContent=t('J’accepte d’annuler sans envoi les rendez-vous futurs sans e-mail valide',
            'I agree to cancel future bookings without a valid recipient without sending email')+' ('+plan.missing+').';
        get('phrase').textContent=plan.phrase;
    }
    async function request(apply) {
        if (busy || (apply && submit.disabled)) return;
        const body={csrf_token:vars('csrf_token'),action:apply?'execute':'preview'};
        if (apply) Object.assign(body,{confirmation:code.value,fingerprint:plan.fingerprint,ack_missing:waive.checked?'1':'0'});
        busy=true; reset();
        show(apply?t('Annulation en cours…','Cancelling…'):t('Vérification…','Checking…'));
        try {
            const response=await fetch(App.Utils.Url.siteUrl('data_maintenance/clear_reservations'),{
                method:'POST',headers:{'X-Requested-With':'XMLHttpRequest'},credentials:'same-origin',cache:'no-store',
                redirect:'error',body:new URLSearchParams(body),
            });
            if (!response.ok) throw Error();
            const data=await response.json();
            if (!data.success || !data.result) throw Error();
            const r=data.result;
            if (!apply) render(r);
            else {
                show(t('Réservations annulées','Bookings cancelled')+' · '+r.processed+'  /  '+t('Notifications en file','Notifications queued')+' · '+r.queued+
                    '  /  '+t('Sans e-mail par dérogation','Mail waived')+' · '+r.silent+'  /  '+t('Retraits Baïkal à vérifier','Baikal removals to verify')+' · '+r.mirrors);
                document.querySelectorAll('#provider-directory a[data-provider] .text-primary').forEach(el=>{
                    el.textContent=t('0 rendez-vous · Voir la liste →','0 bookings · View list →');
                });
                document.getElementById('maintenance-plan').hidden=true;
            }
        } catch {
            reset(); show(t('Résultat non confirmé. Vérifiez les listes et relancez l’aperçu avant toute autre action.',
                'Result unconfirmed. Check the lists and refresh the preview before any further action.'));
        } finally {busy=false;check();get('status').focus();}
    }
    code.oninput=waive.onchange=check;
    submit.onclick=()=>request(true);
    get('preview').onclick=()=>request(false);
    get('close').onclick=()=>{reset();show('');get('preview').focus();};
    window.addEventListener('pageshow', event=>{if(event.persisted){reset();show('');}});
});

// Explicit no-mail reset. The ordinary preview cannot enable this action.
document.addEventListener('DOMContentLoaded', () => {
    const byId = id => document.getElementById(id);
    if (!byId('reset-data')) return;
    const t = (fr,en) => byId('data-maintenance').dataset.fr === '1' ? fr : en;
    const get = key => byId('purge-'+key);
    const code = get('code'), submit = get('submit'), status = get('status');
    let plan = null, busy = false;
    function check() {
        submit.disabled = busy || !plan?.phrase || plan.phrase !== code.value;
        get('preview').disabled = get('close').disabled = byId('purge-shortcut').disabled = busy;
    }
    function close() {
        plan = null;
        code.value = status.textContent = get('phrase').textContent = '';
        get('panel').hidden = true;
        check();
    }
    function render(r) {
        if (!r.phrase) {
            status.textContent = t('Aucune fiche, aucun rendez-vous et aucune notification à effacer.',
                'No customer, appointment or notification records to erase.');
            return;
        }
        plan = r;
        status.textContent = t('Aperçu uniquement. Aucune modification.','Preview only. No changes made.');
        for (const key of ['customers','count','pending','phrase']) get(key).textContent = r[key];
        get('mail').textContent = t('Historique des suppressions à effacer','Deleted bookings history to erase')+' · '+r.history+'  /  '+
            t('Rendez-vous à venir','Future bookings')+' · '+r.future+'  /  '+
            t('Entrées de la file à effacer, historique compris','Queue records to erase, including history')+' · '+r.queue+
            '  /  '+t('Envois au résultat incertain','Unconfirmed deliveries')+' · '+r.uncertain;
        get('dav').textContent = t('Copies Baïkal à retirer après vérification lors de la synchronisation','Baikal copies to remove after verification at sync')+
            ' · '+r.mirrors+'  /  '+t('Dont anciennes copies','Including legacy copies')+' · '+r.legacy+
            '  /  '+t('Rendez-vous protégés, retrait local uniquement','Protected bookings, local removal only')+' · '+r.preserved;
        get('panel').hidden = false;
    }
    async function request(apply) {
        if (busy || (apply && submit.disabled)) return;
        const data = {action:apply?'execute':'preview',csrf_token:vars('csrf_token')};
        if (apply) Object.assign(data,{confirmation:code.value,ticket:plan.ticket});
        busy = true;
        close();
        status.textContent = apply ? t('Effacement en cours…','Erasing…') : t('Vérification…','Checking…');
        status.focus();
        try {
            const response = await fetch(App.Utils.Url.siteUrl('data_maintenance/reset_data'),{
                method:'POST',headers:{'X-Requested-With':'XMLHttpRequest'},credentials:'same-origin',
                redirect:'error',cache:'no-store',body:new URLSearchParams(data),
            });
            if (!response.ok) throw Error();
            const {success,result:r} = await response.json();
            if (!success || !r) throw Error();
            if (!apply) render(r);
            else {
                byId('reset-close').click();
                byId('maintenance-plan').hidden = true;
                byId('maintenance-status').textContent = '';
                document.querySelectorAll('#provider-directory a[data-provider] .text-primary').forEach(el=>{
                    el.textContent = t('0 rendez-vous · Voir la liste →','0 bookings · View list →');
                });
                status.textContent = t('Effacement terminé. Fiches','Reset complete. Customers')+' · '+r.customers+
                    '  /  '+t('Rendez-vous','Bookings')+' · '+r.count+'  /  '+t('Notifications abandonnées','Discarded notifications')+
                    ' · '+r.pending+'  /  '+t('Retraits Baïkal à vérifier','Baikal removals to verify')+' · '+r.mirrors;
            }
        } catch {
            close();
            status.textContent = t('Résultat non confirmé. Actualisez l’aperçu pour vérifier les données restantes.',
                'Result unconfirmed. Refresh the preview to check remaining records.');
        } finally {
            busy = false;
            check();
            status.focus();
        }
    }
    code.oninput = check;
    get('preview').onclick = byId('purge-shortcut').onclick = () => request(false);
    submit.onclick = () => request(true);
    get('close').onclick = () => { close(); get('preview').focus(); };
    window.addEventListener('pageshow', event => { if (event.persisted) close(); });
});
