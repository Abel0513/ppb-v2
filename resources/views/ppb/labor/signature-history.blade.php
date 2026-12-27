<style>
.labor-history-dialog{width:min(800px,94vw);max-height:86dvh;margin:auto;padding:0;border:1px solid #d1d5db;border-radius:12px;background:#fff;box-sizing:border-box}
.labor-history-dialog::backdrop{background:#0008}.labor-history-dialog[open]{display:flex;flex-direction:column}
.labor-history-dialog header,.labor-history-dialog footer{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:14px 18px;flex-shrink:0}
.labor-history-dialog header{border-bottom:1px solid #ddd}.labor-history-dialog footer{border-top:1px solid #ddd}
.labor-history-dialog h2{font-size:18px;margin:0}.labor-history-dialog button{font-size:13px;min-height:36px;padding:6px 12px;cursor:pointer}
.labor-history-dialog .history-body{padding:16px 18px;overflow:auto;min-height:0}.labor-history-dialog .history-note{font-size:13px;color:#64748b;margin:0 0 16px}
.labor-history-dialog article{border:1px solid #e2e8f0;border-radius:8px;padding:12px;margin:12px 0}
.labor-history-dialog dl{margin:0;display:grid;grid-template-columns:84px minmax(0,1fr);gap:8px 12px;font-size:14px}
.labor-history-dialog dt{color:#64748b}.labor-history-dialog dd{margin:0;white-space:pre-wrap;overflow-wrap:anywhere}
.labor-history-dialog details{margin-top:12px;font-size:12px;overflow-wrap:anywhere}.labor-history-dialog summary{cursor:pointer;color:#2f4391}
.labor-history-dialog .history-pages{display:flex;align-items:center;gap:10px;flex-wrap:wrap}
@media(max-width:480px){.labor-history-dialog dl{grid-template-columns:1fr;gap:4px}.labor-history-dialog dd{margin-bottom:8px}}
</style>
<dialog id="laborSignatureHistory" class="labor-history-dialog" aria-labelledby="laborSignatureHistoryTitle">
<header><h2 id="laborSignatureHistoryTitle">簽名紀錄</h2><button type="button" data-history-close class="admin-user-edit-button">關閉</button></header>
<div class="history-body"><p class="history-note">時間為台北時間。裝置資訊為瀏覽器提供的 User-Agent，不是手機序號。此功能上線前的簽名沒有當時的 IP 與裝置紀錄，不會補造。</p><div id="laborSignatureHistoryContent" aria-live="polite"></div></div>
<footer><div class="history-pages"><button type="button" id="laborHistoryPrevious" class="admin-user-edit-button" disabled>上一頁</button><span id="laborHistoryPage"></span><button type="button" id="laborHistoryNext" class="admin-user-edit-button" disabled>下一頁</button></div><button type="button" data-history-close class="admin-user-edit-button">關閉</button></footer>
</dialog>
<script src="{{ asset('assets/ppb/labor-signature-history.js') }}?v=1" defer></script>
