<section class="card" aria-labelledby="line-pending-title">
<h2 id="line-pending-title">LINE 待綁定清單</h2>
@if(!$linePending['available'])
<p class="sub">測試 LINE 設定或必要資料表尚未就緒，暫不開放綁定。</p>
@else
<p class="sub">僅列目前測試頻道尚未綁定的紀錄；請選擇一位既有的試行分析師，不會新增分析師。</p>
<div class="table-scroll"><table class="data-table"><thead><tr><th>LINE 顯示名稱</th><th>LINE ID</th><th>綁定既有分析師</th></tr></thead><tbody>
@forelse($linePending['contacts'] as $contact)
<tr><td>{{ $contact['name'] ?? '名稱未取得' }}</td><td><span style="overflow-wrap:anywhere">{{ $contact['user_id'] ?? '資料無法讀取，請由管理員核對' }}</span></td><td>
@if($contact['version'] && count($linePending['targets']))
<form method="post" action="{{ route('ppb.analysts.line-pending.bind',$contact['id']) }}">
@csrf<input type="hidden" name="revision_token" value="{{ $contact['version'] }}">
<label>既有分析師<select class="field" name="analyst_id" required><option value="">請選擇</option>@foreach($linePending['targets'] as $target)<option value="{{ $target->id }}">#{{ $target->id }} {{ $target->name }}{{ $target->display_name ? '（'.$target->display_name.'）' : '' }}</option>@endforeach</select></label>
<label>正式姓名（原名稱仍為暫用時必填）<input class="field" name="formal_name" maxlength="100" autocomplete="off"></label>
<button class="action" type="submit">綁定既有分析師</button></form>
@elseif($contact['version'])<span>目前沒有可選的啟用試行分析師。</span>@endif
</td></tr>
@empty<tr><td colspan="3" class="empty">目前沒有待綁定紀錄。</td></tr>@endforelse
</tbody></table></div><div class="pager">{{ $linePending['contacts']->links() }}</div>
@endif
</section>
