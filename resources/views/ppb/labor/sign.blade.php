<!doctype html><html lang="zh-Hant"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow,noarchive"><meta name="referrer" content="no-referrer"><meta name="csrf-token" content="{{ csrf_token() }}">
<title>勞報簽名</title>@include('ppb.partials.favicon')
<style>body{margin:0;background:#fff;font-family:system-ui,sans-serif;color:#172033}main{max-width:640px;margin:auto;padding:20px 14px;box-sizing:border-box}section{background:#fff;border-radius:12px;padding:18px}h1{font-size:24px}canvas{display:block;width:100%;height:auto;aspect-ratio:3/1;border:2px solid #64748b;border-radius:8px;touch-action:none;box-sizing:border-box;background:#fff}label{display:block;margin-bottom:8px;font-weight:600}button{min-height:48px;padding:10px 20px;font-size:17px;margin:12px 8px 0 0;border-radius:8px;border:1px solid #475569;background:#fff}button[type=submit]{background:#3454c5;color:#fff}button:disabled{opacity:.6}a{display:inline-block;margin-bottom:15px}p{line-height:1.7}#laborMessage{white-space:pre-line}*[hidden]{display:none!important}
#laborPdfDialog::backdrop{background:#fff}
</style>
@if(empty($alreadySigned))
<link rel="stylesheet" href="{{ asset('assets/ppb/signer-profile.css') }}?v=3">
<script src="{{ asset('assets/ppb/signer-profile.js') }}?v=2" defer></script>
<script src="{{ asset('assets/ppb/labor-sign.js') }}?v=3" defer></script>
@endif
</head><body>
<main><section>
@include('ppb.labor.association-header')
{{-- The document menu already renders the same header above its signature iframe. --}}
<script>if (window.self !== window.top) document.querySelector('.labor-brand').hidden=true;</script>
<h1>勞報簽名</h1>@isset($staffTitle)<p>{{ $staffTitle }}</p>@endisset
@if(!empty($alreadySigned))
<p>已完成簽名，謝謝。</p>
<a data-labor-preview href="{{ $staffPreview }}">查看勞報單</a>
@else
<p id="laborMessage" role="status" aria-live="polite">正在確認簽名連結…</p>
@include('ppb.labor.signer-profile')
<form id="laborForm" @isset($staffSubmit) data-submit="{{ $staffSubmit }}" data-profile="{{ $profileUrl }}" @endisset hidden>
<div class="profileBar"><button type="button" id="profileOpen">填寫勞報資料</button>
<span id="profileState" role="status">核對中…</span></div>
<div id="profileWarning" role="status"><strong>需要先完成勞報資料，才可以簽名</strong><div></div></div>
<p>請用手指、觸控筆或滑鼠在下方簽名。</p>
<label for="laborCanvas">手寫簽名區</label><canvas id="laborCanvas" inert width="900" height="300" aria-label="手寫簽名區">請使用支援觸控或滑鼠的瀏覽器完成簽名。</canvas>
<button id="laborClear" disabled type="button">清除重簽</button><button id="laborSubmit" disabled type="submit">確認並送出簽名</button>
</form>
@endif
</section></main>@include('ppb.labor.preview')</body></html>
