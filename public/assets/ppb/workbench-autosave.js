/* D18 / DSH:1265-1303: per-pick timers, official two-field save, no draft prefill. */
(() => {
    const timers = new Map(), queues = new Map(), generations = new Map();
    document.querySelectorAll('[data-workbench-autosave]').forEach(form => {
        const id = form.dataset.pickId;
        const rec = form.querySelector('[name="recommend_pick"]');
        const text = form.querySelector('[name="short_analysis"]');
        const status = form.querySelector('[data-save-status]');
        const save = () => {
            clearTimeout(timers.get(id));
            const generation = (generations.get(id) || 0) + 1;
            generations.set(id, generation);
            const payload = {pick_id: id, recommend_pick: rec.value, short_analysis: text.value};
            timers.set(id, setTimeout(() => {
                status.textContent = '儲存中...';
                const job = (queues.get(id) || Promise.resolve()).catch(() => {}).then(async () => {
                    try {
                        const response = await fetch(form.action, {method: 'POST', headers: {'Content-Type':'application/json', Accept:'application/json', 'X-CSRF-TOKEN':form.querySelector('[name="_token"]').value}, body:JSON.stringify(payload)});
                        const result = await response.json();
                        if (!response.ok) throw new Error(result.message || '儲存失敗');
                        if (generations.get(id) === generation) status.textContent = '✓ 已儲存';
                    } catch (error) {
                        if (generations.get(id) === generation) status.textContent = '✗ ' + (error.message || '儲存失敗');
                    }
                });
                queues.set(id, job);
            }, 800));
        };
        rec.addEventListener('input', save);
        text.addEventListener('input', save);
        form.addEventListener('submit', event => event.preventDefault());
    });
    const dialog = document.getElementById('long-upload-dialog');
    document.querySelectorAll('[data-long-upload]').forEach(link => link.addEventListener('click', event => {
        if (!dialog?.showModal) return;
        event.preventDefault(); dialog.querySelector('iframe').src = link.href; dialog.showModal();
    }));
    document.querySelector('[data-close-long]')?.addEventListener('click', () => {dialog.close(); dialog.querySelector('iframe').src = 'about:blank';});
})();
