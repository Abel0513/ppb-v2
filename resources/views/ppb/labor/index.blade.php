@extends('ppb.layout')
@section('title','勞報管理')
@push('styles')
<link rel="stylesheet" href="{{ asset('assets/ppb/ppb-v2-lists.css') }}?v=20261126">
<style>
.labor-management .labor-create-row{display:flex;flex-wrap:wrap;align-items:center;gap:15px}
.labor-management .labor-create-row label{margin:0}
.labor-management .labor-create-row select{flex:0 1 auto;min-width:0;max-width:100%}
.labor-management .labor-actions{display:flex;flex-wrap:wrap;align-items:center;gap:12px}
.labor-management .labor-actions form{margin:0}
.labor-management .labor-section{margin-top:24px}
.labor-management .labor-section .card-title{margin-bottom:18px}
.labor-management .labor-batch-actions{margin-bottom:18px}
.labor-management .labor-create-row .action,.labor-management .labor-batch-actions .action{min-height:38px;padding:0 16px;font-size:13px}
.labor-management .action.labor-secondary{background:#edf0fb;color:#2f4391;border:1px solid #cfd7e5}
.labor-management .labor-actions .link{font-size:13px;white-space:nowrap;text-decoration:none}
.labor-management .labor-actions button.link{appearance:none;border:0;background:transparent;padding:0;min-height:0;font-family:inherit;line-height:inherit;cursor:pointer}
.labor-management .labor-actions .link:hover{text-decoration:underline}
.labor-management .labor-actions .link:focus-visible{outline:2px solid #6577b9;outline-offset:4px;border-radius:2px}
.labor-management .labor-section .data-table{min-width:640px}
.labor-management .labor-date,.labor-management .labor-status{white-space:nowrap}
</style>
@endpush
@section('body')
<div class="admin-layout">@include('ppb.partials.sidebar')<div class="admin-main">@include('ppb.partials.topbar')
<main class="admin-content"><div class="admin-content-inner labor-management">
<h1 class="heading">勞報管理</h1>
@if($errors->any())<div class="error">{{ $errors->first() }}</div>@endif
<form class="card labor-create-row" method="post" action="{{ route('ppb.labor.salary.create') }}">@csrf
<label for="laborAnalyst">分析師</label><select id="laborAnalyst" name="analyst_id" class="admin-user-edit-button" required><option value="">請選擇分析師</option>
@foreach($analysts as $a)<option value="{{ $a->id }}">{{ $a->display_name ?: $a->name }}</option>@endforeach</select>
<button class="action" type="submit" @disabled(!($salaryReady ?? false))>產生上月勞務報酬單</button>
<button class="action labor-secondary" type="submit" formaction="{{ route('ppb.labor.create') }}">產生簽名用空白勞報</button></form>
@include('ppb.labor.salary-documents')
<section class="card labor-section" aria-labelledby="laborSignatureTitle">
<h2 id="laborSignatureTitle" class="card-title">勞報簽署紀錄</h2>
<form class="labor-actions labor-batch-actions" method="get" action="{{ route('ppb.labor.index') }}">
<label for="signatureMonth">月份</label>
<select id="signatureMonth" name="signature_month" class="admin-user-edit-button">
@foreach($signatureMonths as $month)<option value="{{ $month }}" @selected($month === $signatureMonth)>{{ $month }}</option>@endforeach
</select>
<input type="hidden" name="salary_month" value="{{ $salaryMonth }}">
<input type="hidden" name="salary_page" value="{{ $salaryDocuments?->currentPage() ?? 1 }}">
<button type="submit" class="link">查看</button>
</form>
<div class="table-scroll"><table class="data-table"><thead><tr><th>分析師</th><th>建立時間</th><th>簽名狀態</th><th>操作</th></tr></thead><tbody>
@forelse($reports as $r)<tr><td>{{ $r->display_name ?: $r->name }}</td><td class="labor-date">{{ \Carbon\CarbonImmutable::parse($r->created_at,'UTC')->tz('Asia/Taipei')->format('Y-m-d H:i') }}</td>
<td class="labor-status">{{ $r->signed_at ? '已簽名' : ($r->sent_at ? '已發送未簽' : '未發送') }}
@if(!$r->signed_at && $r->expires_at && \Carbon\CarbonImmutable::parse($r->expires_at)->isPast())（連結已過期）@endif</td>
<td><div class="labor-actions"><a class="link" data-labor-preview href="{{ route('ppb.labor.preview',[$r->id,'kind'=>'blank']) }}">{{ $r->signed_path ? '預覽空白' : '預覽' }}</a><a class="link" href="{{ route('ppb.labor.download',[$r->id,'kind'=>'blank']) }}">{{ $r->signed_path ? '下載空白' : '下載' }}</a>
@if($r->signed_path)<a class="link" data-labor-preview href="{{ route('ppb.labor.preview',$r->id) }}">預覽簽名</a><a class="link" href="{{ route('ppb.labor.download',$r->id) }}">下載簽名</a>
@endif<form style="display:inline" method="post" action="{{ route('ppb.labor.send',$r->id) }}" onsubmit="return confirm('{{ $r->signed_path ? '已簽文件會保留，並沿用本筆紀錄重新簽署。' : '' }}透過目前設定的 LINE 頻道發送簽名連結；重新發送會讓舊連結失效。確定繼續？')">@csrf
<input type="hidden" name="revision" value="{{ $r->revision }}"><button class="link" type="submit">{{ $r->sent_at ? '重新發送簽名連結' : 'LINE 發送簽名連結' }}</button></form></div></td></tr>
@empty<tr><td colspan="4">尚未產生勞報。</td></tr>@endforelse
</tbody></table></div>@include('ppb.legacy-admin.pager',['paginator'=>$reports])</section>
@include('ppb.labor.preview')
@include('ppb.labor.status-dialog')
</div></main></div></div>
@endsection
