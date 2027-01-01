@extends('ppb.layout')
@section('title','勞報管理')
@push('styles')
<link rel="stylesheet" href="{{ asset('assets/ppb/ppb-v2-lists.css') }}?v=20261126">
<style>
.labor-management .labor-create-row{display:flex;flex-wrap:wrap;align-items:center;gap:15px}
.labor-management .labor-create-row label{margin:0}
.labor-management .labor-create-row select{flex:0 1 auto;min-width:0;max-width:100%}
.labor-management .labor-actions{display:flex;flex-wrap:wrap;align-items:center;gap:12px}
.labor-management .labor-actions form{margin:0}
.labor-management .labor-section{margin-top:24px}
.labor-management .labor-section .card-title{margin-bottom:18px}
.labor-management .labor-batch-actions{margin-bottom:18px}
.labor-management .labor-create-row .action,.labor-management .labor-batch-actions .action{min-height:38px;padding:0 16px;font-size:13px}
.labor-management .action.labor-secondary{background:#edf0fb;color:#2f4391;border:1px solid #cfd7e5}
.labor-management .labor-actions .link{font-size:13px;white-space:nowrap;text-decoration:none}
.labor-management .labor-actions button.link{appearance:none;border:0;background:transparent;padding:0;min-height:0;font-family:inherit;line-height:inherit;cursor:pointer}
.labor-management .labor-actions .link:hover{text-decoration:underline}
.labor-management .labor-actions .link:focus-visible{outline:2px solid #6577b9;outline-offset:4px;border-radius:2px}
.labor-management .labor-section .data-table{min-width:640px}
.labor-management .labor-document-actions{display:flex;flex-wrap:wrap;align-items:center;gap:8px}
.labor-management .labor-document-label{font-size:12px;color:#64748b}
.labor-management .labor-signature-history-link button{appearance:none;border:0;background:transparent;padding:0;font:inherit;font-size:13px;cursor:pointer}
.labor-management .labor-identity,.labor-management .labor-date,.labor-management .labor-status{white-space:nowrap}
.labor-management .writer-savings {
    display:flex; align-items:center; justify-content:space-between; flex-wrap:wrap;
    gap:12px; padding:16px 20px; margin:0 0 20px; border-radius:10px;
    background:#f0f4ff; color:#53647e; font-size:13px; line-height:1.7;
}
.labor-management .writer-savings strong { color:var(--admin-primary); font-size:15px }
.labor-management .writer-savings > strong { font-size:22px; font-variant-numeric:tabular-nums }
.labor-management .labor-batch-actions select,.labor-management .labor-create-row select {
    min-height:38px; border:1px solid var(--admin-border); border-radius:8px; padding:0 12px;
}
.labor-management form.labor-batch-actions { padding-top:18px; border-top:1px solid var(--admin-border) }
.labor-management .labor-batch-actions .link,.labor-management .labor-actions .labor-document-actions .link {
    display:inline-flex; align-items:center; padding:6px 10px; border-radius:7px;
    border:1px solid var(--admin-border); color:var(--admin-primary); background:white; cursor:pointer;
}
.labor-management .labor-group th { background:#eef2fb; color:#304273 }
@media(max-width:680px) {
    .labor-management .labor-create-row,.labor-management div.labor-batch-actions { display:grid; grid-template-columns:minmax(0,1fr); gap:10px }
    .labor-management .labor-create-row > :is(select,button),.labor-management .labor-batch-actions .action { width:100% }
    .labor-management .labor-section .data-table,.labor-section tbody,.labor-section .labor-group th:first-child {
        display:block; min-width:0; width:100%;
    }
    .labor-management .labor-section tr { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:10px; padding:16px 0 }
    .labor-management .labor-section .labor-group { display:block; padding:0 }
    .labor-section .labor-group th:not(:first-child) { display:none }
    .labor-management .labor-section td { padding:0; border:0; white-space:normal; overflow-wrap:anywhere }
    .labor-section td:first-child { font-weight:700 }
    .labor-section td:nth-child(2) { text-align:right }
    .labor-section td:is(.labor-date,:last-child) { grid-column:1/-1 }
    .labor-section td.labor-status::before { display:block; font-size:12px; color:#64748b }
    .labor-section td:nth-child(4)::before { content:"發送狀態" }
    .labor-section td:nth-child(5)::before { content:"簽名狀態" }
    .labor-section .labor-actions { gap:10px }
    .labor-section .labor-document-actions { width:100% }
    .labor-section .labor-document-label { width:44px }
    .labor-management .labor-section tr + tr { border-top:1px solid var(--admin-border) }
}
</style>
@endpush
@section('body')
<div class="admin-layout">@include('ppb.partials.sidebar')<div class="admin-main">@include('ppb.partials.topbar')
<main class="admin-content"><div class="admin-content-inner labor-management">
<h1 class="heading">勞報管理</h1>
@if($errors->any())<div class="error">{{ $errors->first() }}</div>@endif
<form class="card labor-create-row" method="post" action="{{ route('ppb.labor.salary.create') }}">@csrf
<label for="laborAnalyst">分析師</label><select id="laborAnalyst" name="analyst_id" class="admin-user-edit-button" required><option value="">請選擇分析師</option>
@foreach($analysts as $a)<option value="{{ $a->id }}">{{ $a->display_name ?: $a->name }}</option>@endforeach</select>
<button class="action" type="submit" @disabled(!($salaryReady ?? false))>產生上月勞務報酬單</button>
<button type="button" class="action" style="margin-left:auto" id="mergeLabor" data-url="{{ route('ppb.labor.bundle') }}">合併所有勞報單</button>
</form>
<dialog id="laborBundleDialog" aria-labelledby="bundleTitle" style="margin:auto;max-width:min(480px,90vw);padding:24px;border:0;border-radius:12px">
<h2 id="bundleTitle">合併所有勞報單</h2>
<div role="status" style="margin:16px 0"></div>
<div class="labor-actions">
<button class="action" type="button" id="bundleDownload">下載 PDF</button>
<button class="link" type="button" onclick="this.closest('dialog').close()">關閉</button>
</div>
</dialog>
<script>
(() => {
    const trigger = document.getElementById('mergeLabor');
    const dialog = document.getElementById('laborBundleDialog');
    const message = dialog.querySelector('[role=status]');
    const download = document.getElementById('bundleDownload');
    trigger.onclick = async () => {
        const month = document.getElementById('laborMonth').value;
        const url = trigger.dataset.url + '?month=' + encodeURIComponent(month);
        trigger.disabled = download.disabled = true;
        message.textContent = '正在核對簽名…';
        dialog.showModal();
        try {
            const response = await fetch(url, {headers:{Accept:'application/json'}});
            if (!response.ok) throw new Error();
            const {count, pending} = await response.json();
            message.textContent = month + ' 已簽名 ' + count + ' 份。' +
                (pending.length ? '尚未簽名：' + pending.join('、') : '沒有待簽名的人員。');
            download.disabled = !count;
        } catch {
            message.textContent = '無法核對簽名，請重新整理後再試。';
        } finally {
            trigger.disabled = false;
        }
        download.onclick = async () => {
            download.disabled = trigger.disabled = true;
            try {
                const response = await fetch(url + '&download=1', {headers:{Accept:'application/json'}});
                if (!response.ok || response.headers.get('Content-Type') !== 'application/pdf') throw new Error();
                const link = document.createElement('a');
                link.href = URL.createObjectURL(await response.blob());
                link.download = month + '-勞報單.pdf';
                link.click();
                setTimeout(() => URL.revokeObjectURL(link.href), 60000);
                dialog.close();
            } catch {
                message.textContent = '合併失敗，請確認本月已簽名的勞報單檔案完整後重試。';
            } finally {
                trigger.disabled = download.disabled = false;
            }
        };
    };
})();
</script>
@include('ppb.labor.documents')
@include('ppb.labor.preview')
@include('ppb.labor.status-dialog')
@include('ppb.labor.signature-history')
</div></main></div></div>
@endsection
