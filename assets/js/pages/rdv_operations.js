document.addEventListener('DOMContentLoaded', () => {
    const mode = document.getElementById('rdv-relay-mode');
    const remote = document.getElementById('rdv-remote');
    if (!mode || !remote) return;
    function refresh() {
        remote.disabled = remote.hidden = mode.value !== 'external';
        if (remote.disabled) remote.querySelector('[name=password]').value = '';
    }
    mode.addEventListener('change',refresh);
    refresh();
    window.addEventListener('pageshow',refresh);
});
