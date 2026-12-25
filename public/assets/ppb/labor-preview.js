(() => {
    'use strict';
    const dialog = document.getElementById('laborPdfDialog');
    const frame = document.getElementById('laborPdfFrame');
    if (!dialog || !frame || typeof dialog.showModal !== 'function') return;
    document.addEventListener('click', event => {
        const link = event.target.closest('a[data-labor-preview]');
        if (!link || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
        const url = new URL(link.href, location.href);
        if (url.origin !== location.origin) return;
        event.preventDefault();
        frame.src = url.href;
        dialog.showModal();
    });
    document.getElementById('laborPdfClose').addEventListener('click', () => dialog.close());
    dialog.addEventListener('close', () => frame.removeAttribute('src'));
})();
