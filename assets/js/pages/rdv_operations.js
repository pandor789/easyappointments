document.addEventListener('DOMContentLoaded', () => {
    const mode = document.getElementById('rdv-relay-mode');
    const remote = document.getElementById('rdv-remote');
    if (!mode || !remote) return;
    const identity = document.getElementById('rdv-identity');
    const form = mode.form.elements;
    let externalSender = mode.value === 'external' ? form.sender.value : '';
    function refresh() {
        if (identity) {
            const managed = mode.value === 'yunohost';
            identity.hidden = !managed;
            if (managed) {
                if (!form.sender.readOnly) externalSender = form.sender.value;
                form.sender.value = identity.dataset.sender;
                if (!form.reply.value) form.reply.value = identity.dataset.reply;
                if (!form.sender_name.value) form.sender_name.value = 'Gestionnaire de RDV';
            } else if (form.sender.readOnly) {
                form.sender.value = externalSender;
            }
            form.sender.readOnly = managed;
        }
        remote.disabled = remote.hidden = mode.value !== 'external';
        if (remote.disabled) remote.querySelector('[name=password]').value = '';
    }
    mode.addEventListener('change',refresh);
    refresh();
    window.addEventListener('pageshow',refresh);
});
