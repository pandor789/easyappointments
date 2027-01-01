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
                t('Aucun prestataire accessible avec ce compte.', 'No providers available to this account.') :
                t('Choisissez un prestataire pour afficher ses rendez-vous.', 'Select a provider to see bookings.');
            return;
        }
        el('status').textContent = t('Chargement…','Loading…');
        try {
            const result = await agenda({action:'list',period,page,search:search.value.trim()});
            if (revision !== generation || String(result.provider) !== provider.value) return;
            page = result.page;
            panelButtons.forEach(b => el('count-'+b.dataset.period).textContent = result.counts[b.dataset.period]);
            el('status').textContent = (result.rows.length ?
                t('Heures du prestataire','Provider time')+' · '+result.timezone+' · '+t('Rendez-vous EA uniquement','EA appointments only') :
                t('Aucun rendez-vous correspondant.','No matching appointments.'));
            el('results').replaceChildren(...result.rows.map(a=>row(a,revision)));
            el('pages').hidden = result.pages <= 1;
            el('position').textContent = page+' / '+result.pages;
            el('prev').disabled = page <= 1;
            el('next').disabled = page === result.pages;
            if (el('clear')) el('clear').disabled = !result.counts.all && !search.value.trim();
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
            announce(t('Prestataire indisponible pour ce compte.', 'Provider unavailable for this account.'));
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
    const input = el('confirm'), apply = el('apply');
    const check = () => {
        apply.disabled = clearing || !plan?.batch || Boolean(plan.reason) || input.value !== plan.phrase;
    };
    input.oninput = check;
    dialog.oncancel = event => { if (clearing) event.preventDefault(); };
    dialog.onclose = () => { plan = null; input.value=''; check(); };
    el('dismiss').onclick = () => { if (!clearing) dialog.close(); };
    el('clear').onclick = async () => {
        if (!provider.value || clearing || dialog.open || editing) return;
        clearTimeout(pending);
        const revision = generation;
        const owner = provider.value;
        el('clear').disabled = true; announce();
        try {
            const data = await maintenance('preview');
            if (owner !== provider.value || revision !== generation || root.hidden || editing) return;
            plan = data.plan;
            input.value = '';
            el('owner').textContent = plan.name+' · n° '+owner;
            el('prior').textContent = plan.prior;
            el('future').textContent = plan.future;
            el('kept').textContent = plan.blocked;
            const issues = {
                mail_disabled:t('Activez les notifications aux clients avant de continuer.','Enable customer notifications before continuing.'),
                missing_email:t('Adresse client absente ou invalide. Rendez-vous concernés','Missing or invalid address. Affected appointments')+' · '+plan.missing,
                google_legacy:t('Les agendas Google sont protégés contre la suppression groupée.','Google calendars are protected from bulk changes.'),
            };
            el('mail').textContent = issues[plan.reason] || (!plan.batch ?
                t('Aucun rendez-vous éligible.','No eligible appointments.') :
                plan.future ? t('Vérifiez que les tâches de synchronisation et d’envoi d’e-mails sont actives. Les messages sont mis en file après confirmation.',
                'Verify that sync and mail workers are active. Messages are queued after confirmation.') :
                t('Aucun e-mail ne sera envoyé.','No emails will be sent.'));
            el('phrase').textContent = plan.phrase;
            el('progress').textContent = '';
            apply.textContent = t('Supprimer','Delete')+' '+(plan.prior+plan.future)+t(' rendez-vous',' appointments');
            el('check').hidden = apply.hidden = Boolean(plan.reason) || !plan.batch;
            check(); dialog.showModal();
        } catch { announce(t('Aperçu impossible. Aucun changement.','Preview failed. No changes.')); }
        finally { if (revision === generation) el('clear').disabled = false; }
    };
    apply.onclick = async () => {
        check();
        if (apply.disabled || !dialog.open) return;
        const owner = provider.value, total = plan.future+plan.prior, confirmation = input.value;
        let done = 0, queued = 0, message;
        clearing = true;
        input.disabled = el('dismiss').disabled = apply.disabled = true;
        try {
            while (plan.batch && !plan.reason && owner === provider.value && plan.phrase === confirmation) {
                el('progress').textContent = t('Traitement en cours','Processing')+' · '+done+' / '+total;
                const r = await maintenance('execute',{fingerprint:plan.fingerprint,confirmation});
                if (r.processed !== plan.batch || r.processed+done > total) throw Error('stale');
                done += r.processed; queued += r.queued;
                plan = r.plan;
            }
            if (done !== total) throw Error('incomplete');
            message = t('Rendez-vous supprimés','Appointments deleted')+' · '+done+'   —   '+
                t('Annulations en file d’envoi','Cancellations queued')+' · '+queued+'   —   '+
                t('Protégés','Protected')+' · '+plan.blocked;
        } catch {
            message = t('Traitement interrompu. Suppressions confirmées','Processing stopped. Confirmed deletions')+' · '+done+' / '+total+
                t('. Contrôlez les rendez-vous restants et refaites un aperçu.','. Review the remaining bookings and preview again.');
        } finally {
            clearing = false;
            input.disabled = el('dismiss').disabled = false;
            dialog.close();
            period = 'all'; search.value = '';
            announce(message); el('feedback').focus();
            refresh(true);
        }
    };
});
