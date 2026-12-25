<style>
.labor-pdf-dialog{width:min(960px,92vw);max-width:92vw;height:85vh;max-height:90vh;padding:0;border:1px solid #d1d5db;border-radius:12px;background:#fff;box-sizing:border-box}
.labor-pdf-dialog::backdrop{background:#0008}
.labor-pdf-dialog[open]{display:flex;flex-direction:column}
.labor-pdf-dialog header{display:flex;align-items:center;justify-content:space-between;gap:16px;padding:12px 16px;border-bottom:1px solid #ddd}
.labor-pdf-dialog h2{font-size:18px;margin:0}
.labor-pdf-dialog button{margin:0;min-height:44px;padding:8px 16px;font-size:16px}
.labor-pdf-dialog iframe{display:block;width:100%;flex:1;min-height:0;border:0}
</style>
<dialog id="laborPdfDialog" class="labor-pdf-dialog" aria-labelledby="laborPdfTitle">
<header><h2 id="laborPdfTitle">PDF 預覽</h2><button type="button" id="laborPdfClose">關閉</button></header>
<iframe id="laborPdfFrame" title="PDF 預覽" referrerpolicy="no-referrer"></iframe>
</dialog>
<script src="{{ asset('assets/ppb/labor-preview.js') }}?v=1" defer></script>
