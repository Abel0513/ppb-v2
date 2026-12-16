<section class="card" style="margin-top:18px"><h2 class="card-title">LINE 待綁定清單</h2>
@if(!$linePending['available'])<p class="small-note">LINE 頻道設定或資料表尚未就緒。</p>
@else
<div class="table-scroll"><table class="data-table"><thead><tr><th>LINE 顯示名稱</th><th>LINE ID</th><th>第一次私訊時間</th><th>狀態提示</th><th>綁定既有分析師</th></tr></thead><tbody>
@forelse($linePending['contacts'] as $contact)
<tr><td>{{ $contact['name']?:'名稱未取得' }}</td><td>{{ $contact['masked_id'] }}</td><td>{{ \Carbon\CarbonImmutable::parse($contact['created_at'],'UTC')->tz('Asia/Taipei')->format('Y-m-d H:i') }}</td><td>{{ $contact['bound']?'此 LINE 已綁定給其他分析師':($contact['version']?'待綁定':'資料無法讀取，請重新私訊官方帳號') }}</td><td>
@if($contact['version']&&!$contact['bound']&&count($linePending['targets']))
<form method="post" action="{{ route('ppb.line-analysts.bind',$contact['id']) }}">@csrf<input type="hidden" name="revision_token" value="{{ $contact['version'] }}"><label>既有分析師<select class="field" name="analyst_id" required><option value="">請選擇</option>@foreach($linePending['targets'] as $target)<option value="{{ $target->id }}">#{{ $target->id }} {{ \App\Support\Ppb\MaskedLineId::redact($target->name) }} {{ \App\Support\Ppb\MaskedLineId::redact($target->display_name) }}</option>@endforeach</select></label><label>正式姓名（原名稱仍為暫用時必填）<input class="field" name="formal_name" maxlength="100" autocomplete="off"></label><button class="action" @disabled($blocked)>綁定既有分析師</button></form>
@elseif(!$contact['bound']&&$contact['version'])<span>目前沒有可選的啟用試行分析師。</span>@endif
</td></tr>
@empty<tr><td colspan="5">目前沒有待綁定紀錄。</td></tr>@endforelse
</tbody></table></div>@include('ppb.legacy-admin.pager', ['paginator' => $linePending['contacts']])
@endif
</section>
