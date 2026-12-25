<!doctype html><html lang="zh-Hant"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow,noarchive"><meta name="referrer" content="no-referrer"><meta name="csrf-token" content="{{ csrf_token() }}">
<title>勞務報酬單</title>@include('ppb.partials.favicon')
<style>body{font-family:system-ui,sans-serif;background:#f5f7fa;margin:0}main{max-width:640px;padding:24px;margin:auto}a{display:inline-block;padding:12px 18px;background:#3454c5;color:#fff;border-radius:8px}*[hidden]{display:none!important}</style>
<script src="{{ asset('assets/ppb/salary-document-link.js') }}?v=1" defer></script></head><body>
<main><h1>勞務報酬單</h1><p id="salaryLinkMessage" role="status">正在確認文件連結…</p>
<a id="salaryLinkPreview" hidden data-labor-preview href="{{ route('ppb.labor-salary.document') }}">預覽勞務報酬單 PDF</a></main>
@include('ppb.labor.preview')
</body></html>
