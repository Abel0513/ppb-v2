<section class="card labor-section" aria-labelledby="laborDocumentsTitle">
<h2 id="laborDocumentsTitle" class="card-title">報酬單與勞報</h2>
@if(!$salaryReady)<p>報酬單資料表尚未建立，請依既有 migration 閘門處理。</p>@endif
<div class="labor-actions labor-batch-actions">
<form method="post" action="{{ route('ppb.labor.salary.create-all') }}" onsubmit="return confirm('只產生上個月報酬單，不發送 LINE。確定為所有分析師產生？')">@csrf<input type="hidden" name="confirmed" value="1"><button class="action" @disabled(!$salaryReady)>全部產生上月報酬單</button></form>
<form method="post" action="{{ route('ppb.labor.salary.send-all') }}" onsubmit="return confirm('將透過目前設定的 LINE 頻道，發送上個月報酬單卡片給所有分析師；沒有文件時會先產生。確定發送？')">@csrf<input type="hidden" name="confirmed" value="1"><button class="action labor-secondary" @disabled(!$salaryReady)>LINE 批次發送上月報酬單</button></form>
</div>
<form class="labor-actions labor-batch-actions" method="get" action="{{ route('ppb.labor.index') }}">
<label for="laborMonth">月份</label><select id="laborMonth" name="month" class="admin-user-edit-button">
@foreach($months as $availableMonth)<option value="{{ $availableMonth }}" @selected($availableMonth === $month)>{{ $availableMonth }}</option>@endforeach
</select><button type="submit" class="link">查看</button></form>
<div class="table-scroll"><table class="data-table"><thead><tr><th>分析師</th><th>月份</th><th>建立時間</th><th>發送狀態</th><th>簽名狀態</th><th>操作</th></tr></thead><tbody>
@forelse($documents as $d)
<tr data-analyst-id="{{ $d->analyst_id }}" data-month="{{ $d->salary_month }}"><td class="labor-identity">{{ $d->display_name ?: $d->name }}</td><td class="labor-identity">{{ $d->salary_month }}</td>
<td class="labor-date">
<div>報酬單：{{ $d->salary_created_at ? \Carbon\CarbonImmutable::parse($d->salary_created_at,'UTC')->tz('Asia/Taipei')->format('Y-m-d H:i') : ($d->salary_count > 1 ? '資料重複，請核對' : '尚未產生') }}</div>
<div>勞報：{{ $d->report_created_at ? \Carbon\CarbonImmutable::parse($d->report_created_at,'UTC')->tz('Asia/Taipei')->format('Y-m-d H:i') : ($d->report_count > 1 ? '資料重複，請核對' : '尚未產生') }}</div></td>
<td class="labor-status">@if($d->salary_id){{ ['not_sent'=>'未發送','processing'=>'發送處理中','sent'=>'已發送','unconfirmed'=>'未發送或發送未確認'][$d->send_status] ?? '請核對狀態' }}
@if($d->salary_expires_at && \Carbon\CarbonImmutable::parse($d->salary_expires_at)->isPast())（連結已過期）@endif
@elseif($d->report_id){{ $d->report_send_started_at ? '發送處理中' : ($d->report_sent_at ? '已發送' : '未發送') }}
@else 請核對狀態 @endif</td>
<td class="labor-status">@if($d->report_id){{ $d->signed_at ? '已簽名' : ($d->report_sent_at ? '已發送未簽' : '未發送') }}
@if(!$d->signed_at && $d->report_expires_at && \Carbon\CarbonImmutable::parse($d->report_expires_at)->isPast())（連結已過期）@endif
@else {{ $d->report_count > 1 ? '資料重複，請核對' : '尚未產生' }} @endif</td>
<td><div class="labor-actions">
<div class="labor-document-actions" data-document="salary"><span class="labor-document-label">報酬單</span>
@if($d->salary_id)<a class="link" data-labor-preview href="{{ route('ppb.labor.salary.preview',$d->salary_id) }}">預覽</a><a class="link" href="{{ route('ppb.labor.salary.download',$d->salary_id) }}">下載</a>
@else <span>{{ $d->salary_count > 1 ? '資料重複，請核對' : '尚未產生' }}</span> @endif</div>
<div class="labor-document-actions" data-document="labor"><span class="labor-document-label">勞報</span>
@if($d->report_id)<a class="link" data-labor-preview href="{{ route('ppb.labor.preview',[$d->report_id,'kind'=>'blank']) }}">{{ $d->signed_path ? '預覽空白' : '預覽' }}</a><a class="link" href="{{ route('ppb.labor.download',[$d->report_id,'kind'=>'blank']) }}">{{ $d->signed_path ? '下載空白' : '下載' }}</a>
@else <span>{{ $d->report_count > 1 ? '資料重複，請核對' : '尚未產生' }}</span> @endif</div>
@if($d->signed_path)<div class="labor-document-actions" data-document="signed"><a class="link" data-labor-preview href="{{ route('ppb.labor.preview',$d->report_id) }}">預覽簽名</a><a class="link" href="{{ route('ppb.labor.download',$d->report_id) }}">下載簽名</a></div>@endif
@if($d->salary_count <= 1 && $d->report_count <= 1 && $salaryReady && ($d->report_id || ($d->salary_id && $d->salary_month === $previousMonth)))
<form method="post" action="{{ $d->report_id ? route('ppb.labor.send',$d->report_id) : route('ppb.labor.salary.send',$d->salary_id) }}" onsubmit="return confirm('{{ $d->signed_path ? '已簽文件會保留，並沿用本筆紀錄重新簽署。' : '' }}透過目前設定的 LINE 頻道發送同月份報酬單與勞報單的合併卡片；重新發送會讓舊連結失效。確定繼續？')">@csrf
<input type="hidden" name="revision" value="{{ $d->report_id ? $d->report_revision : $d->salary_revision }}"><button class="link" type="submit">{{ $d->report_sent_at || $d->send_status === 'sent' ? '重新發送合併卡片' : 'LINE 發送合併卡片' }}</button></form>
@endif
</div></td></tr>
@empty<tr><td colspan="6">此月份尚未產生報酬單或勞報。</td></tr>@endforelse
</tbody></table></div>@include('ppb.legacy-admin.pager',['paginator'=>$documents])
</section>
