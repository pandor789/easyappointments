document.addEventListener('DOMContentLoaded', () => {
    const mode = document.getElementById('rdv-relay-mode');
    const remote = document.getElementById('rdv-remote');
    const identity = document.getElementById('rdv-identity');
    const options = document.getElementById('rdv-sender-options');
    if (!mode || !remote || !identity || !options) return;
    const fields = mode.form.elements;
    const drafts = new Map();
    let previous = mode.value;
    function preview() {
        const sender = fields.sender.value.trim();
        document.getElementById('rdv-preview-name').textContent = fields.sender_name.value.trim() ||
            (mode.value === 'yunohost' ? 'Gestionnaire de RDV' : fields.sender_name.placeholder);
        document.getElementById('rdv-preview-from').textContent = sender ? '<' + sender + '>' : '—';
        document.getElementById('rdv-preview-reply').textContent = fields.reply.value.trim() || sender || '—';
    }
    function refresh() {
        const managed = mode.value === 'yunohost';
        if (previous !== mode.value) {
            drafts.set(previous, [fields.sender.value, fields.reply.value, fields.sender_name.value]);
            const defaults = managed ? [identity.dataset.sender, identity.dataset.reply, 'Gestionnaire de RDV'] : ['', '', ''];
            [fields.sender.value, fields.reply.value, fields.sender_name.value] = drafts.get(mode.value) || defaults;
            previous = mode.value;
        }
        options.hidden = identity.hidden = !managed;
        remote.disabled = remote.hidden = mode.value !== 'external';
        if (remote.disabled) remote.querySelector('[name=password]').value = '';
        preview();
    }
    options.querySelectorAll('[data-rdv-from]').forEach(button => button.addEventListener('click', () => {
        fields.sender.value = button.dataset.rdvFrom;
        preview();
    }));
    mode.form.addEventListener('input', preview);
    mode.addEventListener('change', refresh);
    refresh();
    window.addEventListener('pageshow', refresh);
});
