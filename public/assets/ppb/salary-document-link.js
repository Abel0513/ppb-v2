(() => {
    'use strict';
    const message = document.getElementById('salaryLinkMessage');
    const errorPanel = document.getElementById('salaryLinkError');
    const base = errorPanel.dataset?.documentBase === '/labor-report' ? '/labor-report' : '/labor-salary';
    const fail = text => { message.textContent = text; errorPanel.hidden = false; };
    let token = location.hash.slice(1);
    history.replaceState(null, '', location.pathname);
    const valid = base === '/labor-report' ? /^[A-Za-z0-9+/=]{1,2048}$/.test(token) : /^[a-f0-9]{64}$/.test(token);
    if (!valid) {
        fail('文件連結無效，請從 LINE 訊息中的連結重新開啟。');
        return;
    }
    (async () => {
        try {
            const res = await fetch(base + '/open', {method:'POST', credentials:'same-origin', cache:'no-store', referrerPolicy:'no-referrer',
                headers:{'Content-Type':'application/json', 'Accept':'application/json', 'X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]').content},
                body:JSON.stringify({document_token:token})});
            token = '';
            if (!res.ok) throw new Error('文件連結無效或已過期，請聯繫管理員。');
            const result = await res.json();
            if (result.ok !== true) throw new Error('文件連結無效或已過期，請聯繫管理員。');
            location.replace(base + '/document');
        } catch {
            token = '';
            fail('文件連結無效、已過期或暫時無法開啟，請聯繫管理員。');
        }
    })();
})();
