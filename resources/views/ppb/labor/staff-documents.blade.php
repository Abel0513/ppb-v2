@php $created=\Carbon\CarbonImmutable::parse($d->staff_created_at,'UTC')->tz('Asia/Taipei')->format('Y-m-d H:i'); @endphp
<tr data-staff-id="{{ $d->staff_id }}" data-month="{{ $d->salary_month }}">
<td class="labor-identity">{{ $d->name }}{{ \App\Services\Ppb\Labor\PayrollMonths::besideName($staffDelivery[$d->staff_id]['carry'] ?? null) }}</td>
<td class="labor-identity">{{ $d->salary_month }}</td>
@php
$delivery=$staffDelivery[$d->staff_id]??null;
$zero=$delivery['zero']??false;
$carry=$delivery['carry']??null;
$due=!$carry || $carry['accrued']>=500 || ($d->salary_month < \App\Services\Ppb\Labor\PayrollMonths::FIRST_MONTH && !empty($delivery['signed']));
@endphp
@if($zero && empty($delivery['signed']))
<td colspan="4">{{ \App\Services\Ppb\Labor\PayrollMonths::ZERO_NOTICE }}</td>
@else
<td class="labor-date">@unless($zero)<div>報酬單：{{ $created }}</div>@endunless @if($due)<div>勞報：{{ $created }}</div>@endif
</td>
<td class="labor-status">{{ !empty($delivery['active']) ? ($delivery['active']->sent_at?'已發送':'已產生網址') : '未發送' }}</td>
<td class="labor-status">{{ !$due?'不需簽名':(!empty($delivery['signed'])?'已簽名':'未簽名') }}</td>
<td><div class="labor-actions">
@foreach(['reward'=>'報酬單','labor'=>'勞報'] as $kind=>$label)
@continue($zero && $kind==='reward')
@continue(!$due && $kind==='labor')
<div class="labor-document-actions"  data-document="{{ $kind==='reward'?'salary':'labor' }}">
<span class="labor-document-label">{{ $label }}</span>
@foreach(['preview'=>'預覽','download'=>'下載'] as $action=>$text)
<a class="link" @if($action==='preview') data-labor-preview @endif href="{{ route('ppb.labor.staff.document',['staff'=>$d->staff_id,'month'=>$d->salary_month,'kind'=>$kind,'action'=>$action]) }}">{{ $text }}</a>
@endforeach
</div>
@endforeach
@if($delivery && !$zero)
<form method="post" action="{{ route('ppb.labor.staff.issue',$d->staff_id) }}"
    @if($delivery['revision']) onsubmit="return confirm('確定透過 LINE 發送本月單據？')" @else data-copy-staff-link @endif>
@csrf
<input type="hidden" name="month" value="{{ $d->salary_month }}">
@if($delivery['revision'])
<input type="hidden" name="delivery" value="line">
<input type="hidden" name="confirm" value="1">
<input type="hidden" name="contact_revision" value="{{ $delivery['revision'] }}">
<button class="link">LINE 發送報酬單卡片</button>
@else
<input type="hidden" name="delivery" value="copy">
<button class="link">產生網址</button>
@endif
</form>
@endif
</div></td>
@endif
</tr>
