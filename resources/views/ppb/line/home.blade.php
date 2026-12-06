<!doctype html>
<html lang="zh-Hant"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>分析師登入驗證</title></head>
<body><h1>分析師登入驗證</h1><p>已登入：{{ $label }}</p>
<p>請選擇要使用的功能：</p>
<nav>@foreach(['schedule'=>'班表查詢','upload'=>'短文+推薦上傳','longtext'=>'分析文上傳','stats'=>'個人戰績'] as $key=>$title)
<p><a href="{{ route('ppb.line.liff.'.$key) }}">{{ $title }}</a></p>@endforeach</nav>
<form method="post" action="{{ route('ppb.line.logout') }}">@csrf<button type="submit">登出</button></form>
</body></html>
