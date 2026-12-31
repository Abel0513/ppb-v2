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

    const zoom = document.getElementById('laborZoom');
    const zoomImage = document.getElementById('laborZoomImage');
    document.getElementById('laborZoomClose').addEventListener('click', () => zoom.close());
    zoom.addEventListener('close', () => { if (!zoom.open) zoomImage.removeAttribute('src'); });

    const previews = ['front', 'back'].map(side => {
        const input = document.getElementById('labor-' + side);
        const preview = document.getElementById('labor-preview-' + side);
        const image = document.getElementById('labor-image-' + side);
        preview.addEventListener('click', () => {
            if (image.hidden || preview.disabled) return;
            document.getElementById('laborZoomTitle').textContent = image.alt;
            zoomImage.src = image.src;
            zoom.showModal();
        });
        const placeholder = document.getElementById('labor-placeholder-' + side);
        const message = document.getElementById('labor-message-' + side);
        const filename = document.getElementById('labor-filename-' + side);
        const progress = document.getElementById('labor-progress-' + side);
        const clear = document.getElementById('labor-clear-' + side);
        let uploaded = false;

        let revision = 0;
        let checking = false;

        function empty(text) {
            ++revision;
            checking = false;
            image.onload = image.onerror = null;
            preview.disabled = true;
            image.hidden = true;
            image.removeAttribute('src');
            placeholder.hidden = false;
            message.textContent = text;
            filename.textContent = '未選擇檔案';
            progress.hidden = clear.hidden = true;
        }
        function reject(text) {
            input.value = '';
            empty(text);
            clear.hidden = false;
        }
        function display(url) {
            const current = revision;
            image.onload = () => {
                if (current !== revision || !dialog.open) return;
                placeholder.hidden = true;
                image.hidden = false;
                preview.disabled = busy;
            };
            image.onerror = () => {
                if (current !== revision || !dialog.open) return;
                empty('圖片載入失敗，請重新上傳');
            };
            image.src = url;
        }
        function restore() {
            input.value = '';
            empty(uploaded ? '圖片載入中…' : (side === 'front' ? '尚未上傳正面' : '尚未上傳反面'));
            if (uploaded) display(image.dataset.url);
        }
        clear.addEventListener('click', restore);
        input.addEventListener('cancel', restore);
        input.addEventListener('change', async () => {
            const file = input.files[0];
            if (!file) return restore();
            if (file.size > 5 * 1024 * 1024) return reject('圖片超過 5 MiB，請重新選擇。');
            empty('上傳中…');
            const current = revision;
            checking = true;
            filename.textContent = file.name;
            input.disabled = true;
            try {
                // Reject disguised files before sending any bytes.
                const bytes = new Uint8Array(await file.slice(0, 8).arrayBuffer());
                if (current !== revision) return;
                const jpeg = file.type === 'image/jpeg' && bytes[0] === 255 && bytes[1] === 216 && bytes[2] === 255;
                const png = file.type === 'image/png' && [137,80,78,71,13,10,26,10].every((n,i) => bytes[i] === n);
                if (!jpeg && !png) return reject('僅接受 JPEG 或 PNG 圖片，請重新選擇。');
                const body = new FormData();
                body.append('_token', form.elements.namedItem('_token').value);
                body.append(side, file);
                const response = await fetch(image.dataset.url, {
                    method: 'POST', headers: {Accept: 'application/json'}, body, cache: 'no-store'
                });
                const result = await response.json();
                if (current !== revision) return;
                if (!response.ok || !result.message) return reject('上傳失敗，請確認圖片後重新選擇。');
                uploaded = true;
                progress.textContent = result.message;
                progress.hidden = false;
                message.textContent = '圖片載入中…';
                display(image.dataset.url);
            } catch {
                if (current === revision) reject('上傳失敗，請重新選擇。');
            } finally {
                input.value = '';
                checking = false;
                input.disabled = false;
            }
        });
        return {
            reset() { uploaded = false; restore(); input.disabled = true; },
            ready(data) { uploaded = data[side + '_uploaded']; restore(); input.disabled = false; },
            lock(value) { preview.disabled = value || image.hidden; input.disabled = clear.disabled = value; },
            pending() { return checking; }
        };
    });
    function resetDialog() {
        form.reset();
        syncAccount();
        previews.forEach(preview => preview.reset());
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
            previews.forEach(preview => preview.ready(data));
            save.disabled = false;
        } catch (failure) { if (version === loadVersion && dialog.open) showError(failure.message); }
    }));
    document.getElementById('analystLaborClose').addEventListener('click', () => { if (!previews.some(p => p.pending())) dialog.close(); });
    document.getElementById('analystLaborStatusClose').addEventListener('click', () => status.close());
    dialog.addEventListener('close', () => { if (dialog.open) return; ++loadVersion; resetDialog(); });
    dialog.addEventListener('cancel', event => { if (busy || previews.some(p => p.pending())) event.preventDefault(); });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (busy || save.disabled) return;
        if (previews.some(preview => preview.pending())) return showError('圖片上傳中，請稍後再儲存。');
        const body = new FormData(form);
        body.delete('front');
        body.delete('back');
        previews.forEach(preview => preview.lock(true));
        busy = true; save.disabled = true; error.hidden = true;
        document.getElementById('analystLaborClose').disabled = true;
        try {
            const response = await fetch(form.dataset.saveUrl, {method: 'POST', headers: {Accept: 'application/json'}, body, cache: 'no-store'});
            const data = await response.json();
            if (!response.ok) throw new Error(data.errors ? Object.values(data.errors).flat().join('\n') : '勞報資料暫時無法儲存，請稍後再試。');
            document.getElementById('analystLaborMessage').textContent = data.message;
            busy = false; dialog.close(); status.showModal();
        } catch (failure) { showError(failure.message); }
        finally { previews.forEach(preview => preview.lock(false)); busy = false; save.disabled = false; document.getElementById('analystLaborClose').disabled = false; }
    });
})();
