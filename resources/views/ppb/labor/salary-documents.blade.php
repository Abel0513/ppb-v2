<section class="card labor-section" aria-labelledby="laborSalaryTitle">
<h2 id="laborSalaryTitle" class="card-title">上月勞務報酬單</h2>
@if(!($salaryReady ?? false))
<p>報酬單資料表尚未建立，請依既有 migration 閘門處理。</p>
@else
<form class="labor-actions labor-batch-actions" method="get" action="{{ route('ppb.labor.index') }}">
<label for="salaryMonth">月份</label>
<select id="salaryMonth" name="salary_month" class="admin-user-edit-button">
@foreach($salaryMonths as $month)<option value="{{ $month }}" @selected($month === $salaryMonth)>{{ $month }}</option>@endforeach
</select>
<input type="hidden" name="page" value="{{ $reports->currentPage() }}">
<input type="hidden" name="signature_month" value="{{ $signatureMonth }}">
<button type="submit" class="link">查看</button>
</form>
<div class="labor-actions labor-batch-actions">
<form method="post" action="{{ route('ppb.labor.salary.create-all') }}" onsubmit="return confirm('只產生上個月報酬單，不發送 LINE。確定為所有分析師產生？')">@csrf<input type="hidden" name="confirmed" value="1"><button class="action">全部產生上月報酬單</button></form>
<form method="post" action="{{ route('ppb.labor.salary.send-all') }}" onsubmit="return confirm('將透過目前設定的 LINE 頻道，發送上個月報酬單卡片給所有分析師；沒有文件時會先產生。確定發送？')">@csrf<input type="hidden" name="confirmed" value="1"><button class="action labor-secondary">LINE 批次發送上月報酬單</button></form>
</div>
<div class="table-scroll"><table class="data-table"><thead><tr><th>分析師</th><th>月份</th><th>建立時間</th><th>發送狀態</th><th>操作</th></tr></thead><tbody>
@forelse($salaryDocuments as $d)
<tr><td>{{ $d->display_name ?: $d->name }}</td><td>{{ $d->salary_month }}</td><td class="labor-date">{{ \Carbon\CarbonImmutable::parse($d->created_at)->tz('Asia/Taipei')->format('Y-m-d H:i') }}</td>
<td class="labor-status">{{ ['not_sent'=>'未發送','processing'=>'發送處理中','sent'=>'已發送','unconfirmed'=>'未發送或發送未確認'][$d->send_status] ?? '請核對狀態' }}
@if($d->expires_at && \Carbon\CarbonImmutable::parse($d->expires_at)->isPast())（連結已過期）@endif</td>
<td><div class="labor-actions">
<a class="link" data-labor-preview href="{{ route('ppb.labor.salary.preview',$d->id) }}">預覽</a>
<a class="link" href="{{ route('ppb.labor.salary.download',$d->id) }}">下載</a>
@if($d->salary_month === app(\App\Services\Ppb\Labor\SalaryRewardData::class)->previousMonth())
<form method="post" action="{{ route('ppb.labor.salary.send',$d->id) }}" onsubmit="return confirm('透過目前設定的 LINE 頻道發送這份報酬單卡片；重新發送會讓舊連結失效。確定繼續？')">@csrf<input type="hidden" name="revision" value="{{ $d->revision }}"><button class="link">LINE 發送報酬單卡片</button></form>
@endif
</div></td></tr>
@empty<tr><td colspan="5">尚未產生勞務報酬單。</td></tr>@endforelse
</tbody></table></div>@include('ppb.legacy-admin.pager',['paginator'=>$salaryDocuments])
@endif
</section>
