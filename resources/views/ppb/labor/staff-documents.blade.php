@php $created=\Carbon\CarbonImmutable::parse($d->staff_created_at,'UTC')->tz('Asia/Taipei')->format('Y-m-d H:i'); @endphp
<tr data-staff-id="{{ $d->staff_id }}" data-month="{{ $d->salary_month }}">
<td class="labor-identity">{{ $d->name }}<div>{{ \App\Services\Ppb\StaffPayroll::TYPES[$d->category] }}</div></td>
<td class="labor-identity">{{ $d->salary_month }}</td>
<td class="labor-date"><div>報酬單：{{ $created }}</div><div>勞報：{{ $created }}</div></td>
<td class="labor-status">不適用</td><td class="labor-status">不適用</td>
<td><div class="labor-actions">
@foreach(['reward'=>'報酬單','labor'=>'勞報'] as $kind=>$label)
<div class="labor-document-actions" data-document="{{ $kind==='reward'?'salary':'labor' }}">
<span class="labor-document-label">{{ $label }}</span>
@foreach(['preview'=>'預覽','download'=>'下載'] as $action=>$text)
<a class="link" @if($action==='preview') data-labor-preview @endif href="{{ route('ppb.labor.staff.document',['staff'=>$d->staff_id,'month'=>$d->salary_month,'kind'=>$kind,'action'=>$action]) }}">{{ $text }}</a>
@endforeach
</div>
@endforeach
</div></td>
</tr>
