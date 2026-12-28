<form class="staff-form" method="post" action="{{ route('ppb.staff.save',$person?->id) }}">
    @csrf
    <input type="hidden" name="category" value="{{ $category }}">
    <label>姓名 <input class="field" name="name" maxlength="80" value="{{ $person?->name }}" required @disabled(!$manage)></label>
    <label>起薪月 <input class="field" type="month" name="first_month" value="{{ $person?->first_month??now('Asia/Taipei')->format('Y-m') }}" required @disabled(!$manage)></label>
    <label>最後計薪月（選填） <input class="field" type="month" name="last_month" value="{{ $person?->last_month }}" @disabled(!$manage)></label>
    <button class="action">{{ $person?'儲存':'新增人員' }}</button>
</form>
