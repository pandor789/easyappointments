(() => {
    const frame = document.getElementById('letter-frame');
    const text = document.getElementById('letter-text');
    const buttons = [...document.querySelectorAll('#rdv-gallery [data-letter]')];
    const fit = () => {
        if (frame.hidden || !frame.contentDocument) return;
        frame.style.height = '1px';
        frame.style.height = frame.contentDocument.documentElement.scrollHeight + 2 + 'px';
    };
    frame.addEventListener('load', fit);
    window.addEventListener('resize', fit);
    function select(button) {
        buttons.forEach(b => b.setAttribute('aria-pressed',String(b===button)));
        const sample = document.getElementById(button.dataset.letter);
        document.getElementById('letter-subject').textContent = sample.dataset.subject;
        text.textContent = sample.content.querySelector('pre').textContent;
        frame.srcdoc = sample.content.querySelector('div').textContent;
    }
    buttons.forEach(b => b.addEventListener('click', () => select(b)));
    document.getElementById('letter-phone').onclick = function () {
        this.setAttribute('aria-pressed', String(document.getElementById('letter-preview').classList.toggle('phone')));
        fit();
    };
    document.getElementById('letter-plain').onclick = function () {
        frame.hidden = !frame.hidden;
        text.hidden = !frame.hidden;
        this.setAttribute('aria-pressed',String(frame.hidden));
        fit();
    };
    select(buttons[0]);
})();
