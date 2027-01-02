@php
    $manage=auth('ppb')->user()?->hasPpbPermission('evaluations.manage');
    $types=\App\Services\Ppb\StaffPayroll::TYPES;
    $tableColumns=$category==='temporary'?array_diff_key($columns,['行政費'=>true]):$columns;
@endphp
<style>
.payroll{margin:0 auto;max-width:980px;padding:24px 20px 16px;font-size:14px}
.payroll .bar,.payroll form,.payroll nav{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
.payroll .staff-heading{display:flex;align-items:center;gap:10px;white-space:nowrap}
@media(max-width:400px){.payroll .staff-heading h2{font-size:15px}.payroll .staff-heading button{padding:8px}}
.payroll .bar{justify-content:space-between;margin-bottom:14px}
.payroll a,.payroll button{cursor:pointer;text-decoration:none;font-weight:600;color:#23497f;font-size:14px}
.payroll nav a,.payroll button,.payroll input{padding:9px 12px;border:1px solid #d5dfea;border-radius:8px;background:white}
.payroll nav a[aria-current],.payroll .primary{background:#1e4290;color:white;border-color:#1e4290}
.payroll .box{background:white;border:1px solid #d9e1eb;border-radius:12px;padding:16px; margin-top:12px}
.payroll dialog{margin:auto;width:min(580px,92vw);max-height:85vh;overflow:auto;padding:20px;border:0;border-radius:12px;color:inherit}
.payroll dialog::backdrop{background:rgb(15 23 42 / 42%)}
.payroll dialog form strong{overflow-wrap:anywhere;margin-right:auto}
.payroll dialog form{margin-top:12px}
.payroll .hint{color:#52647b;margin:10px 0;line-height:1.6}
.payroll .box{overflow:auto;padding:0}
.payroll table{border-collapse:collapse;width:100%;font-variant-numeric:tabular-nums;white-space:nowrap}
.payroll th,.payroll td{text-align:right;padding:12px;border-bottom:1px solid #e0e7ef}
.payroll th:first-child,.payroll td:first-child{text-align:left}
.payroll th{background:#203e74;color:white}
.payroll .subtotal{background:#e6effc;font-weight:700}
.payroll .sum{background:#163160;color:white;font-weight:700}
.payroll input[type=number]{width:116px;text-align:right}
.payroll .actions{display:flex;align-items:center;justify-content:flex-end;gap:12px}
.payroll .error{color:#b91c1c;padding:12px}
@media screen{
.payroll .salary-sheet{border-collapse:separate;border-spacing:0}
.payroll .salary-sheet th:last-child,.payroll .salary-sheet td:last-child{position:sticky;right:0;z-index:1;box-shadow:-1px 0 #d9e1eb}
.payroll .salary-sheet tbody tr:not(.subtotal) td:last-child{background:white}
.payroll .salary-sheet .subtotal td:last-child,.payroll .salary-sheet .sum td:last-child{background:inherit}
}
@media print{
.payroll .salary-sheet{table-layout:fixed;overflow-wrap:anywhere}
@page{size:landscape;margin:8mm}
.payroll .controls{display:none}.payroll,.payroll .box{padding:0;overflow:visible;border:0;margin:0}
.payroll table{white-space:normal;font-size:9pt}.payroll th,.payroll td{padding:4px;color:black;border:1px solid #aaa}
}
</style>
<div class="payroll">
<div class="controls">
<div class="bar">
<nav aria-label="薪資類別">
@foreach(['analyst'=>'分析師']+$types+['sheet'=>'薪資表'] as $key=>$label)
<a href="{{ route('ppb.rating.salary.page',['month'=>$currentMonth,'category'=>$key]) }}" @if($category===$key) aria-current="page" @endif>{{ $label }}</a>
@endforeach
<form method="get" action="{{ route('ppb.rating.salary.page') }}">
<input name="category" type="hidden" value="{{ $category }}">
<input aria-label="薪資月份" type="month" name="month" required value="{{ $currentMonth }}" min="2000-01" max="2099-12">
<button>切換月份</button>
</form>
</div>
@if(session('status'))<p role="status">{{ session('status') }}</p>@endif
@if(isset($errors)&&$errors->any())<p role="alert" class="error">{{ $errors->first() }}</p>@endif
@if($category==='analyst')
<datalist id="payrollTitles">
@foreach(array_unique([...array_keys($columns),'累計短文','累計影音']) as $title)<option value="{{ $title }}"></option>@endforeach
</datalist>
@endif
@if($manage && isset($types[$category]))
<dialog id="payrollColumns" aria-labelledby="payrollColumnsTitle">
<div class="bar">
<h3 id="payrollColumnsTitle">管理薪資欄位（{{ count($columns) }}）</h3>
<button type="button" onclick="this.closest('dialog').close()" aria-label="關閉">×</button>
</div>
<p class="hint">行政與臨時人員共用欄位，行政費僅在行政人員表格顯示。固定只保留欄名，金額每月重填。</p>
<datalist id="payrollExamples">@foreach(['TSNA','行政費','YAHOO','表格製作','雜項','證照班'] as $sample)<option value="{{ $sample }}"></option>@endforeach</datalist>
<form method="post" action="{{ route('ppb.payroll.column') }}">
@csrf
<input type="hidden" name="month" value="{{ $currentMonth }}">
<input name="title" list="payrollExamples" required maxlength="60" placeholder="欄位名稱" aria-label="欄位名稱">
<label><input type="checkbox" name="fixed" value="1"> 固定欄位（下月保留）</label>
<button class="primary" name="mode" value="once">新增欄位</button>
</form>
@foreach($columns as $column)
<form method="post" action="{{ route('ppb.payroll.column') }}">
@csrf
<input type="hidden" name="month" value="{{ $currentMonth }}">
<input type="hidden" name="title" value="{{ $column->title }}">
<strong>{{ $column->title }}</strong>
<button name="mode" value="{{ $column->mode==='fixed'?'once':'fixed' }}">{{ $column->mode==='fixed'?'取消固定':'固定' }}</button>
<button name="mode" value="removed">刪除</button>
</form>
@endforeach
</dialog>
@endif
</div>
@if(isset($types[$category]))
@php $owner=app(\App\Services\Ppb\Labor\LaborAccess::class)->allowed(auth('ppb')->user()); @endphp
<div class="bar" style="margin-top:18px">
<div class="staff-heading">
<h2>{{ $currentMonth }}　{{ $types[$category] }}</h2>
@if($manage)
<button type="button" aria-haspopup="dialog" aria-controls="payrollColumns" onclick="document.getElementById('payrollColumns').showModal()">管理薪資欄位</button>
@endif
</div>
@if($manage)
<form method="post" action="{{ route('ppb.payroll.create') }}" @if(auth('ppb')->user()->hasPpbPermission('schedules.view')) target="_top" @endif>
@csrf
<input type="hidden" name="category" value="{{ $category }}">
<input type="hidden" name="first_month" value="{{ $currentMonth }}">
<input name="name" maxlength="80" required placeholder="姓名" aria-label="姓名">
<button class="primary">新增人員</button>
</form>
@endif
</div>
<p class="hint">新增後從本月起計薪。 請先儲存，再產生單據。@if($owner) 勞報單會帶入人員管理中已儲存的勞報資料。@endif</p>
<div class="box"><table>
<thead><tr><th>成員</th>
@foreach($tableColumns as $column)<th>{{ $column->title }}</th>@endforeach
<th>當月總結</th><th>操作</th></tr></thead>
<tbody>
@forelse(collect($staff)->where('category',$category) as $row)
@php $form='pay-'.$row['id']; @endphp
<tr><td>{{ $row['name'] }}{{ \App\Services\Ppb\Labor\PayrollMonths::besideName($row['carry'] ?? null) }}</td>
@foreach($tableColumns as $column)
<td><input form="{{ $form }}" type="number" name="extras[{{ $column->id }}]" aria-label="{{ $column->title }}" value="{{ $row['extras'][$column->title]??'' }}" @disabled(!$manage)></td>
@endforeach
<td><strong>{{ number_format($row['total']) }}</strong></td>
<td><div class="actions">
@if($manage)
<form id="{{ $form }}" method="post" action="{{ route('ppb.payroll.save',$row['id']) }}">@csrf
<input type="hidden" name="month" value="{{ $currentMonth }}"><button>儲存</button></form>
@endif
@if($owner)
@if(($row['total'] > 0 && (!array_key_exists('carry',$row) || ($row['carry']['accrued']??0)>=500))
    || app(\App\Services\Ppb\Labor\StaffDocuments::class)->signed($row,$currentMonth))
<a data-labor-preview aria-haspopup="dialog" aria-controls="laborPdfDialog" href="{{ route('ppb.payroll.document',['staff'=>$row['id'],'kind'=>'labor','month'=>$currentMonth]) }}">勞報單</a>
@endif
@if($row['total'] <= 0)
<span>{{ \App\Services\Ppb\Labor\PayrollMonths::ZERO_NOTICE }}</span>
@else
<a target="_blank" rel="noopener" href="{{ route('ppb.payroll.document',['staff'=>$row['id'],'kind'=>'reward','month'=>$currentMonth]) }}">報酬單</a>
@endif
@endif
</div></td></tr>
@empty
<tr><td colspan="{{ count($tableColumns)+3 }}">本月尚無{{ $types[$category] }}</td></tr>
@endforelse
</tbody></table></div>
@elseif($category==='sheet')
<div class="bar" style="margin-top:18px"><h2>{{ $currentMonth }}　薪資表</h2>
@if($sheet)<button type="button" class="controls" onclick="window.print()">列印／另存 PDF</button>@endif
</div>
@if(!$sheet)
<p class="error">分析師薪資資料不完整，無法產生總計。</p>
@else
<div class="box"><table class="salary-sheet">
@foreach($sheet['groups'] as $group=>$rows)
<tbody>
<tr><th scope="col">{{ $group }}</th>@foreach($sheet['headers'] as $h)<th scope="col">{{ $h }}</th>@endforeach<th scope="col">當月總結</th></tr>
@foreach($rows as $row)
<tr><td>{{ $row['name'] }}</td>
@foreach($sheet['headers'] as $h)<td>{{ isset($row['values'][$h])?number_format($row['values'][$h]):'' }}</td>@endforeach
<td>{{ number_format($row['total']) }}</td></tr>
@endforeach
<tr class="subtotal"><td>{{ $group }}小計</td>@foreach($sheet['totals'][$group] as $total)<td>{{ number_format($total) }}</td>@endforeach</tr>
</tbody>
@endforeach
<tfoot><tr class="sum"><td>總計</td>@foreach($sheet['grand'] as $total)<td>{{ number_format($total) }}</td>@endforeach</tr></tfoot>
</table></div>
@endif
@endif
</div>
@if(isset($types[$category]) && $owner)
<style>#laborPdfDialog{margin:auto}</style>
@include('ppb.labor.preview')
@endif
