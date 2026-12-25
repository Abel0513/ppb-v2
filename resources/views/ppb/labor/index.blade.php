@extends('ppb.layout')
@section('title','勞報管理')
@push('styles')
<link rel="stylesheet" href="{{ asset('assets/ppb/ppb-v2-lists.css') }}?v=20261126">
<style>
.labor-create-row{display:flex;flex-wrap:wrap;align-items:center;gap:15px}
.labor-create-row label{margin:0}
.labor-create-row select{flex:0 1 auto;min-width:0;max-width:100%}
.labor-actions{display:flex;flex-wrap:wrap;align-items:center;gap:12px}
.labor-actions form{margin:0}
.admin-content-inner .labor-create-row .action,.admin-content-inner .labor-actions .action{min-width:68px;min-height:34px;padding:0 13px;border-radius:8px;font-size:12px}
</style>
@endpush
@section('body')
<div class="admin-layout">@include('ppb.partials.sidebar')<div class="admin-main">@include('ppb.partials.topbar')
<main class="admin-content"><div class="admin-content-inner">
<h1 class="heading">勞報管理</h1>
@if(session('status'))<p role="status">{{ session('status') }}</p>@endif
@if($errors->any())<div class="error">{{ $errors->first() }}</div>@endif
<form class="card labor-create-row" method="post" action="{{ route('ppb.labor.salary.create') }}">@csrf
<label for="laborAnalyst">分析師</label><select id="laborAnalyst" name="analyst_id" class="admin-user-edit-button" required><option value="">請選擇分析師</option>
@foreach($analysts as $a)<option value="{{ $a->id }}">{{ $a->display_name ?: $a->name }}</option>@endforeach</select>
<button class="action" type="submit" @disabled(!($salaryReady ?? false))>產生上月勞務報酬單</button>
<button class="action" type="submit" formaction="{{ route('ppb.labor.create') }}">產生簽名用空白勞報</button></form>
@include('ppb.labor.salary-documents')
<h2>勞報簽署紀錄</h2>
<div class="card" style="margin-top:18px;overflow:auto"><table class="data-table"><thead><tr><th>分析師</th><th>建立時間</th><th>簽名狀態</th><th>操作</th></tr></thead><tbody>
@forelse($reports as $r)<tr><td>{{ $r->display_name ?: $r->name }}</td><td>{{ \Carbon\CarbonImmutable::parse($r->created_at)->tz('Asia/Taipei')->format('Y-m-d H:i') }}</td>
<td>{{ $r->signed_at ? '已簽名' : ($r->sent_at ? '已發送未簽' : '未發送') }}
@if(!$r->signed_at && $r->expires_at && \Carbon\CarbonImmutable::parse($r->expires_at)->isPast())（連結已過期）@endif</td>
<td><div class="labor-actions"><a data-labor-preview href="{{ route('ppb.labor.preview',[$r->id,'kind'=>'blank']) }}">{{ $r->signed_path ? '預覽空白' : '預覽' }}</a><a href="{{ route('ppb.labor.download',[$r->id,'kind'=>'blank']) }}">{{ $r->signed_path ? '下載空白' : '下載' }}</a>
@if($r->signed_path)<a data-labor-preview href="{{ route('ppb.labor.preview',$r->id) }}">預覽簽名</a><a href="{{ route('ppb.labor.download',$r->id) }}">下載簽名</a>
@endif<form style="display:inline" method="post" action="{{ route('ppb.labor.send',$r->id) }}" onsubmit="return confirm('{{ $r->signed_path ? '已簽文件會保留，並沿用本筆紀錄重新簽署。' : '' }}透過目前設定的 LINE 頻道發送簽名連結；重新發送會讓舊連結失效。確定繼續？')">@csrf
<input type="hidden" name="revision" value="{{ $r->revision }}"><button class="action" type="submit">{{ $r->sent_at ? '重新發送簽名連結' : 'LINE 發送簽名連結' }}</button></form></div></td></tr>
@empty<tr><td colspan="4">尚未產生勞報。</td></tr>@endforelse
</tbody></table>@include('ppb.legacy-admin.pager',['paginator'=>$reports])</div>
@include('ppb.labor.preview')
</div></main></div></div>
@endsection
