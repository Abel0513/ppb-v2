(() => {
    const open = document.getElementById('analystLaborOpen');
    const openers = [...document.querySelectorAll('[data-analyst-labor]')];
    if (open) openers.push(open);
    if (!openers.length) return;
    const dialog = document.getElementById('analystLaborDialog');
    const form = document.getElementById('analystLaborForm');
    const error = document.getElementById('analystLaborError');
    const save = document.getElementById('analystLaborSave');
    const status = document.getElementById('analystLaborStatus');
    let busy = false;
    let loadVersion = 0;
    function showError(message) { error.textContent = message; error.hidden = false; }
    const payment = form.elements.namedItem('payment_method');
    function syncAccount() {
        document.getElementById('labor-account-field').hidden = payment.value !== 'bank';
    }
    payment.addEventListener('change', syncAccount);

    function resetDialog() {
        form.reset();
        syncAccount();
        for (const [side, label] of Object.entries({front: '正面', back: '反面'})) {
            const image = document.getElementById(`labor-image-${side}`);
            image.onload = image.onerror = null;
            image.hidden = true;
            image.removeAttribute('src');
            document.getElementById(`labor-placeholder-${side}`).hidden = false;
            document.getElementById(`labor-message-${side}`).textContent = '尚未上傳' + label;
        }
    }
    function loadImage(side, version) {
        const image = document.getElementById(`labor-image-${side}`);
        const placeholder = document.getElementById(`labor-placeholder-${side}`);
        const message = document.getElementById(`labor-message-${side}`);
        message.textContent = '圖片載入中…';
        image.onload = () => {
            if (version !== loadVersion || !dialog.open) return;
            placeholder.hidden = true;
            image.hidden = false;
        };
        image.onerror = () => {
            if (version !== loadVersion || !dialog.open) return;
            image.hidden = true;
            placeholder.hidden = false;
            message.textContent = '圖片載入失敗，請重新上傳';
        };
        image.src = image.dataset.url;
    }
    openers.forEach(button => button.addEventListener('click', async () => {
        if (busy) return;
        const version = ++loadVersion;
        if (button.hasAttribute('data-analyst-labor')) {
            form.dataset.readUrl = button.dataset.readUrl;
            form.dataset.saveUrl = button.dataset.saveUrl;
            for (const side of ['front', 'back']) document.getElementById(`labor-image-${side}`).dataset.url = button.dataset[`${side}Url`];
        }
        resetDialog(); error.hidden = true; save.disabled = true;
        dialog.showModal();
        document.getElementById('analystLaborFields').scrollTop = 0;
        try {
            const response = await fetch(form.dataset.readUrl, {headers: {Accept: 'application/json'}, cache: 'no-store'});
            if (!response.ok) throw new Error('勞報資料暫時無法讀取，請稍後再試。');
            const data = await response.json();
            if (version !== loadVersion || !dialog.open) return;
            for (const [key, value] of Object.entries(data.details)) {
                const field = form.elements.namedItem(key);
                if (field && field.type !== 'file' && key !== '_token') field.value = value ?? '';
            }
            syncAccount();
            for (const side of ['front', 'back']) {
                if (data[`${side}_uploaded`]) loadImage(side, version);
            }
            save.disabled = false;
        } catch (failure) { if (version === loadVersion && dialog.open) showError(failure.message); }
    }));
    document.getElementById('analystLaborClose').addEventListener('click', () => dialog.close());
    document.getElementById('analystLaborStatusClose').addEventListener('click', () => status.close());
    dialog.addEventListener('close', () => { if (dialog.open) return; ++loadVersion; resetDialog(); });
    dialog.addEventListener('cancel', event => { if (busy) event.preventDefault(); });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (busy || save.disabled) return;
        busy = true; save.disabled = true; error.hidden = true;
        document.getElementById('analystLaborClose').disabled = true;
        try {
            const response = await fetch(form.dataset.saveUrl, {method: 'POST', headers: {Accept: 'application/json'}, body: new FormData(form), cache: 'no-store'});
            const data = await response.json();
            if (!response.ok) throw new Error(data.errors ? Object.values(data.errors).flat().join('\n') : '勞報資料暫時無法儲存，請稍後再試。');
            document.getElementById('analystLaborMessage').textContent = data.message;
            busy = false; dialog.close(); status.showModal();
        } catch (failure) { showError(failure.message); }
        finally { busy = false; save.disabled = false; document.getElementById('analystLaborClose').disabled = false; }
    });
})();
