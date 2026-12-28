<!doctype html>
<html lang="zh-Hant"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="referrer" content="no-referrer"><title>薪資單據</title>
@include('ppb.partials.favicon')
<style>
body{font:16px system-ui;color:#1e293b;background:#f4f6fa}
main{max-width:420px;margin:8vh auto;padding:24px;background:white;border-radius:16px}
h1{font-size:22px}a{display:block;margin:16px 0;padding:14px;border-radius:8px;background:#294887;color:white;text-decoration:none;text-align:center}
</style></head><body>
<main><h1>薪資單據</h1><p role="status">正在核對連結…</p>
<nav hidden><a id="reward">薪資單</a><a id="labor">勞保單</a><a id="sign">簽名</a></nav></main>
<script>
(async () => {
    const [token,kind] = location.hash.slice(1).split('.');
    history.replaceState(null,'',location.pathname);
    const status = document.querySelector('[role=status]');
    try {
        const res = await fetch(@json(route('ppb.staff-doc.open')), {
            method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':@json(csrf_token())},
            body:JSON.stringify({token})
        });
        if (!res.ok) throw new Error();
        const data = await res.json();
        status.textContent = data.name + '　' + data.month;
        for (const a of document.querySelectorAll('nav a')) a.href = data.urls[a.id];
        document.querySelector('nav').hidden = false;
        if (['reward','labor','sign'].includes(kind)) location.replace(data.urls[kind]);
    } catch { status.textContent = '無法核對連結，請重新開啟原網址或聯絡管理人員。'; }
})();
</script></body></html>
