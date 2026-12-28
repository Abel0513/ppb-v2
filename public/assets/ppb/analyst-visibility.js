(() => {
    const token = document.currentScript.dataset.token;
    for (const toggle of document.querySelectorAll('#analystBindingTable [data-schedule-url]')) {
        toggle.addEventListener('change', async () => {
            const visible = toggle.checked;
            const edit = toggle.closest('tr').querySelector('[data-analyst-edit]');
            toggle.disabled = true;
            toggle.setAttribute('aria-busy', 'true');
            edit.disabled = true;
            try {
                const response = await fetch(toggle.dataset.scheduleUrl, {
                    method: 'PATCH',
                    headers: {'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token},
                    body: JSON.stringify({schedule_visible: visible}),
                });
                if (!response.ok || (await response.json()).schedule_visible !== visible) {
                    throw new Error('Visibility not confirmed');
                }
                toggle.defaultChecked = visible;
            } catch {
                toggle.checked = !visible;
                alert('無法確認賽事排班顯示是否已儲存，請重新整理核對。');
            } finally {
                toggle.disabled = false;
                toggle.removeAttribute('aria-busy');
                edit.disabled = false;
            }
        });
    }
})();
