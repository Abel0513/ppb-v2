@php $type=$row['category']; @endphp
<style>
body{font-family:sun-exta;color:#1e293b;font-size:13pt}
.staff-items{width:100%;border-collapse:collapse;margin-top:28px}
.staff-items td,.staff-items th{border-bottom:1px solid #cbd5e1;padding:12px;text-align:left}.staff-items th{background:#eaf1fa}
.staff-items .amount{text-align:right}
</style>
{!! app(\App\Services\Ppb\Labor\SalaryRewardTemplate::class)->staffHeader($row['name'], $month, \App\Services\Ppb\StaffPayroll::TYPES[$type]) !!}
<table class="staff-items">
<tr><th>薪資項目</th><th class="amount">金額（新臺幣）</th></tr>
@if($type==='temporary')
<tr><td>勞保薪資</td><td class="amount">{{ number_format($row['base']) }}</td></tr>
@endif
@foreach($row['extras'] as $title=>$amount)
<tr><td>{{ $title }}</td><td class="amount">{{ number_format($amount) }}</td></tr>
@endforeach
<tr><th>合計</th><th class="amount">{{ number_format($row['total']) }}</th></tr>
</table>
@isset($row['carry'])
<p>{{ \App\Services\Ppb\Labor\PayrollMonths::label($row['carry']) }}</p>
@endisset
