{{-- PPB U2 2026-11-03 | structural-only conversion to CSDA actual admin shell. --}}
{{-- PPB AN2 | 2026-11-04 | Legacy analyst type labels from column COMMENT; status distinct from role. --}}
@extends('ppb.layout')
@section('title','分析師資料管理')
@push('styles')
<link rel="stylesheet" href="{{ asset('assets/ppb/ppb-v2-lists.css') }}?v=20261126">
<style>.admin-content-inner .analyst-edit-link{border:0;background:transparent;padding:0;cursor:pointer;font:inherit}</style>
@if($lineOwner)
<style>
.line-admin .search-row.ppb-list-filters{align-items:center;gap:16px;max-width:100%}
.line-admin .search-row.ppb-list-filters>label{display:inline-flex;align-items:center;gap:8px;max-width:100%;white-space:nowrap}
.line-admin .search-row.ppb-list-filters>label>.field{min-width:0}
.line-admin .data-table{min-width:1150px}
.line-admin .data-table td:not(:last-child){white-space:nowrap}
/* Fill the card with explicit proportions for all eight columns, including actions. */
#analystBindingTable{width:100%;min-width:856px;table-layout:fixed}
#analystBindingTable th:nth-child(1){width:7.48%}
#analystBindingTable th:nth-child(2){width:9.35%}
#analystBindingTable th:nth-child(3){width:12.85%}
#analystBindingTable th:nth-child(4){width:8.88%}
#analystBindingTable th:nth-child(5){width:7.24%}
#analystBindingTable th:nth-child(6){width:14.02%}
#analystBindingTable th:nth-child(7){width:11.68%}
#analystBindingTable th:nth-child(8){width:28.5%;text-align:right}
#analystBindingTable td:nth-child(2),#analystBindingTable td:nth-child(6),#analystBindingTable th:nth-child(6){white-space:normal;overflow-wrap:anywhere}
#analystBindingTable .line-actions{flex-wrap:wrap;white-space:normal;justify-content:flex-end}
#analystBindingTable .line-actions .action{flex-shrink:0;white-space:nowrap}
.line-admin section .data-table td:last-child{min-width:300px}
.line-admin .line-actions{display:flex;align-items:center;gap:8px;white-space:nowrap}
.line-admin .data-table .line-actions .action{min-height:30px;padding:4px 10px;font-size:12px;line-height:1.4;border-radius:7px}
.line-admin dialog{width:min(400px,85vw);box-sizing:border-box;border:0;border-radius:12px;padding:24px}
.line-admin dialog::backdrop{background:rgba(15,23,42,.45)}
.line-admin dialog .field{display:block;width:100%;margin-top:8px}
.line-admin dialog .line-actions{justify-content:flex-end;margin-top:20px}
.line-admin .data-table form{display:grid;gap:8px;max-width:330px;margin:8px 0}
.line-admin .data-table label{display:block}
.line-admin .data-table .field{display:block;width:100%;box-sizing:border-box}
.line-admin .data-table button{justify-self:start}
</style>
@endif
@endpush
@section('body')
<div class="admin-layout">@include('ppb.partials.sidebar')
<div class="admin-main">@include('ppb.partials.topbar')<main class="admin-content"><div class="admin-content-inner{{ $lineOwner ? ' line-admin' : '' }}">
<h1 class="heading">分析師資料管理</h1>
@if(session('status'))<div class="notice">{{ session('status') }}</div>@endif
@if($lineOwner)
@if($blocked)
<div class="notice">{{ $blocked === 'LINE_PROD_BIND_DISABLED' ? '正式綁定尚未開放' : (\App\Services\Ppb\Line\LineBindingAdmin::MANUAL_ERRORS[$blocked] ?? '綁定暫未開放') }}</div>
@endif
@endif
<div class="card">
@if($lineOwner)<h2 class="card-title">分析師綁定總覽</h2>@endif
<div class="toolbar">
@if($lineOwner)
<form method="get" class="search-row ppb-list-filters"><label>姓名搜尋<input class="field" name="q" value="{{ $keyword }}" maxlength="80" placeholder="搜尋姓名／顯示名稱"></label>
@else
<form method="get" class="search-row"><input name="q" class="field" value="{{ $keyword }}" maxlength="80" placeholder="搜尋姓名／顯示名稱">
@endif
@if($lineOwner)
<input type="hidden" name="pending_page" value="{{ request('pending_page', 1) }}">
<label>篩選<select class="field" name="filter">@foreach(['all'=>'全部','unbound'=>'未綁定','bound'=>'已綁定','anomaly'=>'異常','inactive'=>'停用'] as $key=>$text)<option value="{{ $key }}" @selected($filter===$key)>{{ $text }}</option>@endforeach</select></label>
@endif
<button class="action" type="submit">搜尋</button></form>
@if(auth('ppb')->user()->hasPpbPermission('schedules.manage'))<a class="action" href="{{ route('ppb.analysts.create') }}">＋ 新增分析師</a>@endif</div>
<div class="table-scroll"><table class="data-table" id="analystBindingTable"><thead><tr><th>ID</th><th>姓名</th><th>身份</th><th>狀態</th><th>編輯</th>
@if($lineOwner)<th>LINE 顯示名稱</th><th>綁定狀態</th><th>操作</th>@endif</tr></thead><tbody>
@forelse($analysts as $row)
@php($analyst = $lineOwner ? (object) $row : $row)
<tr><td>#{{ $analyst->id }}</td><td><strong>{{ \App\Support\Ppb\MaskedLineId::redact($analyst->name) }}</strong></td><td>{{ [0=>'分析師',1=>'核稿＋分析師',2=>'核稿',3=>'主持人'][(int)$analyst->user_type] ?? '未定義' }}</td><td><span class="status {{ $analyst->status === 'active' ? 'enabled' : 'disabled' }}">{{ $analyst->status === 'active' ? '啟用' : '停用' }}</span></td><td>@if(auth('ppb')->user()->hasPpbPermission('schedules.manage'))<button class="link analyst-edit-link" type="button" aria-haspopup="dialog" aria-controls="analystEditDialog" data-analyst-edit="{{ route('ppb.analysts.edit',[$analyst->id,'modal'=>1]) }}">編輯</button>@endif</td>
@if($lineOwner)
@include('ppb.partials.analyst-line-cells', ['a' => $row, 'showLaborAction'=>true])
@endif
</tr>
@empty<tr><td colspan="{{ $lineOwner ? 8 : 5 }}" class="empty">目前尚無分析師資料。</td></tr>@endforelse
</tbody></table></div>@include('ppb.legacy-admin.pager', ['paginator' => $analysts])</div>

@if($lineOwner)
@include('ppb.partials.analyst-line-dialog')
@include('ppb.partials.line-pending-contacts')
@endif
</div>
<div class="admin-content-inner analyst-dialog-host">
@if(auth('ppb')->user()->hasPpbPermission('schedules.manage'))@include('ppb.partials.analyst-edit-dialog')@endif
@if(app(\App\Services\Ppb\Labor\LaborAccess::class)->allowed(auth('ppb')->user()))@include('ppb.labor.analyst-details-dialog',['laborListMode'=>true])@endif
</div></main></div></div>
@endsection
