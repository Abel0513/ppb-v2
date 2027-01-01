{{-- PPB U2 2026-11-03 | structural-only conversion to CSDA actual admin shell. --}}
{{-- PPB AN2 | 2026-11-04 | Legacy analyst type labels from column COMMENT; status distinct from role. --}}
@extends('ppb.layout')
@section('title','人員管理')
@push('styles')
@include('ppb.partials.schedule-switch-style')
<style>
.staff-row:target{background:#eaf1ff;scroll-margin-top:90px}
.staff-modal{margin:auto;max-width:92vw;border:0;border-radius:12px;padding:24px}
.staff-modal::backdrop{background:#0f172a66}
.staff-modal .staff-form{display:grid;align-items:center}
.staff-modal .field{width:100%;box-sizing:border-box}
.staff-modal .close-staff{float:right;cursor:pointer}
#analystBindingTable th:nth-child(4) span{white-space:nowrap}
#analystBindingTable .schedule-switch{vertical-align:middle}
#analystBindingTable .schedule-switch[aria-busy=true]{opacity:.6;cursor:progress}
</style>
<link rel="stylesheet" href="{{ asset('assets/ppb/ppb-v2-lists.css') }}?v=20261126">
@if($lineOwner)
<style>
.line-admin .search-row.ppb-list-filters{align-items:center;gap:16px;max-width:100%}
.line-admin .search-row.ppb-list-filters>label{display:inline-flex;align-items:center;gap:8px;max-width:100%;white-space:nowrap}
.line-admin .search-row.ppb-list-filters>label>.field{min-width:0}
.line-admin section .data-table{min-width:1150px}
.line-admin .data-table td:not(:last-child){white-space:nowrap}
.line-admin section .data-table td:last-child{min-width:300px}
.line-admin .line-actions{display:flex;align-items:center;gap:8px;white-space:nowrap}
.line-admin section .data-table .line-actions .action{min-height:30px;padding:4px 10px;font-size:12px;line-height:1.4;border-radius:7px}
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
<link rel="stylesheet" href="{{ asset('assets/ppb/staff-directory.css') }}?v=1">
@endpush
@section('body')
<div class="admin-layout">@include('ppb.partials.sidebar')
<div class="admin-main">@include('ppb.partials.topbar')<main class="admin-content"><div class="admin-content-inner staff-directory{{ $lineOwner ? ' line-admin' : '' }}">
<h1 class="heading">人員管理</h1>
@if(session('status'))<div class="notice">{{ session('status') }}</div>@endif
@php $category=$category??'analyst'; @endphp
@if($category!=='analyst')
@include('ppb.partials.staff-list')
@else
@if($lineOwner)
@if($blocked)
<div class="notice">{{ $blocked === 'LINE_PROD_BIND_DISABLED' ? '正式綁定尚未開放' : (\App\Services\Ppb\Line\LineBindingAdmin::MANUAL_ERRORS[$blocked] ?? '綁定暫未開放') }}</div>
@endif
@endif
<div class="card">
@include('ppb.partials.staff-tabs')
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
<div class="table-scroll directory-scroll"><table class="data-table directory-table" id="analystBindingTable"><thead><tr><th>ID</th><th>姓名</th><th>身份</th><th><span>賽事</span><wbr><span>排班顯示</span></th><th>資料操作</th>
@if($lineOwner)<th>LINE 顯示名稱</th><th>綁定狀態</th><th>LINE 操作</th>@endif</tr></thead><tbody>
@forelse($analysts as $row)
@php $analyst = $lineOwner ? (object) $row : $row; @endphp
<tr><td data-label="ID">#{{ $analyst->id }}</td><td class="person-name"><strong>{{ \App\Support\Ppb\MaskedLineId::redact($analyst->name) }}</strong></td><td data-label="身份">{{ [0=>'分析師',1=>'核稿＋分析師',2=>'核稿',3=>'主持人'][(int)$analyst->user_type] ?? '未定義' }}</td><td data-label="賽事排班顯示">
<input class="schedule-switch" type="checkbox" role="switch" autocomplete="off"
    aria-label="{{ \App\Support\Ppb\MaskedLineId::redact($analyst->name) }} 賽事排班顯示"
    @checked($visibility[$analyst->id] ?? true)
    @if($canManage && isset($visibility[$analyst->id]))
        data-schedule-url="{{ route('ppb.analysts.schedule-visibility', $analyst->id, false) }}"
    @else disabled @endif>
</td>
<td class="person-tools"><div class="staff-actions">
        @if($lineOwner && app(\App\Services\Ppb\Labor\LaborAccess::class)->allowed(auth('ppb')->user()))
        <button type="button" class="action" aria-haspopup="dialog" aria-controls="analystLaborDialog" data-analyst-labor
                data-read-url="{{ route('ppb.analysts.labor.show',$row['id']) }}" data-save-url="{{ route('ppb.analysts.labor.save',$row['id']) }}"
                data-front-url="{{ route('ppb.analysts.labor.image',[$row['id'],'front']) }}" data-back-url="{{ route('ppb.analysts.labor.image',[$row['id'],'back']) }}">勞報資料</button>
        @endif
    @if($canManage)<button class="link analyst-edit-link" type="button" aria-haspopup="dialog" aria-controls="analystEditDialog" data-analyst-edit="{{ route('ppb.analysts.edit',[$analyst->id,'modal'=>1]) }}">編輯</button>@endif
</div></td>
@if($lineOwner)
@include('ppb.partials.analyst-line-cells', ['a' => $row])
@endif
</tr>
@empty<tr><td colspan="{{ $lineOwner ? 8 : 5 }}" class="empty">目前尚無分析師資料。</td></tr>@endforelse
</tbody></table></div>@include('ppb.legacy-admin.pager', ['paginator' => $analysts])</div>

@if($lineOwner)
@include('ppb.partials.analyst-line-dialog')
@include('ppb.partials.line-pending-contacts')
@endif
@endif
</div>
{{-- Keep all labor dialogs outside the narrower LINE binding dialog styles. --}}
<div class="admin-content-inner analyst-dialog-host">
@if($category==='analyst' && auth('ppb')->user()->hasPpbPermission('schedules.manage'))@include('ppb.partials.analyst-edit-dialog')@endif
@if(app(\App\Services\Ppb\Labor\LaborAccess::class)->allowed(auth('ppb')->user()))@include('ppb.labor.analyst-details-dialog',['laborListMode'=>true])@endif
</div></main></div></div>
@endsection
