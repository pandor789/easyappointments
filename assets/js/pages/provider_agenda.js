/** Provider history uses the calendar's permissions and native editor. No side effects on navigation. */
document.addEventListener('DOMContentLoaded', () => {
    const el = key => document.getElementById('rdv-' + key);
    const root = el('list');
    if (!root) return;
    const t = (fr,en) => root.dataset.fr === '1' ? fr : en;
    const grid = document.getElementById('calendar-page');
    const provider = el('provider'), search = el('search'), dialog = el('review');
    let page = 1, period = 'all', generation = 0, pending, editing = false, focusAfterEdit;
    let clearing = false, plan = null;
    const panelButtons = [...root.querySelectorAll('[data-period]')];
    const request = async (path, data) => {
        const response = await fetch(App.Utils.Url.siteUrl(path), {
            method:'POST', cache:'no-store', credentials:'same-origin', redirect:'error',
            headers:{'X-Requested-With':'XMLHttpRequest'},
            body:new URLSearchParams({csrf_token:vars('csrf_token'),provider_id:provider.value,...data}),
        });
        if (!response.ok) throw Error('http');
        const result = await response.json();
        if (!result.success) throw Error('agenda');
        return result;
    };
    const agenda = data => request('calendar/provider_agenda',data);
    const maintenance = (action, data={}) => request('data_maintenance/'+action,{kind:'calendar',...data});
    const node = (tag, cls, value) => {
        const n = document.createElement(tag);
        if (cls) n.className = cls;
        n.textContent = value ?? '';
        return n;
    };
    const announce = (value='') => {
        el('feedback').hidden = !value;
        el('feedback').textContent = value;
    };
    const date = sql => {
        const [year,month,day] = sql.slice(0,10).split('-');
        return [day,month,year].join('/');
    };
    const clock = sql => sql.slice(11,16);
    const pair = (cls,title,detail) => {
        const block = node('div',cls);
        block.append(node('strong','',title),node('small','',detail));
        return block;
    };
    function row(a, revision) {
        const item = node('article','rdv-row'+(a.future?' rdv-upcoming':''));
        item.dataset.id = a.id;
        const end = (date(a.start_datetime)===date(a.end_datetime)?'':date(a.end_datetime)+' ')+clock(a.end_datetime);
        const info = node('div','rdv-extra');
        info.id = 'rdv-detail-'+a.id;
        info.hidden = true;
        const actions = node('div','rdv-actions');
        const who = [a.first_name,a.last_name].filter(Boolean).join(' ');
        item.append(pair('rdv-when',date(a.start_datetime),clock(a.start_datetime)+' – '+end),
            pair('',who || t('Client','Customer'),a.owavi_organisation || 'N° '+a.id),
            pair('',a.service,[a.status,a.owavi_organisation?'N° '+a.id:''].filter(Boolean).join(' · ')),
            actions,info);
        const delivery = node('div','rdv-delivery');
        for (const role of ['customer','provider']) {
            const current=a.delivery?.[role];
            if (!current) continue;
            const label=App.Components.AppointmentsModal.deliveryLabel;
            const name=role==='customer'?t('Client','Customer'):t('Organisateur','Organizer');
            const badge=node('span','rdv-mail-status',name+' · '+label(current.state));
            badge.dataset.state=current.state;
            if (current.last) {
                const time=node('small','',current.last.slice(0,16)+' UTC');
                if(current.previous!==current.state) time.textContent=label(current.previous)+' · '+time.textContent;
                badge.append(time);
            }
            delivery.append(badge);
        }
        item.insertBefore(delivery,info);
        const view = node('button','btn btn-light rdv-view',t('Consulter','View'));
        view.type = 'button';
        view.setAttribute('aria-controls',info.id);
        view.setAttribute('aria-expanded','false');
        actions.append(view);
        view.onclick = async () => {
            if (!info.hidden) {
                info.hidden = true;
                view.setAttribute('aria-expanded','false');
                return;
            }
            view.disabled = true;
            try {
                const {detail} = await agenda({action:'detail',appointment_id:a.id});
                if (revision !== generation) return;
                info.replaceChildren(node('strong','','N° '+a.id+' · '+who));
                for (const value of [detail.email,detail.phone,detail.location,detail.notes]) {
                    if (value) info.append(node('p','',value));
                }
                info.hidden = false;
                view.setAttribute('aria-expanded','true');
            } catch {
                announce(t('Fiche indisponible. Actualisez la liste.','Details unavailable. Refresh the list.'));
            } finally { view.disabled = false; }
        };
        if (root.dataset.edit !== '1') return item;
        const edit = node('button','btn btn-outline-primary rdv-edit',t('Modifier','Edit'));
        edit.type = 'button';
        actions.append(edit);
        edit.onclick = async () => {
            edit.disabled = true;
            try {
                const {appointment} = await agenda({action:'edit',appointment_id:a.id});
                if (revision !== generation || dialog?.open || root.hidden) return;
                editing = true;
                focusAfterEdit = a.id;
                App.Utils.CalendarDefaultView.populateAppointmentModal(appointment);
            } catch {
                editing = false;
                announce(t('Modification indisponible. Vérifiez vos droits et l’état du rendez-vous.',
                    'Cannot edit. Check your permissions and the appointment status.'));
            } finally { edit.disabled = false; }
        };
        return item;
    }
    async function refresh(reset=false) {
        clearTimeout(pending);
        const revision = ++generation;
        if (reset) page = 1;
        el('pages').hidden = true;
        el('results').replaceChildren();
        el('results').setAttribute('aria-busy','true');
        if (el('danger')) {
            el('danger').hidden = !provider.value;
            el('clear').disabled = true;
        }
        panelButtons.forEach(btn => {
            btn.setAttribute('aria-pressed',String(period === btn.dataset.period));
            el('count-'+btn.dataset.period).textContent = '';
        });
        if (!provider.value) {
            el('results').removeAttribute('aria-busy');
            el('status').textContent = provider.options.length === 1 ?
                t('Aucun organisateur accessible avec ce compte.', 'No organizers available to this account.') :
                t('Choisissez un organisateur pour afficher ses rendez-vous.', 'Select an organizer to see bookings.');
            return;
        }
        el('status').textContent = t('Chargement…','Loading…');
        try {
            const result = await agenda({action:'list',period,page,search:search.value.trim()});
            if (revision !== generation || String(result.provider) !== provider.value) return;
            page = result.page;
            panelButtons.forEach(b => el('count-'+b.dataset.period).textContent = result.counts[b.dataset.period]);
            el('status').textContent = (result.rows.length ?
                t('Horaires de l’organisateur','Organizer time')+' · '+result.timezone+' · '+t('Rendez-vous EA uniquement','EA appointments only') :
                t('Aucun rendez-vous correspondant.','No matching appointments.'));
            el('results').replaceChildren(...result.rows.map(a=>row(a,revision)));
            el('pages').hidden = result.pages <= 1;
            el('position').textContent = page+' / '+result.pages;
            el('prev').disabled = page <= 1;
            el('next').disabled = page === result.pages;
            if (el('clear')) el('clear').disabled = false; // Protected records may be absent from the editable list.
            if (focusAfterEdit) {
                (root.querySelector('[data-id="'+Number(focusAfterEdit)+'"] .rdv-edit') || el('heading')).focus({preventScroll:true});
                focusAfterEdit = null;
            }
        } catch {
            if (revision === generation) el('status').textContent = t('Liste indisponible. Utilisez Actualiser.','Cannot load appointments. Try Refresh.');
        } finally {
            if (revision === generation) el('results').removeAttribute('aria-busy');
        }
    }
    // Keep the list address usable after login, reload, browser back and forward.
    // Only the provider ID is in the URL. No search terms, contact data or action flags.
    const entry = el('open'), back = el('back');
    const address = () => {
        const url = new URL(entry.href);
        if (provider.value) url.searchParams.set('provider_id',provider.value);
        return url.href;
    };
    const showList = requested => {
        provider.value = requested || '';
        if (!requested && provider.options.length === 2) provider.selectedIndex = 1;
        grid.hidden = true;
        root.hidden = false;
        search.value = ''; period = 'all'; announce(); refresh(true);
        el('heading').focus({preventScroll:true});
        window.scrollTo(0,0);
        if (requested && !provider.value) {
            announce(t('Organisateur indisponible pour ce compte.', 'Organizer unavailable for this account.'));
        }
    };
    const showGrid = () => {
        ++generation; clearTimeout(pending);
        if (dialog?.open) dialog.close();
        root.hidden = true;
        grid.hidden = false;
        el('results').replaceChildren();
        const option = document.querySelector('#select-filter-item option[type="provider"][value="'+Number(provider.value)+'"]');
        if (option) { option.selected = true; window.jQuery('#select-filter-item').trigger('change'); }
        else window.jQuery('#reload-appointments').trigger('click');
        window.dispatchEvent(new Event('resize'));
        entry.focus();
    };
    const plainClick = event => !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey && !event.button;
    entry.onclick = event => {
        if (!plainClick(event)) return;
        event.preventDefault();
        const current = document.querySelector('#select-filter-item option:checked');
        showList(current?.getAttribute('type') === 'provider' ? current.value : '');
        history.pushState(null,'',address());
    };
    back.onclick = event => {
        if (!plainClick(event)) return;
        event.preventDefault();
        if (clearing) return;
        history.pushState(null,'',back.href);
        showGrid();
    };
    const restoreLocation = () => {
        const params = new URL(location.href).searchParams;
        if (clearing) { history.replaceState(null,'',address()); return; }
        if (dialog?.open) dialog.close();
        if (params.get('view') === 'list') showList(params.get('provider_id'));
        else if (!root.hidden) showGrid();
    };
    window.addEventListener('popstate',restoreLocation);
    if (!root.hidden) restoreLocation();
    window.jQuery('#appointments-modal').on('hidden.bs.modal', () => {
        if (editing && !root.hidden) { editing = false; refresh(); }
    });
    provider.onchange = () => { history.replaceState(null,'',address()); announce(); search.value = ''; period = 'all'; refresh(true); };
    panelButtons.forEach(b => b.onclick = () => { period = b.dataset.period; refresh(true); });
    search.oninput = () => { clearTimeout(pending); pending = setTimeout(()=>refresh(true),240); };
    el('prev').onclick = () => { --page; refresh(); el('heading').focus(); };
    el('next').onclick = () => { ++page; refresh(); el('heading').focus(); };
    el('refresh').onclick = () => { announce(); refresh(); };

    if (!dialog) return;
    const input = el('confirm'), apply = el('apply'), include = el('include'), scope = el('scope');
    let fix = null, loading = false, owner = '', serial = 0;
    const mode = el('mode'), ack = el('ack');
    const problems = {
        google:t('Lien Google actif. Vérifiez le compte Google.','Check the Google calendar link.'),
        customer:t('Fiche client introuvable ou rôle incorrect. Vérifiez les clients.','Customer missing or invalid. Review customers.'),
        unknown:t('Identifiant Baïkal sans historique vérifiable.','Calendar ID without verified history.'),
        offline:t('Connexion Baïkal désactivée. Vérifiez la source d’origine.','Baikal disabled. Review the original source.'),
        archive:t('Restauration locale avec un ancien lien.','Local archive with a historic mapping.'),
        other_source:t('Autre organisateur ou ancien calendrier. Vérifiez la source.','Another organizer or previous calendar. Review source.'),
        unverified:t('Origine ou version non vérifiée. Audit Baïkal nécessaire.','Unverified source or revision. Review Baikal.'),
        modified:t('Modification locale non vérifiée. Contrôlez la synchronisation.','Unverified local edit. Check sync.'),
        duplicate:t('Plusieurs liens vers la même copie. Vérifiez les doublons.','Multiple links to the same copy. Check duplicates.'),
        mismatch:t('Identifiants de calendrier différents. Vérifiez les doublons.','Calendar IDs differ. Check duplicates.'),
        pending:t('Opération Baïkal en attente. Contrôlez le journal.','Pending Baikal operation. Check the journal.'),
        conflict:t('Conflit de synchronisation à examiner dans Baïkal.','Review the sync conflict in Baikal.'),
        relink:t('Lien local suspendu ou incomplet. Vérification possible.','Local link missing or suspended. Verification available.'),
    };
    const mail = {
        excluded:t('Hors de la sélection','Outside selected scope'),
        notify:t('Annulation par e-mail','Cancellation email'),
        past:t('Déjà commencé · aucun envoi','Already started · no mail'),
        disabled:t('Notifications client désactivées','Customer notifications disabled'),
        absent:t('Adresse absente','Missing address'),
        invalid:t('Adresse invalide','Invalid address'),
    };
    const lacks = r => ['absent','invalid'].includes(r.mail);
    const check = () => {
        const busy = clearing || loading;
        el('dismiss').disabled = clearing;
        const blocked = !plan?.batch || Boolean(plan?.reason) || Boolean(fix);
        el('check').hidden = apply.hidden = blocked;
        mode.disabled = ack.disabled = busy || Boolean(fix);
        apply.disabled = busy || blocked || plan?.mode !== mode.value || (mode.value!=='standard' && !ack.checked) || plan?.includeMissing !== include.checked || input.value !== plan?.phrase;
        include.disabled = busy || Boolean(fix);
        input.disabled = busy;
        scope.disabled = busy || Boolean(fix);
        el('fix-back').disabled = busy;
        el('fix-apply').disabled = busy || !fix || el('fix-input').value !== 'RELIER '+fix?.id;
        el('fix').hidden = !fix;
        el('audit').querySelectorAll('button').forEach(b=>b.disabled=busy||Boolean(fix));
    };
    const resetCode = () => { ack.checked=false; input.value=''; el('fix-input').value=''; fix=null; };
    const renderRows = () => {
        const box = el('audit');
        box.replaceChildren();
        const matches = plan.details.filter(r=>scope.value==='all' || (scope.value==='missing' && lacks(r)) ||
            (scope.value==='selected' && r.selected) || (scope.value==='protected' && r.problem));
        matches.sort((a,b)=>Number(lacks(b))-Number(lacks(a)) || Number(!!b.problem)-Number(!!a.problem));
        for (const r of matches) {
            const line = node('div','rdv-audit-line');
            line.dataset.mode = r.problem ? (r.selected?'local':'kept') : lacks(r) ? 'missing' : 'regular';
            line.dataset.appointment = r.id;
            line.append(node('strong','','#'+r.id+' · '+(r.client || t('Fiche à vérifier','Review record'))+
                ' · '+date(r.start)+' '+clock(r.start)+' – '+(date(r.end)===date(r.start)?'':date(r.end)+' ')+clock(r.end)));
            const choice = r.selected ? (r.problem?t('Supprimer dans le LAB uniquement','Remove in LAB only'):t('Supprimer','Delete')) : t('Conserver','Keep');
            let detail = r.problem ? problems[r.problem] : mail[r.mail];
            if (r.problem && r.mail!=='protected') detail += ' · '+mail[r.mail];
            if (lacks(r) && r.selected) detail += t(' · aucun envoi',' · no email');
            if (r.mirror) detail += r.identity==='legacy' ? t(' · ancienne copie Baïkal vérifiée à retirer',' · remove verified legacy mirror') :
                t(' · copie Baïkal de cette installation à retirer',' · remove this installation’s mirror');
            line.append(node('small','',choice+' · '+detail));
            if (plan.mode==='standard' && r.problem==='relink' && root.dataset.edit==='1') {
                const b=node('button','btn btn-sm btn-outline-primary',t('Régulariser','Repair'));
                b.type='button';
                b.onclick=()=>{
                    if (loading || clearing || fix) return;
                    resetCode(); fix=r;
                    el('fix-note').textContent='#'+r.id+' · '+t('Contrôle en lecture seule dans Baïkal. Aucun rendez-vous supprimé, aucun e-mail.','Read-only check in Baikal. No booking deleted or email sent.');
                    el('fix-phrase').textContent='RELIER '+r.id;
                    check(); el('fix-input').focus();
                };
                line.append(b);
            } else if (lacks(r) || r.problem) {
                const customer = lacks(r) || r.problem==='customer';
                const a=node('a','small',customer?t('Ouvrir les clients','Open customers'):r.problem==='google'?t('Intégrations','Integrations'):t('Examiner dans les paramètres Baïkal','Review Baikal settings'));
                a.href=App.Utils.Url.siteUrl(customer?'customers':r.problem==='google'?'integrations':'caldav_settings');
                a.target='_blank'; a.rel='noopener noreferrer';
                line.append(a);
            }
            box.append(line);
        }
        if (!matches.length) box.append(node('div','p-2',t('Aucun résultat','No results')));
        box.scrollTop=0;
    };
    const preview = async () => {
        const key=++serial, revision=generation;
        loading=true; resetCode(); check();
        el('clear').disabled=true;
        el('progress').textContent=t('Vérification…','Checking…');
        try {
            const data=await maintenance('preview',{clear_mode:mode.value,include_missing:include.checked?'1':'0'});
            if (key!==serial || owner!==provider.value || revision!==generation || root.hidden || editing) return;
            plan=data.plan;
            if (plan.mode!==mode.value) throw Error('scope');
            el('exception').hidden=plan.mode==='standard' || !plan.batch || !!plan.reason;
            el('ack-text').textContent=t('Je confirme la suppression dans le LAB des rendez-vous protégés sélectionnés','I confirm local removal of the selected protected bookings')+
                ' ('+plan.chosenProtected+'). '+t('Leurs copies externes resteront en place et pourront encore bloquer ces créneaux.','Their external copies will stay in place and may keep these times busy.');
            el('owner').textContent=plan.name+' · n° '+owner+' · '+plan.zoneName;
            el('prior').textContent=plan.prior;
            el('future').textContent=plan.future;
            el('kept').textContent=plan.blocked;
            include.checked=plan.includeMissing;
            el('waiver').hidden=!plan.missing;
            el('waiver-text').textContent=t('Inclure sans aucun e-mail les rendez-vous futurs sans adresse valide','Include future appointments without valid addresses and send no mail for them')+' ('+plan.missing+'). '+t('Les autres clients restent notifiés.','Other customers still receive their notifications.');
            const stats = t('À supprimer','To delete')+' · '+plan.selectedCount+'    /    '+t('Clients à notifier','Client notices')+' · '+plan.notify+
                '    /    '+t('Copies Baïkal à retirer','Baikal copies to remove')+' · '+plan.mirrors;
            const issues={
                mail_disabled:t('Activez les notifications aux clients pour les adresses valides.','Enable customer notifications for valid addresses.'),
                google_legacy:t('Compte Google actif. Agenda protégé.','Active Google account. Protected calendar.'),
                missing_email:t('Corrigez les adresses ou confirmez l’exception ci-dessus.','Correct the addresses or confirm the exception above.'),
            };
            el('mail').textContent=issues[plan.reason] || (plan.batch ? stats : t('Aucun rendez-vous éligible.','No eligible appointments.'));
            el('phrase').textContent=plan.phrase;
            el('progress').textContent='';
            apply.textContent=t('Supprimer','Delete')+' '+plan.selectedCount+t(' rendez-vous',' appointments');
            renderRows();
            if (!dialog.open) dialog.showModal();
        } catch {
            if (key!==serial) return;
            plan=null;
            if (dialog.open) dialog.close();
            announce(t('Aperçu indisponible. Refaites le contrôle.','Preview unavailable. Check again.'));
        } finally {
            if (key===serial) {loading=false; el('clear').disabled=false; check();}
        }
    };
    input.oninput=el('fix-input').oninput=check;
    el('fix-back').onclick=()=>{resetCode(); check();};
    el('fix-apply').onclick=async()=>{
        if (el('fix-apply').disabled || !fix || !plan || owner!==provider.value) return;
        clearing=true; check();
        const id=fix.id;
        let message;
        try {
            await maintenance('relink',{appointment_id:id,fingerprint:plan.fingerprint,confirmation:el('fix-input').value,
                include_missing:plan.includeMissing?'1':'0'});
            message=t('Lien local rétabli. Vérifiez un nouvel aperçu.','Local link restored. Review a new preview.');
        } catch {
            message=t('Lien non confirmé. Contrôlez la source, la version distante et les doublons avant de réessayer.','Link unconfirmed. Check source, remote revision and duplicates before retrying.');
        } finally {
            clearing=false; dialog.close(); announce('#'+id+' · '+message); refresh(true); el('feedback').focus();
        }
    };
    scope.onchange=()=>{ if (plan) {input.value='';renderRows();check();} };
    ack.onchange=check;
    mode.onchange=()=>{scope.value='all';include.checked=false;preview();};
    include.onchange=preview;
    dialog.oncancel=event=>{ if (clearing || loading) event.preventDefault(); };
    dialog.onclose=()=>{ ++serial; loading=false; plan=null; resetCode(); check(); };
    el('dismiss').onclick=()=>{ if (!clearing && !loading) dialog.close(); };
    el('clear').onclick=()=>{
        if (!provider.value || clearing || loading || dialog.open || editing) return;
        clearTimeout(pending); owner=provider.value; mode.value='standard'; include.checked=false; scope.value='all'; announce(); preview();
    };
    apply.onclick=async()=>{
        if (apply.disabled || clearing || loading || !plan || !dialog.open || provider.value!==owner || fix) return;
        const total=plan.selectedCount, confirmation=input.value, silentMode=include.checked, requestMode=mode.value, consent=ack.checked;
        let done=0, queued=0, silent=0, message;
        clearing=true; check();
        try {
            while (plan.batch && !plan.reason && owner===provider.value && plan.phrase===confirmation) {
                el('progress').textContent=t('Traitement en cours','Processing')+' · '+done+' / '+total;
                const r=await maintenance('execute',{fingerprint:plan.fingerprint,confirmation,
                    clear_mode:requestMode,ack_protected:consent?'1':'0',include_missing:silentMode?'1':'0',ack_missing:silentMode?'1':'0'});
                if (r.processed!==plan.batch || r.processed+done>total) throw Error('stale');
                done+=r.processed; queued+=r.queued; silent+=r.silent; plan=r.plan;
            }
            if (done!==total) throw Error('incomplete');
            message=t('Rendez-vous supprimés','Appointments deleted')+' · '+done+'   —   '+
                t('Annulations en file d’envoi','Cancellations queued')+' · '+queued+'   —   '+
                t('Sans e-mail par exception','Skipped by exception')+' · '+silent+'   —   '+
                t('Protégés conservés','Protected and kept')+' · '+plan.blocked;
        } catch {
            message=t('Traitement interrompu. Suppressions confirmées','Processing stopped. Confirmed deletions')+' · '+done+' / '+total+
                t('. Vérifiez la liste avant de réessayer.','. Review the list before retrying.');
        } finally {
            clearing=false; dialog.close(); period='all'; search.value=''; announce(message); el('feedback').focus(); refresh(true);
        }
    };
});
