// Passphrase never sent to the server. All encryption and decryption happen in this browser.
document.addEventListener('DOMContentLoaded', () => {
    const el = id => document.getElementById('archive-' + id);
    if (!el('fields')) return;
    const t = (fr, en) => document.getElementById('data-maintenance').dataset.fr === '1' ? fr : en;
    const status = text => { el('status').textContent = text; };
    const encode = s => new TextEncoder().encode(s);
    const MAGIC = 'OWAVI01';
    let preview = null;
    const clear = () => {
        preview = null;
        el('plan').hidden = true;
        el('confirm').value = '';
        el('restore').disabled = true;
        status('');
    };
    if (!globalThis.crypto?.subtle) {
        el('fields').disabled = true;
        status(t('Ouvrez le LAB en HTTPS pour chiffrer les archives.', 'HTTPS is required for archive encryption.'));
        return;
    }
    const key = async salt => {
        const pass = el('pass').value;
        if (pass.length < 16) throw Error('pass');
        const material = await crypto.subtle.importKey('raw', encode(pass), 'PBKDF2', false, ['deriveKey']);
        return crypto.subtle.deriveKey({name:'PBKDF2', hash:'SHA-256', iterations:600000, salt},
            material, {name:'AES-GCM',length:256}, false, ['encrypt','decrypt']);
    };
    async function read() {
        const file = el('file').files[0];
        if (!file || file.size > 13 * 1024 * 1024) throw Error('file');
        const bytes = new Uint8Array(await file.arrayBuffer());
        if (new TextDecoder().decode(bytes.slice(0,7)) !== MAGIC) throw Error('file');
        const data = await crypto.subtle.decrypt({name:'AES-GCM', iv:bytes.slice(23,35)},
            await key(bytes.slice(7,23)), bytes.slice(35));
        return new TextDecoder().decode(data);
    }
    async function request(action, data = {}) {
        const res = await fetch(App.Utils.Url.siteUrl('data_maintenance/archive'), {
            method:'POST', cache:'no-store', credentials:'same-origin', redirect:'error',
            headers:{'X-Requested-With':'XMLHttpRequest'},
            body:new URLSearchParams({csrf_token:vars('csrf_token'), action, ...data}),
        });
        const json = await res.json();
        if (!res.ok || !json.success) throw Error(json.error || 'request');
        return json;
    }
    const reasons = {
        booking: t('Désactivez temporairement les réservations publiques.', 'Temporarily disable public booking.'),
        notifications: t('Des notifications sont en attente.', 'Notifications pending.'),
        references: t('Organisateur, fuseau ou prestation incompatibles.', 'Organizer, timezone or service mismatch.'),
        customers: t('Fiches modifiées ou ambiguës.', 'Changed or ambiguous customer data.'),
        overlap: t('Des créneaux sont déjà occupés.', 'Existing appointments or busy intervals overlap.'),
    };
    async function handle(action) {
        const fingerprint = preview?.fingerprint, confirmation = el('confirm').value;
        clear();
        el('fields').disabled = true;
        status(t('Traitement en cours…', 'Working…'));
        try {
            if (action === 'export') {
                if (el('pass').value !== el('repeat').value || el('pass').value.length < 16) throw Error('pass');
                const salt = crypto.getRandomValues(new Uint8Array(16));
                const iv = crypto.getRandomValues(new Uint8Array(12));
                const secret = await key(salt);
                const r = await request('export');
                const bytes = await crypto.subtle.encrypt({name:'AES-GCM', iv}, secret, encode(r.payload));
                const link = document.createElement('a');
                link.href = URL.createObjectURL(new Blob([MAGIC, salt, iv, bytes],{type:'application/octet-stream'}));
                link.download = 'OWAVI-LAB-' + new Date().toISOString().slice(0,10) + '.owavi';
                link.click();
                setTimeout(() => URL.revokeObjectURL(link.href), 60000);
                el('pass').value = el('repeat').value = '';
                status(t('Archive créée. ', 'Archive created. ') + r.customers + t(' fiches, ', ' customers, ') + r.appointments + t(' rendez-vous.', ' appointments.'));
                return;
            }
            const r = await request(action, {payload:await read(), confirmation, fingerprint:fingerprint || ''});
            const counts = r.customers + t(' fiches et ', ' customers and ') + r.appointments + t(' rendez-vous. ', ' appointments. ');
            if (action === 'restore') {
                el('pass').value = el('repeat').value = el('file').value = '';
                status(t('Restauration terminée. ', 'Restore completed. ') + counts);
                return;
            }
            status(new Date(r.created).toLocaleString() + ' · ' + t('À récupérer : ', 'To restore: ') + counts +
                t('Déjà présents : ', 'Already present: ') + r.keptCustomers + ' / ' + r.keptAppointments + '. ' +
                r.reasons.map(reason => reasons[reason]).join(' '));
            if (!r.reasons.length && (r.customers || r.appointments)) {
                preview = r;
                el('plan').hidden = false;
            }
        } catch (error) {
            clear();
            status(error.message === 'pass' ? t('Vérifiez la longueur et la confirmation de la phrase secrète.', 'Check passphrase and confirmation.') :
                error.message === 'size' ? t('Archive trop volumineuse. Utilisez la sauvegarde YunoHost.', 'Archive too large. Use YunoHost backup.') :
                t('Opération non confirmée. Vérifiez le fichier, la phrase et l’instance puis refaites un aperçu.', 'Operation not confirmed. Check file, passphrase and instance, then preview again.'));
        } finally { el('fields').disabled = false; }
    }
    ['pass','repeat','file'].forEach(id => el(id).addEventListener('input',clear));
    el('confirm').oninput = () => el('restore').disabled = !preview || el('confirm').value !== 'RESTAURER';
    el('export').onclick = () => handle('export');
    el('preview').onclick = () => handle('preview');
    el('restore').onclick = () => handle('restore');
});
