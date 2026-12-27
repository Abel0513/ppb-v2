<!doctype html><html lang="zh-Hant"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow,noarchive"><meta name="referrer" content="no-referrer"><meta name="csrf-token" content="{{ csrf_token() }}">
<title>{{ ($laborView ?? false) ? '勞報單' : '勞務報酬單' }}</title>@include('ppb.partials.favicon')
<style>*[hidden]{display:none!important}body{font-family:system-ui,sans-serif;background:#f5f7fa;margin:0}main{max-width:640px;padding:24px;margin:auto}</style>
<script src="{{ asset('assets/ppb/salary-document-link.js') }}?v=4" defer></script></head><body>
<main id="salaryLinkError" hidden data-document-base="{{ ($laborView ?? false) ? '/labor-report' : '/labor-salary' }}"><h1>{{ ($laborView ?? false) ? '勞報單' : '勞務報酬單' }}</h1><p id="salaryLinkMessage" role="alert"></p></main>
<noscript>請啟用 JavaScript 以安全開啟文件。</noscript>
</body></html>
