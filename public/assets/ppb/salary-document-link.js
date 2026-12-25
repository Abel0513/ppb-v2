(() => {
    'use strict';
    const message = document.getElementById('salaryLinkMessage');
    const link = document.getElementById('salaryLinkPreview');
    let token = location.hash.slice(1);
    history.replaceState(null, '', location.pathname);
    if (!/^[a-f0-9]{64}$/.test(token)) {
        message.textContent = '文件連結無效，請從 LINE 訊息中的連結重新開啟。';
        return;
    }
    (async () => {
        try {
            const res = await fetch('/labor-salary/open', {method:'POST', credentials:'same-origin', cache:'no-store', referrerPolicy:'no-referrer',
                headers:{'Content-Type':'application/json', 'Accept':'application/json', 'X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]').content},
                body:JSON.stringify({document_token:token})});
            token = '';
            if (!res.ok) throw new Error('文件連結無效或已過期，請聯繫管理員。');
            link.hidden = false;
            message.textContent = '文件連結已確認，請點擊預覽。';
        } catch (error) {
            token = '';
            message.textContent = error.message;
        }
    })();
})();
