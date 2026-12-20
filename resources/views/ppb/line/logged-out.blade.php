<!doctype html>
<html lang="zh-Hant">
<head>
    @include('ppb.partials.favicon')
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>已登出｜分析師工作台</title>
    <link rel="stylesheet" href="{{ asset('assets/ppb/workbench-legacy.css') }}?v=20261213">
    <style>
        main { max-width: 26rem; margin: 12vh auto; padding: 2rem 1rem; text-align: center; background: white; border-radius: 1rem; }
        h1 { font-size: 1.3rem; margin-bottom: 1.5rem; }
        main a { display: inline-block; padding: .85rem 2.5rem; border-radius: .6rem; background: #08783e; color: white; text-decoration: none; }
    </style>
</head>
<body>
<header class="top-navbar"><span class="logo-title-zh">分析師工作台</span></header>
<main>
    <h1>已登出分析師身分。</h1>
    <a href="{{ route('ppb.line.start') }}">重新登入</a>
</main>
</body>
</html>
