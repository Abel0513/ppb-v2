<!doctype html>
<html lang="zh-Hant"><head>
    @include('ppb.partials.favicon')<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>分析師 LINE 登入</title></head>
<body>
<h1>分析師 LINE 登入</h1>
<p id="line-status" role="status">正在確認 LINE 身分…</p>
<p><a href="{{ route('ppb.line.start') }}">改用 LINE Login 登入</a></p>
<script src="https://static.line-scdn.net/liff/edge/2/sdk.js"></script>
<script>
(async () => {
    const status = document.getElementById('line-status');
    try {
        await liff.init({ liffId: {{ Illuminate\Support\Js::from($liffId) }} });
        if (!liff.isLoggedIn()) {
            liff.login({ redirectUri: {{ Illuminate\Support\Js::from($liffEndpoint) }} });
            return;
        }
        const token = liff.getAccessToken();
        if (!token) throw new Error('identity unavailable');
        let idToken = null;
        try { idToken = liff.getIDToken(); } catch (_) { /* profile-only LIFF needs no ID token */ }
        const verify = () => fetch({{ Illuminate\Support\Js::from(route('ppb.line.liff.verify')) }}, {
            method: 'POST', credentials: 'same-origin', redirect: 'follow',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': {{ Illuminate\Support\Js::from(csrf_token()) }} },
            body: JSON.stringify({ access_token: token, ...(idToken ? { id_token: idToken } : {}), challenge: {{ Illuminate\Support\Js::from($challenge) }} })
        });
        // 同一瀏覽器依序驗證，讓後續分頁帶入登入後的新工作階段 Cookie。
        const result = navigator.locks ? await navigator.locks.request('ppb-line-liff-verify', verify) : await verify();
        if (!result.ok) throw new Error('login rejected');
        location.replace(result.url);
    } catch (_) {
        status.textContent = 'LINE 登入未完成，請確認已完成帳號綁定，或重新登入。';
    }
})();
</script>
</body></html>
