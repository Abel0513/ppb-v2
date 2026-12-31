@php $laborOwner=app(\App\Services\Ppb\Labor\LaborAccess::class)->allowed(auth('ppb')->user()); $manage=auth('ppb')->user()->hasPpbPermission('schedules.manage'); @endphp
<div class="card">
@include('ppb.partials.staff-tabs')
<h2 class="card-title">{{ \App\Services\Ppb\StaffPayroll::TYPES[$category] }}</h2>
@if($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
@if($manage)
@include('ppb.partials.staff-form',['person'=>null])
@endif
<div class="table-scroll">
<table class="data-table">
<thead><tr><th>姓名</th><th>起薪月</th><th>最後計薪月</th>
@if($lineOwner)<th>LINE 顯示名稱</th><th>綁定狀態</th>@endif
@if($manage || $lineOwner || $laborOwner)<th>操作</th>@endif</tr></thead>
<tbody>
@forelse($people as $person)
<tr class="staff-row" id="staff-{{ $person->id }}">
<td>{{ $person->name }}</td><td>{{ $person->first_month }}</td><td>{{ $person->last_month??'—' }}</td>
@if($lineOwner)
@php $binding=$bindings[$person->id]; $bound=$binding['revision']!==null; @endphp
<td>{{ $binding['name'] }}</td>
<td><span class="status {{ $bound?'enabled':'disabled' }}">{{ $bound?'已綁定':'未綁定' }}</span></td>
@endif
@if($manage || $lineOwner || $laborOwner)
<td><div class="line-actions staff-actions">
@if($laborOwner)
<button type="button" class="action" aria-haspopup="dialog" aria-controls="analystLaborDialog" data-analyst-labor
    data-read-url="{{ route('ppb.staff.labor.show',$person->id) }}" data-save-url="{{ route('ppb.staff.labor.save',$person->id) }}"
    data-front-url="{{ route('ppb.staff.labor.image',[$person->id,'front']) }}" data-back-url="{{ route('ppb.staff.labor.image',[$person->id,'back']) }}">勞報資料</button>
@endif
@if($manage)
<button type="button" class="link analyst-edit-link" aria-haspopup="dialog" aria-controls="edit-staff-{{ $person->id }}"
    onclick="document.getElementById(this.getAttribute('aria-controls')).showModal()">編輯</button>
@endif
@if($lineOwner)
<button type="button" class="action" aria-haspopup="dialog" aria-controls="staffLine"
    data-url="{{ route('ppb.staff.line',[$person->id,$bound?'swap':'bind']) }}"
    data-revision="{{ $binding['revision'] }}" data-name="{{ $person->name }}" @disabled($blocked)>{{ $bound?'換綁':'綁定' }}</button>
@if($bound)
<form method="post" action="{{ route('ppb.staff.line',[$person->id,'unbind']) }}" onsubmit="return confirm('確定解除 LINE 綁定並返回待綁定清單？')">
@csrf
<input type="hidden" name="category" value="{{ $category }}">
<input type="hidden" name="confirm" value="1">
<input type="hidden" name="revision_token" value="{{ $binding['revision'] }}">
<button class="action" @disabled($unbindBlocked)>解除綁定</button>
</form>
@endif
@endif
@if($manage)
<form method="post" action="{{ route('ppb.staff.destroy',$person->id) }}" data-name="{{ $person->name }}"
    onsubmit="return confirm('確定要刪除「' + this.dataset.name + '」嗎？刪除後將從所有月份的薪資名單移除，並解除相關 LINE 綁定。此操作無法復原。')">
@csrf
@method('DELETE')
<input type="hidden" name="category" value="{{ $category }}">
<button type="submit" class="link staff-delete">刪除</button>
</form>
@endif
</div></td>
@endif
</tr>
@empty
<tr><td colspan="{{ 3+(int)($manage || $lineOwner || $laborOwner)+($lineOwner?2:0) }}">目前尚無{{ \App\Services\Ppb\StaffPayroll::TYPES[$category] }}。</td></tr>
@endforelse
</tbody></table>
</div>
</div>

@if($manage)
@foreach($people as $person)
<dialog class="staff-modal" id="edit-staff-{{ $person->id }}" aria-label="編輯{{ $person->name }}">
<button class="close-staff link" type="button" onclick="this.closest('dialog').close()">關閉</button>
<h2 class="card-title">編輯{{ \App\Services\Ppb\StaffPayroll::TYPES[$category] }}</h2>
@include('ppb.partials.staff-form')
</dialog>
@endforeach
@endif
@if($lineOwner)
<dialog id="staffLine" class="staff-modal" aria-labelledby="staffLineTitle">
<h2 id="staffLineTitle" class="card-title"></h2>
<form method="post">
@csrf
<input type="hidden" name="category" value="{{ $category }}">
<input type="hidden" name="confirm" value="1">
<input type="hidden" name="revision_token">
<input type="hidden" name="contact_revision">
@if(count($linePending['choices']))
<label>待綁定 LINE<select class="field" name="contact_id" required>
<option value="">請選擇</option>
@foreach($linePending['choices'] as $contact)
<option value="{{ $contact['id'] }}" data-version="{{ $contact['version'] }}">{{ $contact['name'] ?: '名稱未取得' }} {{ $contact['masked_id'] }}</option>
@endforeach
</select></label>
@else
<p>目前沒有待綁定 LINE，請先私訊官方帳號</p>
@endif
<div class="line-actions">
<button class="action" type="button" onclick="this.closest('dialog').close()">取消</button>
@if(count($linePending['choices']))<button class="action" type="submit">綁定</button>@endif
</div>
</form>
</dialog>
<script>
(() => {
    const dialog = document.getElementById('staffLine');
    const form = dialog.querySelector('form');
    document.querySelectorAll('[aria-controls="staffLine"]').forEach(button => {
        button.onclick = () => {
            form.reset();
            form.action = button.dataset.url;
            form.elements.revision_token.value = button.dataset.revision;
            dialog.querySelector('h2').textContent = button.textContent + ' ' + button.dataset.name;
            const submit = form.querySelector('[type=submit]');
            if (submit) submit.textContent = button.textContent;
            dialog.showModal();
        };
    });
    form.onsubmit = () => {
        form.elements.contact_revision.value = form.elements.contact_id.selectedOptions[0].dataset.version;
        return !form.elements.revision_token.value || confirm('確定換綁？原 LINE 將回到待綁定清單。');
    };
})();
</script>
@endif
