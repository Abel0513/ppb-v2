{{-- PPB U2 2026-11-03 | structural-only conversion to CSDA actual admin shell. --}}
{{-- PPB AN2 | 2026-11-04 | Legacy analyst type labels from column COMMENT; status distinct from role. --}}
@extends('ppb.layout')
@section('title','人員管理')
@push('styles')
@include('ppb.partials.schedule-switch-style')
<style>
.staff-tabs,.staff-form{display:flex;align-items:center;gap:12px;flex-wrap:wrap}
.staff-tabs{margin:16px 0}
.staff-tabs a{border-radius:8px;background:white;color:#334155;border:1px solid #d5dfea;padding:9px 16px;text-decoration:none;font-weight:600}
.staff-tabs a[aria-current=page]{background:#1e4290;color:white;border-color:#1e4290}
.staff-form{border-bottom:1px solid #e4e8ef;padding:12px 0;align-items:end}
.staff-form label{display:grid;gap:6px;font-size:14px;color:#475569}
.staff-form .field{width:200px;max-width:100%;padding:8px;border-radius:6px;border:1px solid #cfd8e3}
#analystBindingTable th:nth-child(4),#analystBindingTable td:nth-child(4){text-align:center;white-space:normal}
.staff-tabs,.staff-form{display:flex;align-items:center;gap:12px;flex-wrap:wrap}
.staff-tabs{margin:16px 0}
.staff-tabs a{border-radius:8px;background:white;color:#334155;border:1px solid #d5dfea;padding:9px 16px;text-decoration:none;font-weight:600}
.staff-tabs a[aria-current=page]{background:#1e4290;color:white;border-color:#1e4290}
.staff-form{border-bottom:1px solid #e4e8ef;padding:12px 0;align-items:end}
.staff-form label{display:grid;gap:6px;font-size:14px;color:#475569}
.staff-form .field{width:200px;max-width:100%;padding:8px;border-radius:6px;border:1px solid #cfd8e3}
#analystBindingTable th:nth-child(4) span{white-space:nowrap}
#analystBindingTable .schedule-switch{vertical-align:middle}
#analystBindingTable .schedule-switch[aria-busy=true]{opacity:.6;cursor:progress}
</style>
<link rel="stylesheet" href="{{ asset('assets/ppb/ppb-v2-lists.css') }}?v=20261126">
<style>.admin-content-inner .analyst-edit-link{border:0;background:transparent;padding:0;cursor:pointer;font:inherit}</style>
@if($lineOwner)
<style>
.line-admin .search-row.ppb-list-filters{align-items:center;gap:16px;max-width:100%}
.line-admin .search-row.ppb-list-filters>label{display:inline-flex;align-items:center;gap:8px;max-width:100%;white-space:nowrap}
.line-admin .search-row.ppb-list-filters>label>.field{min-width:0}
.line-admin .data-table{min-width:1150px}
.line-admin .data-table td:not(:last-child){white-space:nowrap}
/* Keep actions content-sized; share the remaining width across the other seven columns. */
#analystBindingTable{width:100%;min-width:856px;table-layout:fixed}
#analystBindingTable th:nth-child(8){width:232px;text-align:left}
#analystBindingTable th:not(:last-child),#analystBindingTable td:not(:last-child){padding-left:12px;padding-right:12px}
#analystBindingTable td:nth-child(3){white-space:normal}
#analystBindingTable td:nth-child(2),#analystBindingTable td:nth-child(6),#analystBindingTable th:nth-child(6){white-space:normal;overflow-wrap:anywhere}
#analystBindingTable .line-actions{flex-wrap:wrap;white-space:normal;justify-content:flex-start}
#analystBindingTable .line-actions .action{flex-shrink:0;white-space:nowrap}
.line-admin section .data-table td:last-child{min-width:300px}
.line-admin .line-actions{display:flex;align-items:center;gap:8px;white-space:nowrap}
.line-admin .data-table .line-actions .action{min-height:30px;padding:4px 10px;font-size:12px;line-height:1.4;border-radius:7px}
.line-admin dialog{width:min(400px,85vw);box-sizing:border-box;border:0;border-radius:12px;padding:24px}
.line-admin dialog::backdrop{background:rgba(15,23,42,.45)}
.line-admin dialog .field{display:block;width:100%;margin-top:8px}
.line-admin dialog .line-actions{justify-content:flex-start;margin-top:20px}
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
<h1 class="heading">人員管理</h1>
@if(session('status'))<div class="notice">{{ session('status') }}</div>@endif
@php $category=$category??'analyst'; @endphp
<nav class="staff-tabs" aria-label="人員類別">
@foreach(['analyst'=>'分析師']+\App\Services\Ppb\StaffPayroll::TYPES as $key=>$label)
<a href="{{ route('ppb.analysts.index',['category'=>$key]) }}" @if($category===$key) aria-current="page" @endif>{{ $label }}</a>
@endforeach
</nav>
@if($category!=='analyst')
@include('ppb.partials.staff-list')
@else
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
@php $canManage = auth('ppb')->user()->hasPpbPermission('schedules.manage'); @endphp
@if($canManage)
<script src="{{ asset('assets/ppb/analyst-visibility.js') }}" data-token="{{ csrf_token() }}" defer></script>
@endif
<div class="table-scroll"><table class="data-table" id="analystBindingTable"><thead><tr><th>ID</th><th>姓名</th><th>身份</th><th><span>賽事</span><wbr><span>排班顯示</span></th><th>編輯</th>
@if($lineOwner)<th>LINE 顯示名稱</th><th>綁定狀態</th><th>操作</th>@endif</tr></thead><tbody>
@forelse($analysts as $row)
@php $analyst = $lineOwner ? (object) $row : $row; @endphp
<tr><td>#{{ $analyst->id }}</td><td><strong>{{ \App\Support\Ppb\MaskedLineId::redact($analyst->name) }}</strong></td><td>{{ [0=>'分析師',1=>'核稿＋分析師',2=>'核稿',3=>'主持人'][(int)$analyst->user_type] ?? '未定義' }}</td><td>
<input class="schedule-switch" type="checkbox" role="switch" autocomplete="off"
    aria-label="{{ \App\Support\Ppb\MaskedLineId::redact($analyst->name) }} 賽事排班顯示"
    @checked($visibility[$analyst->id] ?? true)
    @if($canManage && isset($visibility[$analyst->id]))
        data-schedule-url="{{ route('ppb.analysts.schedule-visibility', $analyst->id, false) }}"
    @else disabled @endif>
</td><td>@if(auth('ppb')->user()->hasPpbPermission('schedules.manage'))<button class="link analyst-edit-link" type="button" aria-haspopup="dialog" aria-controls="analystEditDialog" data-analyst-edit="{{ route('ppb.analysts.edit',[$analyst->id,'modal'=>1]) }}">編輯</button>@endif</td>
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
@endif
</div></main></div></div>
@endsection
