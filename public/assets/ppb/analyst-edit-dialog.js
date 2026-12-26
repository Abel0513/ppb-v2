(() => {
    const dialog = document.getElementById('analystEditDialog');
    if (!dialog) return;
    const frame = document.getElementById('analystEditFrame');
    document.querySelectorAll('[data-analyst-edit]').forEach(button => button.addEventListener('click', () => {
        frame.src = button.dataset.analystEdit;
        dialog.showModal();
    }));
    document.getElementById('analystEditDismiss').addEventListener('click', () => dialog.close());
    dialog.addEventListener('close', () => frame.removeAttribute('src'));
    window.addEventListener('message', event => {
        if (event.origin !== location.origin || event.source !== frame.contentWindow || !dialog.open) return;
        if (event.data?.type === 'ppb-analyst-edit-close') dialog.close();
        if (event.data?.type === 'ppb-analyst-edit-saved') { dialog.close(); location.reload(); }
    });
})();
