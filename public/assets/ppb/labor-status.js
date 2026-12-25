(() => {
    'use strict';
    const dialog = document.getElementById('laborStatusDialog');
    const close = document.getElementById('laborStatusClose');
    if (!dialog || !close || typeof dialog.showModal !== 'function') return;
    close.addEventListener('click', () => dialog.close());
    if (!dialog.open) dialog.showModal();
})();
