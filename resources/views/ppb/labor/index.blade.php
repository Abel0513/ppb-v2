@extends('ppb.layout')
@section('title','勞報簽名')
@push('styles')
<link rel="stylesheet" href="{{ asset('assets/ppb/ppb-v2-lists.css') }}?v=20261126">
<style>
.labor-create-row{display:flex;flex-wrap:wrap;align-items:center;gap:15px}
.labor-create-row label{margin:0}
.labor-create-row .field{flex:0 1 320px;min-width:0;max-width:100%}
.labor-actions{display:flex;flex-wrap:wrap;align-items:center;gap:12px}
.labor-actions form{margin:0}
</style>
@endpush
@section('body')
<div class="admin-layout">@include('ppb.partials.sidebar')<div class="admin-main">@include('ppb.partials.topbar')
<main class="admin-content"><div class="admin-content-inner">
<h1 class="heading">勞報簽名</h1>
@if(session('status'))<p role="status">{{ session('status') }}</p>@endif
@if($errors->any())<div class="error">{{ $errors->first() }}</div>@endif
<form class="card labor-create-row" method="post" action="{{ route('ppb.labor.salary.create') }}">@csrf
<label for="laborAnalyst">分析師</label><select id="laborAnalyst" name="analyst_id" class="field" required><option value="">請選擇分析師</option>
@foreach($analysts as $a)<option value="{{ $a->id }}">{{ $a->display_name ?: $a->name }}</option>@endforeach</select>
<button class="action" type="submit" @disabled(!($salaryReady ?? false))>產生上月勞務報酬單</button>
<button class="action" type="submit" formaction="{{ route('ppb.labor.create') }}">產生簽名用空白勞報</button></form>
@include('ppb.labor.salary-documents')
<h2>勞報簽名</h2>
<div class="card" style="margin-top:18px;overflow:auto"><table class="data-table"><thead><tr><th>分析師</th><th>建立時間</th><th>簽名狀態</th><th>操作</th></tr></thead><tbody>
@forelse($reports as $r)<tr><td>{{ $r->display_name ?: $r->name }}</td><td>{{ \Carbon\CarbonImmutable::parse($r->created_at)->tz('Asia/Taipei')->format('Y-m-d H:i') }}</td>
<td>{{ $r->signed_at ? '已簽名' : ($r->sent_at ? '已發送未簽' : '未發送') }}
@if(!$r->signed_at && $r->expires_at && \Carbon\CarbonImmutable::parse($r->expires_at)->isPast())（連結已過期）@endif</td>
<td><div class="labor-actions"><a data-labor-preview href="{{ route('ppb.labor.preview',[$r->id,'kind'=>'blank']) }}">預覽空白勞報</a><a href="{{ route('ppb.labor.download',[$r->id,'kind'=>'blank']) }}">下載空白勞報</a>
@if($r->signed_at)<a data-labor-preview href="{{ route('ppb.labor.preview',$r->id) }}">預覽已簽名 PDF</a><a href="{{ route('ppb.labor.download',$r->id) }}">下載已簽名 PDF</a>
@else<form style="display:inline" method="post" action="{{ route('ppb.labor.send',$r->id) }}" onsubmit="return confirm('透過目前設定的 LINE 頻道發送簽名連結；重新發送會讓舊連結失效。確定繼續？')">@csrf
<input type="hidden" name="revision" value="{{ $r->revision }}"><button class="action" type="submit">{{ $r->sent_at ? '重新發送簽名連結' : 'LINE 發送簽名連結' }}</button></form>@endif</div></td></tr>
@empty<tr><td colspan="4">尚未產生勞報。</td></tr>@endforelse
</tbody></table>@include('ppb.legacy-admin.pager',['paginator'=>$reports])</div>
@include('ppb.labor.preview')
</div></main></div></div>
@endsection
