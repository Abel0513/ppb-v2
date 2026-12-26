<style>
#analystEditDialog{width:min(900px,96vw);height:min(780px,90vh);height:min(780px,90dvh);max-width:none;max-height:none;border:0;padding:0;border-radius:12px;overflow:hidden;box-sizing:border-box}
#analystEditDialog::backdrop{background:rgba(15,23,42,.45)}
#analystEditDismiss{position:absolute;top:12px;right:16px;min-height:36px;padding:0 10px;border:0;background:#fff;cursor:pointer;z-index:1}
#analystEditDialog iframe{width:100%;height:100%;border:0;display:block}
</style>
<dialog id="analystEditDialog" aria-label="編輯分析師"><button id="analystEditDismiss" class="link" type="button" aria-label="關閉編輯分析師視窗">關閉</button><iframe id="analystEditFrame" title="編輯分析師"></iframe></dialog>
<script src="{{ asset('assets/ppb/analyst-edit-dialog.js') }}?v=1" defer></script>
