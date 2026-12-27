<meta name="csrf-token" content="{{ csrf_token() }}">
<style>
#salaryOtherDialog{margin:auto;border:1px solid #cfd8e3;border-radius:14px;width:min(880px,calc(100vw - 24px));max-height:86dvh;padding:0;color:#0f172a;background:#fff}
#salaryOtherDialog[open]{display:flex;flex-direction:column}#salaryOtherDialog::backdrop{background:rgba(15,23,42,.42)}
#salaryOtherDialog header{padding:16px 20px;display:flex;align-items:center;justify-content:space-between;gap:12px;border-bottom:1px solid #dbe3ec;background:#f8fafc}
#salaryOtherDialog h2{font-size:16px}#salaryOtherDialog header p{font-size:13px;color:#64748b;margin-top:4px}
#salaryOtherDialog .other-body{overflow:auto;padding:16px 20px}#salaryOtherDialog .other-entry{display:grid;grid-template-columns:minmax(120px,2fr) minmax(100px,1fr) auto;gap:12px;align-items:end;border-bottom:1px solid #dbe3ec;padding:14px 0}
#salaryOtherDialog label{display:flex;flex-direction:column;gap:6px;font-size:14px}#salaryOtherDialog input:not([type=checkbox]){width:100%;height:38px;padding:8px;border:1px solid #cfd8e3;border-radius:8px}
#salaryOtherDialog .other-check{flex-direction:row;align-items:center;min-height:38px}#salaryOtherDialog .other-actions{grid-column:1/-1;display:flex;gap:12px}#salaryOtherDialog [role=status]{white-space:pre-line;margin:12px 0;color:#475569}
#salaryOtherDialog footer{padding:14px 20px;border-top:1px solid #dbe3ec;display:flex;justify-content:space-between;align-items:center;gap:12px}
@media(max-width:600px){#salaryOtherDialog .other-entry{grid-template-columns:1fr 1fr}#salaryOtherDialog .other-check{grid-column:1/-1}}
</style>
<dialog id="salaryOtherDialog" aria-labelledby="salaryOtherTitle" data-can-manage="{{ auth('ppb')->user()?->hasPpbPermission('evaluations.manage') ? '1' : '0' }}">
<header><div><h2 id="salaryOtherTitle">其他費用</h2><p>月份：{{ $currentMonth }}</p></div><button type="button" class="detail-modal-close" data-other-close aria-label="關閉">×</button></header>
<div class="other-body"><p role="status" id="salaryOtherStatus"></p><div id="salaryOtherRows"></div><div id="salaryOtherAdd"></div></div>
<footer><strong>其他合計：<span id="salaryOtherTotal">0</span></strong><button type="button" class="btn btn-light" data-other-close>關閉</button></footer>
</dialog>
<script src="{{ asset('assets/ppb/salary-other-fees.js') }}?v=1" defer></script>
