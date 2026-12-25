@if(session('status'))
{{-- Match the analyst-management dialog; styles are confined to this page's status dialog. --}}
<style>
.labor-management .labor-status-dialog{width:min(400px,85vw);box-sizing:border-box;border:0;border-radius:12px;padding:24px}
.labor-management .labor-status-dialog::backdrop{background:rgba(15,23,42,.45)}
.labor-management .labor-status-message{font-size:13px;line-height:1.6;white-space:pre-line;overflow-wrap:anywhere;color:#596579;margin:0}
.labor-management .labor-status-actions{display:flex;justify-content:flex-end;margin-top:20px}
</style>
<dialog id="laborStatusDialog" class="labor-status-dialog" aria-labelledby="laborStatusTitle" aria-describedby="laborStatusMessage">
<h2 id="laborStatusTitle" class="card-title">操作提示</h2>
<p id="laborStatusMessage" class="labor-status-message">{{ session('status') }}</p>
<div class="labor-status-actions"><button id="laborStatusClose" class="action" type="button" autofocus>關閉</button></div>
</dialog>
<script src="{{ asset('assets/ppb/labor-status.js') }}?v=1" defer></script>
@endif
