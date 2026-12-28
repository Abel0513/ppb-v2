@php $manage=auth('ppb')->user()->hasPpbPermission('schedules.manage'); @endphp
<div class="card">
<h2 class="card-title">{{ \App\Services\Ppb\StaffPayroll::TYPES[$category] }}</h2>
@if($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
@if($manage)
@include('ppb.partials.staff-form',['person'=>null])
@endif
<div class="table-scroll">
<table class="data-table">
<thead><tr><th>姓名</th><th>起薪月</th><th>最後計薪月</th>@if($manage)<th>操作</th>@endif</tr></thead>
<tbody>
@forelse($people as $person)
<tr class="staff-row" id="staff-{{ $person->id }}">
<td>{{ $person->name }}</td><td>{{ $person->first_month }}</td><td>{{ $person->last_month??'—' }}</td>
@if($manage)
<td><details><summary>編輯</summary>@include('ppb.partials.staff-form')</details></td>
@endif
</tr>
@empty
<tr><td colspan="{{ $manage?4:3 }}">目前尚無{{ \App\Services\Ppb\StaffPayroll::TYPES[$category] }}。</td></tr>
@endforelse
</tbody></table>
</div>
</div>
