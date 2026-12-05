<!doctype html>
<html lang="zh-Hant"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>分析師 LINE 登入</title></head>
<body>
<h1>分析師 LINE 登入</h1>
<p id="line-status" role="status">正在確認 LINE 身分…</p>
<p><a href="{{ route('ppb.line.start') }}">改用 LINE Login 登入</a></p>
<script src="https://static.line-scdn.net/liff/edge/2/sdk.js"></script>
<script>
(async () => {
    const status = document.getElementById('line-status');
    try {
        await liff.init({ liffId: {{ Illuminate\Support\Js::from(config('ppb_line.liff_id')) }} });
        if (!liff.isLoggedIn()) {
            liff.login({ redirectUri: {{ Illuminate\Support\Js::from(route('ppb.line.liff')) }} });
            return;
        }
        const token = liff.getIDToken();
        if (!token) throw new Error('identity unavailable');
        const result = await fetch({{ Illuminate\Support\Js::from(route('ppb.line.liff.verify')) }}, {
            method: 'POST', credentials: 'same-origin', redirect: 'follow',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': {{ Illuminate\Support\Js::from(csrf_token()) }} },
            body: JSON.stringify({ id_token: token, challenge: {{ Illuminate\Support\Js::from($challenge) }} })
        });
        if (!result.ok) throw new Error('login rejected');
        location.replace({{ Illuminate\Support\Js::from(route('ppb.line.home')) }});
    } catch (_) {
        status.textContent = 'LINE 登入未完成。請確認已加入測試名單並完成綁定，或重新登入。';
    }
})();
</script>
</body></html>
