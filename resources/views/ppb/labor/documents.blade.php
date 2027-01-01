<section class="card labor-section" aria-labelledby="laborDocumentsTitle">
<h2 id="laborDocumentsTitle" class="card-title">報酬單與勞報</h2>
@if(!$salaryReady)<p>報酬單資料表尚未建立，請依既有 migration 閘門處理。</p>@endif
<div class="labor-actions labor-batch-actions">
<form method="post" action="{{ route('ppb.labor.salary.create-all') }}" onsubmit="return confirm('只產生上個月報酬單，不發送 LINE。自動上稿帳號不產生單據。確定產生？')">@csrf<input type="hidden" name="confirmed" value="1"><button class="action" @disabled(!$salaryReady)>全部產生上月報酬單</button></form>
<form method="post" action="{{ route('ppb.labor.salary.send-all') }}" onsubmit="return confirm('將透過目前設定的 LINE 頻道，發送上個月報酬單卡片給分析師，以及上月已儲存薪資且已綁定 LINE 的行政人員與臨時人員；沒有文件時會先產生。自動上稿帳號不發送。確定發送？')">@csrf<input type="hidden" name="confirmed" value="1"><button class="action labor-secondary" @disabled(!$salaryReady)>LINE 批次發送上月報酬單</button></form>
</div>
<form class="labor-actions labor-batch-actions" method="get" action="{{ route('ppb.labor.index') }}">
<label for="laborMonth">月份</label><select id="laborMonth" name="month" class="admin-user-edit-button">
@foreach($months as $availableMonth)<option value="{{ $availableMonth }}" @selected($availableMonth === $month)>{{ $availableMonth }}</option>@endforeach
</select><button type="submit" class="link">查看</button></form>
@if($writer ?? null)
<div class="writer-savings">
    <div><strong>{{ $month }}　自動上稿節省費用</strong>
    <div>{{ $writer->display_name ?: $writer->name }} · 依當月一般計酬規則估算，不產生或發送單據</div></div>
    <strong>{{ $savings === null ? '暫時無法計算' : 'NT$ '.number_format($savings) }}</strong>
</div>
@endif
<div class="table-scroll"><table class="data-table"><tbody>
@php $lastGroup=null; @endphp
@forelse($documents as $d)
@php $group=$d->category??'analyst'; @endphp
@if($lastGroup!==$group)
<tr class="labor-group"><th>{{ \App\Services\Ppb\StaffPayroll::TYPES[$group]??'分析師' }}</th><th>月份</th><th>建立時間</th><th>發送狀態</th><th>簽名狀態</th><th>操作</th></tr>
@php $lastGroup=$group; @endphp
@endif
@if(isset($d->staff_id))
@include('ppb.labor.staff-documents')
@continue
@endif
@php
$carry=$periods->get('analyst:'.$d->analyst_id);
$due=!$carry || $carry->accrued>=500;
@endphp
<tr data-analyst-id="{{ $d->analyst_id }}" data-month="{{ $d->salary_month }}"><td class="labor-identity">{{ $d->display_name ?: $d->name }}{{ \App\Services\Ppb\Labor\PayrollMonths::besideName($carry) }}</td><td class="labor-identity">{{ $d->salary_month }}</td>
<td class="labor-date">
<div>報酬單：{{ $d->salary_created_at ? \Carbon\CarbonImmutable::parse($d->salary_created_at,'UTC')->tz('Asia/Taipei')->format('Y-m-d H:i') : ($d->salary_count > 1 ? '資料重複，請核對' : '尚未產生') }}</div>

@if($due)<div>勞報：{{ $d->report_created_at ? \Carbon\CarbonImmutable::parse($d->report_created_at,'UTC')->tz('Asia/Taipei')->format('Y-m-d H:i') : ($d->report_count > 1 ? '資料重複，請核對' : '尚未產生') }}</div>@endif</td>
<td class="labor-status">@if($d->send_status === 'processing' || $d->report_send_started_at)發送處理中
@elseif($d->send_status === 'sent' || $d->report_sent_at)已發送
@elseif($d->salary_id){{ ['not_sent'=>'未發送','unconfirmed'=>'未發送或發送未確認'][$d->send_status] ?? '請核對狀態' }}
@elseif($d->report_id)未發送
@else 請核對狀態 @endif
@if($d->salary_expires_at && \Carbon\CarbonImmutable::parse($d->salary_expires_at)->isPast())（連結已過期）@endif</td>
<td class="labor-status">@if(!$due)不需簽名@elseif($d->report_id){{ $d->signed_at ? '已簽名' : ($d->report_sent_at ? '已發送未簽' : '未發送') }}
@if(!$d->signed_at && $d->report_expires_at && \Carbon\CarbonImmutable::parse($d->report_expires_at)->isPast())（連結已過期）@endif
@else {{ $d->report_count > 1 ? '資料重複，請核對' : '尚未產生' }} @endif
@if($d->report_id && ($d->signed_at || $d->signed_path))<div class="labor-signature-history-link"><button type="button" class="link" data-labor-signatures="{{ route('ppb.labor.signatures',$d->report_id) }}">簽名紀錄</button></div>@endif</td>
<td><div class="labor-actions">
<div class="labor-document-actions" data-document="salary"><span class="labor-document-label">報酬單</span>
@if($d->salary_id)<a class="link" data-labor-preview href="{{ route('ppb.labor.salary.preview',$d->salary_id) }}">預覽</a><a class="link" href="{{ route('ppb.labor.salary.download',$d->salary_id) }}">下載</a>
@else <span>{{ $d->salary_count > 1 ? '資料重複，請核對' : '尚未產生' }}</span> @endif</div>
@if($due)
<div class="labor-document-actions" data-document="labor"><span class="labor-document-label">勞報</span>
@if($d->report_id)<a class="link" data-labor-preview href="{{ route('ppb.labor.preview',$d->report_id) }}">預覽</a><a class="link" href="{{ route('ppb.labor.download',$d->report_id) }}">下載</a>
@else <span>{{ $d->report_count > 1 ? '資料重複，請核對' : '尚未產生' }}</span> @endif</div>
@endif
@if((int) $d->analyst_id !== \App\Models\PpbAnalyst::AUTO_WRITER_ID && $d->salary_count <= 1 && $d->report_count <= 1 && $salaryReady && (($due && $d->report_id) || ($d->salary_id && $d->salary_month === $previousMonth)))
<form method="post" action="{{ $due && $d->report_id ? route('ppb.labor.send',$d->report_id) : route('ppb.labor.salary.send',$d->salary_id) }}" onsubmit="return confirm('{{ $d->signed_path ? (\App\Services\Ppb\Labor\PayrollMonths::ready() ? '已簽文件會保留。' : '已簽文件會保留，並沿用本筆紀錄重新簽署。') : '' }}確定透過 LINE 發送此月份可用的單據？')">@csrf
<input type="hidden" name="revision" value="{{ $due && $d->report_id ? $d->report_revision : $d->salary_revision }}"><button class="link" type="submit">LINE 發送報酬單卡片</button></form>
@endif
</div></td></tr>
@empty<tr><td colspan="6">此月份尚未產生報酬單或勞報。</td></tr>@endforelse
</tbody></table></div>@include('ppb.legacy-admin.pager',['paginator'=>$documents])
</section>

@if($staffDelivery)
<dialog id="staffLinkDialog" style="margin:auto;width:min(480px,90vw);padding:22px;border:0;border-radius:12px">
<h2 class="card-title">人員單據網址</h2>
<p>首次產生後 7 天內沿用同一網址，重新複製不延長期限。請只交給本人。</p>
<input type="text" readonly aria-label="單據網址" style="width:100%;padding:8px">
<p role="status"></p>
<button type="button" class="action">複製網址</button>
<button type="button" class="link" onclick="this.closest('dialog').close()">關閉</button>
</dialog>
<script>
(() => {
    const dialog = document.getElementById('staffLinkDialog');
    const input = dialog.querySelector('input');
    const status = dialog.querySelector('[role=status]');
    dialog.querySelector('.action').onclick = async () => {
        input.select();
        try { await navigator.clipboard.writeText(input.value); status.textContent='已複製'; }
        catch { status.textContent='請手動複製已選取的網址。'; }
    };
    dialog.onclose = () => { input.value=''; status.textContent=''; };
    document.querySelectorAll('form[data-copy-staff-link]').forEach(form => {
        form.onsubmit = async event => {
            event.preventDefault();

            const button=form.querySelector('button');
            button.disabled=true;
            try {
                const res=await fetch(form.action,{method:'POST',body:new FormData(form),headers:{Accept:'application/json'}});
                if (!res.ok) throw new Error();
                input.value=(await res.json()).url;
                form.closest('tr').querySelector('.labor-status').textContent='已產生網址';
                dialog.showModal();
            } catch { alert('無法產生網址，請重新整理後確認綁定及薪資狀態。'); }
            finally { button.disabled=false; }
        };
    });
})();
</script>
@endif
