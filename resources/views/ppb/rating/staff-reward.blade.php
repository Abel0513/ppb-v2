@php $type=$row['category']; @endphp
<style>
body{font-family:sun-exta;color:#1e293b;font-size:13pt}
h1{color:#193960;font-size:24pt}table{width:100%;border-collapse:collapse;margin-top:28px}
td,th{border-bottom:1px solid #cbd5e1;padding:12px;text-align:left}th{background:#eaf1fa}
.amount{text-align:right}
</style>
<h1>報酬單</h1>
<p>{{ $month }}　{{ \App\Services\Ppb\StaffPayroll::TYPES[$type] }}　{{ $row['name'] }}</p>
<table>
<tr><th>薪資項目</th><th class="amount">金額（新臺幣）</th></tr>
<tr><td>{{ \App\Services\Ppb\StaffPayroll::BASE[$type] }}</td><td class="amount">{{ number_format($row['base']) }}</td></tr>
@foreach($row['extras'] as $title=>$amount)
<tr><td>{{ $title }}</td><td class="amount">{{ number_format($amount) }}</td></tr>
@endforeach
<tr><th>合計</th><th class="amount">{{ number_format($row['total']) }}</th></tr>
</table>
