<!doctype html>
<html lang="zh-Hant">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    @include('ppb.partials.favicon')
    <title>登入中...</title>
    <style>
        body {
            background: #06C755;
            color: #fff;
            font-family: sans-serif;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }
        .wrap { text-align: center; padding: 0 20px; }
        .spinner {
            width: 48px;
            height: 48px;
            border: 5px solid rgba(255,255,255,0.3);
            border-top-color: #fff;
            border-radius: 50%;
            animation: spin 0.8s linear infinite;
            margin: 0 auto 16px;
        }
        @keyframes spin { to { transform: rotate(360deg); } }
        .msg { font-size: 16px; }
        .err {
            font-size: 14px;
            margin-top: 10px;
            background: rgba(0,0,0,0.2);
            padding: 8px 16px;
            border-radius: 8px;
        }
        [hidden] { display: none; }
        .fallback {
            display: inline-block;
            margin-top: 16px;
            padding: 12px 20px;
            border-radius: 8px;
            background: #fff;
            color: #007a35;
            text-decoration: none;
        }
    </style>
</head>
<body>
<main class="wrap">
    <div class="spinner" aria-hidden="true"></div>
    <div class="msg" id="line-status" role="status">LINE 登入驗證中，請稍候...</div>
    <div id="line-failure" hidden>
        <div class="err" id="line-error" role="alert"></div>
        <a class="fallback" href="{{ route('ppb.line.start') }}">改用 LINE Login 登入</a>
    </div>
</main>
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
        status.textContent = '登入成功，跳轉中...';
        location.replace(result.url);
    } catch (_) {
        document.querySelector('.spinner').hidden = true;
        status.textContent = '登入失敗';
        document.getElementById('line-failure').hidden = false;
        document.getElementById('line-error').textContent = 'LINE 登入未完成，請確認已完成帳號綁定，或重新登入。';
    }
})();
</script>
</body>
</html>
