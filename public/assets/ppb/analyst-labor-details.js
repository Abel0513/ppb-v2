(() => {
    const open = document.getElementById('analystLaborOpen');
    if (!open) return;
    const dialog = document.getElementById('analystLaborDialog');
    const form = document.getElementById('analystLaborForm');
    const error = document.getElementById('analystLaborError');
    const save = document.getElementById('analystLaborSave');
    const status = document.getElementById('analystLaborStatus');
    let busy = false;
    function showError(message) { error.textContent = message; error.hidden = false; }
    function clearImages() {
        for (const side of ['front', 'back']) {
            const image = document.getElementById(`labor-image-${side}`);
            image.hidden = true; image.removeAttribute('src');
        }
    }
    open.addEventListener('click', async () => {
        form.reset(); clearImages(); error.hidden = true; save.disabled = true;
        dialog.showModal();
        try {
            const response = await fetch(form.dataset.readUrl, {headers: {Accept: 'application/json'}, cache: 'no-store'});
            if (!response.ok) throw new Error('勞報資料暫時無法讀取，請稍後再試。');
            const data = await response.json();
            for (const [key, value] of Object.entries(data.details)) {
                const field = form.elements.namedItem(key);
                if (field && field.type !== 'file' && key !== '_token') field.value = value ?? '';
            }
            for (const side of ['front', 'back']) {
                if (!data[`${side}_uploaded`]) continue;
                const image = document.getElementById(`labor-image-${side}`);
                image.src = image.dataset.url; image.hidden = false;
            }
            save.disabled = false;
        } catch (failure) { showError(failure.message); }
    });
    document.getElementById('analystLaborClose').addEventListener('click', () => dialog.close());
    document.getElementById('analystLaborStatusClose').addEventListener('click', () => status.close());
    dialog.addEventListener('close', () => { if (!busy) { form.reset(); clearImages(); } });
    dialog.addEventListener('cancel', event => { if (busy) event.preventDefault(); });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (busy) return;
        busy = true; save.disabled = true; error.hidden = true;
        document.getElementById('analystLaborClose').disabled = true;
        try {
            const response = await fetch(form.dataset.saveUrl, {method: 'POST', headers: {Accept: 'application/json'}, body: new FormData(form), cache: 'no-store'});
            const data = await response.json();
            if (!response.ok) throw new Error(data.errors ? Object.values(data.errors).flat().join('\n') : '勞報資料暫時無法儲存，請稍後再試。');
            busy = false; dialog.close(); status.showModal();
        } catch (failure) { showError(failure.message); }
        finally { busy = false; save.disabled = false; document.getElementById('analystLaborClose').disabled = false; }
    });
})();
