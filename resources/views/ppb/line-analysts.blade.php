@extends('ppb.layout')
@section('title','分析師 LINE 管理')
@push('styles')
<link rel="stylesheet" href="{{ asset('assets/ppb/ppb-v2-lists.css') }}?v=20261126">
<style>
.line-admin .data-table{min-width:1150px}
.line-admin .data-table td:not(:last-child){white-space:nowrap}
.line-admin .data-table td:last-child{min-width:300px}
.line-admin .data-table form{display:grid;gap:8px;max-width:330px;margin:8px 0}
.line-admin .data-table label{display:block}
.line-admin .data-table .field{display:block;width:100%;box-sizing:border-box}
.line-admin .data-table button{justify-self:start}
</style>
@endpush
@section('body')
<div class="admin-layout">@include('ppb.partials.sidebar')<div class="admin-main">@include('ppb.partials.topbar')<main class="admin-content"><div class="admin-content-inner line-admin">
<div class="eyebrow">LINE BINDING ADMINISTRATION</div>
<h1 class="heading">分析師 LINE 管理</h1><p class="sub"><strong>{{ config('ppb_line.mode')==='production'?'正式':'測試頻道' }}</strong> — 分析師請先私訊官方帳號，再由此頁綁定既有分析師；本頁不會新增分析師。</p>
@if(session('status'))<div class="notice">{{ session('status') }}</div>@endif
@if($blocked)<div class="notice">{{ ['LINE_PROD_BIND_DISABLED'=>'正式綁定尚未開放','LINE_UNIQUE_INDEX_REQUIRED'=>'正式綁定需要先套用 line_id 唯一索引（gated migration）','LINE_BINDING_HISTORY_REQUIRED'=>'綁定歷史與軟解除 migration 尚未就緒','LINE_PENDING_REALM_REQUIRED'=>'LINE 頻道設定尚未就緒'][$blocked]??'綁定暫未開放' }}</div>@endif
<section class="card"><h2 class="card-title">分析師綁定總覽</h2>
<div class="toolbar"><form method="get" class="search-row ppb-list-filters"><label>姓名搜尋<input class="field" name="q" value="{{ $keyword }}"></label><label>篩選<select class="field" name="filter">@foreach(['all'=>'全部','unbound'=>'未綁定','bound'=>'已綁定','anomaly'=>'異常','inactive'=>'停用'] as $key=>$text)<option value="{{ $key }}" @selected($filter===$key)>{{ $text }}</option>@endforeach</select></label><button class="action">搜尋</button></form></div>
<div class="table-scroll"><table class="data-table"><thead><tr><th>ID</th><th>姓名</th><th>對外顯示名</th><th>身分</th><th>狀態</th><th>LINE 顯示名稱</th><th>LINE ID</th><th>綁定狀態</th><th>備註／操作</th></tr></thead><tbody>
@foreach($analysts as $a)
<tr><td>{{ $a['id'] }}</td><td>{{ $a['name'] }}</td><td>{{ $a['display_name'] }}</td><td>{{ [0=>'分析師',1=>'核稿＋分析師',2=>'核稿',3=>'主持人'][$a['user_type']]??'未提供' }}</td><td>{{ $a['status']==='active'?'啟用':'停用' }}</td><td>{{ $a['line_name'] }}</td><td>{{ $a['count']?$a['masked_id']:'—' }}</td><td>{{ $a['count']>1?'異常：重複':($a['count']===1?(config('ppb_line.mode')==='production'?'已綁定（正式）':'已綁定（測試）'):'未綁定') }}<p class="small-note">正式 line_id：{{ $a['formal']?'有':'無' }}</p></td><td>
@if($a['count']>=1)
<form method="post" action="{{ route('ppb.line-analysts.unbind',$a['id']) }}" onsubmit="return confirm('確定解除此分析師的 LINE 綁定？原 LINE 將回到待綁定清單，歷史紀錄會保留。')">@csrf<input type="hidden" name="revision_token" value="{{ $a['revision'] }}"><input type="hidden" name="confirm" value="1"><button class="action" @disabled($unbindBlocked)>解除綁定</button></form>
@if($a['status']==='active'&&$linePending['contacts'])
<form method="post" action="{{ route('ppb.line-analysts.swap',$a['id']) }}" onsubmit="return confirm('確定換綁？原 LINE 將回到待綁定清單，歷史紀錄會保留。')">@csrf<input type="hidden" name="revision_token" value="{{ $a['revision'] }}"><input type="hidden" name="confirm" value="1"><label>待綁定 LINE<select class="field" name="contact_id" required onchange="this.form.contact_revision.value=this.selectedOptions[0].dataset.version||''"><option value="">請選擇</option>@foreach($linePending['contacts'] as $c)@if($c['version']&&!$c['bound'])<option value="{{ $c['id'] }}" data-version="{{ $c['version'] }}">{{ $c['name']?:'名稱未取得' }} {{ $c['masked_id'] }}</option>@endif @endforeach</select></label><input type="hidden" name="contact_revision" value=""><label>正式姓名（暫用名必填）<input class="field" name="formal_name" maxlength="100"></label><button class="action" @disabled($blocked)>換綁</button></form>
@endif
@endif
</td></tr>
@endforeach
</tbody></table></div>@include('ppb.legacy-admin.pager', ['paginator' => $analysts])</section>
@include('ppb.partials.line-pending-contacts')
</div></main></div></div>
@endsection
