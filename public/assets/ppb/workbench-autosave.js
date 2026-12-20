/* D18 / DSH:1265-1303: per-pick timers, official two-field save, no draft prefill. */
(() => {
    const timers = new Map(), queues = new Map(), generations = new Map();
    document.querySelectorAll('[data-workbench-autosave]').forEach(form => {
        const id = form.dataset.pickId;
        const rec = form.querySelector('[name="recommend_pick"]') || document.querySelector('[form="'+form.id+'"][name="recommend_pick"]');
        const text = form.querySelector('[name="short_analysis"]');
        const status = form.querySelector('[data-save-status]') || document.getElementById('status_'+form.dataset.card);
        const setStatus=(kind,message)=>{status.className='save-status '+kind;status.textContent=message;};
        const save = () => {
            clearTimeout(timers.get(id));
            const generation = (generations.get(id) || 0) + 1;
            generations.set(id, generation);
            const payload = {pick_id: id, recommend_pick: rec.value, short_analysis: text.value};
            setStatus('saving','儲存中...');
            timers.set(id, setTimeout(() => {
                const job = (queues.get(id) || Promise.resolve()).catch(() => {}).then(async () => {
                    try {
                        const response = await fetch(form.action, {method: 'POST', headers: {'Content-Type':'application/json', Accept:'application/json', 'X-CSRF-TOKEN':form.querySelector('[name="_token"]').value}, body:JSON.stringify({...payload,revision_token:form.dataset.revision})});
                        const result = await response.json().catch(() => ({})) || {};
                        if ([401,403,419].includes(response.status)) throw new Error('登入已失效或權限不足，請重新登入。');
                        if (response.status === 423) {
                            rec.disabled = text.disabled = true;
                            clearTimeout(timers.get(id));
                            setStatus('error', '已曠職，上稿已鎖定。');
                            return;
                        }
                        if (!response.ok || !result.saved || !result.revision_token) throw new Error(result.message || '儲存失敗，請重新整理後再試。');
                        form.dataset.revision = result.revision_token;
                        if (generations.get(id) === generation) {setStatus('saved','✓ 已儲存');setTimeout(()=>{if(generations.get(id)===generation)setStatus('','');},2000);}
                    } catch (error) {
                        if (generations.get(id) === generation) setStatus('error','✗ ' + (error instanceof TypeError ? '連線失敗，請稍後再試。' : error.message || '儲存失敗'));
                    }
                });
                queues.set(id, job);
            }, 800));
        };
        rec.addEventListener('input', save);
        text.addEventListener('input', save);
        form.addEventListener('submit', event => event.preventDefault());
    });
})();
