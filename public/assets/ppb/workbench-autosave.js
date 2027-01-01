/* Per-seat debounce and serialized saves. Keep unresolved input until the latest write succeeds. */
(() => {
    const dirty = new Set();
    document.querySelectorAll('[data-workbench-autosave]').forEach(form => {
        const id = form.dataset.pickId;
        const rec = form.querySelector('[name="recommend_pick"]') || document.querySelector('[form="'+form.id+'"][name="recommend_pick"]');
        const text = form.querySelector('[name="short_analysis"]');
        const status = form.querySelector('[data-save-status]');
        const setStatus = (kind, message) => {
            status.className = 'save-status ' + kind;
            status.textContent = message;
        };
        let timer, running, generation = 0, failed = false;
        const send = async (version, leaving) => {
            if (!failed) setStatus('saving', '儲存中...');
            try {
                const payload = {pick_id:id, recommend_pick:rec.value, short_analysis:text.value, retry_token:form.dataset.retryToken};
                const post = async revision_token => {
                    const response = await fetch(form.action, {
                        method: 'POST', keepalive: leaving,
                        headers: {'Content-Type':'application/json', Accept:'application/json', 'X-CSRF-TOKEN':form.querySelector('[name="_token"]').value},
                        body: JSON.stringify({...payload, revision_token})
                    });
                    return [response, await response.json().catch(() => ({})) || {}];
                };
                let [response, result] = await post(form.dataset.revision);
                if (response.status === 409 && result.retry_revision_token) [response, result] = await post(result.retry_revision_token);
                if ([401,403,419].includes(response.status)) throw new Error('登入已失效或權限不足，請重新登入。');
                if (!response.ok || !result.saved || !result.revision_token) throw new Error(result.message || '儲存失敗，請保留內容後再試。');
                form.dataset.revision = result.revision_token;
                form.dataset.retryToken = result.retry_token;
                if (version === generation) {
                    dirty.delete(flush);
                    failed = false;
                    setStatus('saved', '✓ 已儲存');
                    setTimeout(() => { if (version === generation) setStatus('', ''); }, 2000);
                }
            } catch (error) {
                failed = true;
                setStatus('error', '✗ ' + (error instanceof TypeError ? '連線失敗，請稍後再試。' : error.message || '儲存失敗'));
            }
        };
        const flush = async (leaving = false) => {
            clearTimeout(timer);
            if (running) return running;
            if (text.disabled || !dirty.has(flush)) return;
            running = (async () => {
                let version;
                do {
                    clearTimeout(timer);
                    version = generation;
                    await send(version, leaving);
                } while (version !== generation && !text.disabled);
                running = null;
            })();
            return running;
        };
        const save = () => {
            generation++;
            dirty.add(flush);
            if (!failed) setStatus('saving','儲存中...');
            clearTimeout(timer);
            timer = setTimeout(() => flush(), 800);
        };
        rec.addEventListener('input', save);
        text.addEventListener('input', save);
        form.addEventListener('submit', event => event.preventDefault());
    });

    async function flushPendingAutosaves(leaving = false) {
        await Promise.all(Array.from(dirty, flush => flush(leaving)));
        return dirty.size === 0;
    }
    window.flushPendingAutosaves = flushPendingAutosaves;
    window.addEventListener('beforeunload', event => {
        if (!dirty.size) return;
        void flushPendingAutosaves(true);
        event.preventDefault();
        event.returnValue = true;
    });
    document.addEventListener('visibilitychange', () => {
        if (document.hidden) void flushPendingAutosaves(true);
    });
    async function leave(event, navigate) {
        if (!dirty.size) return;
        event.preventDefault();
        if (await flushPendingAutosaves()) navigate();
        else alert('仍有短文尚未儲存，請確認各席位的提示後再試。');
    }
    document.querySelectorAll('a[href]:not([target])').forEach(link => link.addEventListener('click', event => {
        if (!event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey) leave(event, () => location.assign(link.href));
    }));
    document.querySelector('.user-section form')?.addEventListener('submit', event => leave(event, () => event.target.submit()));
})();
