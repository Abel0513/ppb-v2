<meta name="csrf-token" content="{{ csrf_token() }}">
<style>
#salaryOtherDialog{margin:auto;border:1px solid #cfd8e3;border-radius:14px;width:min(880px,calc(100vw - 24px));max-height:86dvh;padding:0;color:#0f172a;background:#fff}
#salaryOtherDialog[open]{display:flex;flex-direction:column}#salaryOtherDialog::backdrop{background:rgba(15,23,42,.42)}
#salaryOtherDialog header{padding:16px 20px;display:flex;align-items:center;justify-content:space-between;gap:12px;border-bottom:1px solid #dbe3ec;background:#f8fafc}
#salaryOtherDialog h2{font-size:16px}#salaryOtherDialog header p{font-size:13px;color:#64748b;margin-top:4px}
#salaryOtherDialog .other-body{overflow:auto;padding:16px 20px}#salaryOtherDialog .other-head,#salaryOtherDialog .other-entry{display:grid;grid-template-columns:minmax(150px,1fr) 110px 90px 164px;gap:12px;align-items:center;min-width:600px}#salaryOtherDialog .other-head{font-size:14px;font-weight:600;color:#475569;padding:10px 0;border-bottom:1px solid #cfd8e3}#salaryOtherDialog .other-entry{border-bottom:1px solid #dbe3ec;padding:12px 0}
#salaryOtherDialog input:not([type=checkbox]){width:100%;height:38px;padding:8px;border:1px solid #cfd8e3;border-radius:8px}
#salaryOtherDialog .other-check{display:flex;align-items:center;justify-content:center;min-height:38px}#salaryOtherDialog .other-actions{display:flex;gap:8px;white-space:nowrap}#salaryOtherDialog .other-actions .btn{padding:0 10px}#salaryOtherDialog [role=status]{white-space:pre-line;margin:12px 0;color:#475569}
#salaryOtherDialog footer{padding:14px 20px;border-top:1px solid #dbe3ec;display:flex;justify-content:space-between;align-items:center;gap:12px}

</style>
<dialog id="salaryOtherDialog" aria-labelledby="salaryOtherTitle" data-can-manage="{{ auth('ppb')->user()?->hasPpbPermission('evaluations.manage') ? '1' : '0' }}">
<header><div><h2 id="salaryOtherTitle">其他費用</h2><p>月份：{{ $currentMonth }}</p></div><button type="button" class="detail-modal-close" data-other-close aria-label="關閉">×</button></header>
<div class="other-body"><p role="status" id="salaryOtherStatus"></p><div class="other-head"><span>項目名稱</span><span>金額</span><span>計入勞報</span><span>操作</span></div><div id="salaryOtherRows"></div><div id="salaryOtherAdd"></div></div>
<footer><strong>其他合計：<span id="salaryOtherTotal">0</span></strong><button type="button" class="btn btn-light" data-other-close>關閉</button></footer>
</dialog>
<script src="{{ asset('assets/ppb/salary-other-fees.js') }}?v=3" defer></script>
