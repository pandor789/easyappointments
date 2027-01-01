document.addEventListener('DOMContentLoaded', () => {
    const root = document.getElementById('deleted-bookings');
    if (!root) return;
    const t = (fr,en) => root.dataset.fr === '1' ? fr : en;
    const result = root.querySelector('#history-result');
    const messages = {
        source:t('Le calendrier, le service ou la copie distante a changé. Vérifiez la connexion et actualisez.',
            'Calendar, service or remote copy changed. Check the connection and refresh.'),
        slot:t('Créneau indisponible ou passé. Choisissez un autre horaire.','Unavailable or past slot. Choose another time.'),
        stale:t('La ligne a changé. Actualisez l’historique.','This entry has changed. Refresh history.'),
        unavailable:t('Opération non confirmée. Actualisez pour vérifier son résultat.','Unconfirmed operation. Refresh to check the result.'),
    };
    let busy = false;
    for (const row of root.querySelectorAll('article[data-booking]')) {
        const error = row.querySelector('[role=alert]');
        function display(mode) {
            error.textContent = '';
            for (const form of row.querySelectorAll('form')) form.hidden = form.dataset.mode !== mode;
            for (const b of row.querySelectorAll('[data-open]')) b.setAttribute('aria-expanded',String(b.dataset.open === mode));
        }
        for (const b of row.querySelectorAll('[data-open]')) b.onclick = () => {
            if (busy) return;
            const form = document.getElementById(b.getAttribute('aria-controls'));
            display(form.hidden ? b.dataset.open : '');
            if (!form.hidden) form.querySelector('input, [data-close]').focus();
        };
        for (const form of row.querySelectorAll('form')) {
            const action = form.dataset.mode;
            form.querySelector('[data-close]').onclick = () => {
                if (busy) return;
                display('');
                row.querySelector('[data-open="'+action+'"]').focus();
            };
            form.onsubmit = async event => {
                event.preventDefault();
                if (busy || form.hidden) return;
                busy = true;
                error.textContent = '';
                const submit = form.querySelector('[type=submit]');
                submit.disabled = true;
                const id = row.dataset.booking;
                const body = new URLSearchParams(new FormData(form));
                Object.entries({action,appointment_id:id,revision:row.dataset.revision,confirm:action+'-'+id,
                    csrf_token:vars('csrf_token')}).forEach(([k,v])=>body.set(k,v));
                try {
                    const response = await fetch(App.Utils.Url.siteUrl('deleted_appointments/apply'),{
                        method:'POST',headers:{'X-Requested-With':'XMLHttpRequest'},credentials:'same-origin',cache:'no-store',redirect:'error',body,
                    });
                    const data = await response.json();
                    if (!response.ok || !data.success) {
                        error.textContent = messages[data.reason] || messages.unavailable;
                        return;
                    }
                    const message = action === 'notify' ? t('Annulation transmise au serveur','Cancellation submitted')+' #'+id :
                        data.restored ? t('Rendez-vous restauré','Restored booking')+' #'+data.restored :
                        t('Trace effacée','History erased')+' #'+id;
                    try {sessionStorage.setItem('ea-history-result',message);} catch {}
                    location.reload();
                } catch { error.textContent = messages.unavailable; }
                finally { busy = false; submit.disabled = false; }
            };
        }
    }
    try {
        const text = sessionStorage.getItem('ea-history-result');
        if (text) {
            sessionStorage.removeItem('ea-history-result');
            result.className = 'alert alert-success';
            result.textContent = text;
            result.hidden = false;
            result.focus();
        }
    } catch {}
    window.addEventListener('pageshow', event => { if (event.persisted) location.reload(); });
});
