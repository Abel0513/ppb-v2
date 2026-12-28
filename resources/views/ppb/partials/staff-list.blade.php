@php $manage=auth('ppb')->user()->hasPpbPermission('schedules.manage'); @endphp
<div class="card">
<h2 class="card-title">{{ \App\Services\Ppb\StaffPayroll::TYPES[$category] }}</h2>
@if($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
@foreach($manage?$people->prepend(null):$people as $person)
<form class="staff-form" method="post" action="{{ route('ppb.staff.save',$person?->id) }}">
    @csrf
    <input type="hidden" name="category" value="{{ $category }}">
    <label>姓名 <input class="field" name="name" maxlength="80" value="{{ $person?->name }}" required @disabled(!$manage)></label>
    <label>起薪月 <input class="field" type="month" name="first_month" value="{{ $person?->first_month??now('Asia/Taipei')->format('Y-m') }}" required @disabled(!$manage)></label>
    <label>最後計薪月（選填） <input class="field" type="month" name="last_month" value="{{ $person?->last_month }}" @disabled(!$manage)></label>
    @if($manage)<button class="action">{{ $person?'儲存':'新增人員' }}</button>@endif
</form>
@endforeach
</div>
