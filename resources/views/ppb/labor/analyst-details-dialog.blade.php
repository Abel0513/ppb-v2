<style>
.analyst-labor-dialog{width:min(660px,92vw);max-width:none;max-height:85vh;overflow:auto;box-sizing:border-box;border:0;border-radius:12px;padding:24px}
/* Keep actions outside the scroll area; only the editable fields scroll. */
#analystLaborDialog[open]{display:flex;flex-direction:column;overflow:hidden;max-height:85vh;max-height:85dvh}
#analystLaborDialog > h2{flex-shrink:0}
#analystLaborForm{display:flex;flex-direction:column;min-height:0;overflow:hidden;container-type:inline-size}
.analyst-labor-fields{min-height:0;overflow-y:auto;overscroll-behavior:contain;scrollbar-gutter:stable;padding-right:8px}
.analyst-labor-fields::-webkit-scrollbar{width:10px}
.analyst-labor-fields::-webkit-scrollbar-track{background:#eef2f7;border-radius:6px}
.analyst-labor-fields::-webkit-scrollbar-thumb{background:#8293ad;border-radius:6px;min-height:36px}
@supports not selector(::-webkit-scrollbar){
    .analyst-labor-fields{scrollbar-color:#8293ad #eef2f7}
}
#analystLaborForm > .analyst-labor-actions{flex-shrink:0}
.analyst-labor-dialog::backdrop{background:rgba(15,23,42,.45)}
.analyst-labor-grid,.analyst-labor-images{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px 16px}
.analyst-labor-grid > div,.analyst-labor-images > div{min-width:0}
.analyst-labor-wide{grid-column:1/-1}
#analystLaborForm .field-label{margin:0 0 6px}
#analystLaborForm .field{width:100%;box-sizing:border-box}
#analystLaborForm .field{min-width:0}
.analyst-labor-images{margin-top:16px}
.analyst-labor-picker{display:flex;gap:8px;align-items:center;position:relative}
.analyst-labor-picker input{position:absolute;width:1px;height:1px;opacity:0}
.analyst-labor-picker input:focus-visible + label{outline:2px solid #2349a3;outline-offset:2px}
.analyst-labor-picker input:disabled + label{opacity:.6;cursor:wait}
.analyst-labor-picker .action,.analyst-labor-picker .link{flex:none;cursor:pointer;font-size:13px;padding:6px 10px;min-height:34px}
.analyst-labor-filename{min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-size:13px;color:#475569}
.analyst-labor-progress{display:block;margin-top:6px;color:#92400e;font-size:13px;font-weight:600}
#laborZoom{padding:12px;border:0;border-radius:12px;max-width:96vw;max-height:96dvh;box-sizing:border-box}
#laborZoom::backdrop{background:rgba(15,23,42,.8)}
#laborZoom header{display:flex;align-items:center;justify-content:space-between;margin-bottom:8px}
#laborZoomImage{display:block;width:min(1200px,88vw);height:auto;max-height:calc(92dvh - 90px);object-fit:contain}
.analyst-labor-preview{display:block;width:100%;margin-top:10px;height:156px;padding:0;border:0;border-radius:8px;background:transparent;font:inherit;cursor:zoom-in}
.analyst-labor-preview:focus-visible{outline:2px solid #2349a3;outline-offset:2px}
.analyst-labor-preview:disabled{cursor:default}
.analyst-labor-preview img,.analyst-labor-placeholder{width:100%;height:100%;border-radius:8px;box-sizing:border-box}
.analyst-labor-preview img{object-fit:contain}
.analyst-labor-placeholder:not([hidden]){display:flex;align-items:center;justify-content:center;flex-direction:column;gap:8px;border:1px dashed #a9b8d0;background:#f8fafd;color:#53627b;font-size:13px}
#analystLaborForm [hidden]{display:none}
@container (max-width:472px){
    .analyst-labor-grid,.analyst-labor-images{grid-template-columns:minmax(0,1fr)}
}
.analyst-labor-actions{display:flex;justify-content:flex-end;gap:12px;margin-top:20px}
</style>
@unless($laborListMode ?? false)<button class="action" type="button" id="analystLaborOpen">勞報資料</button>@endunless
<dialog id="analystLaborDialog" class="analyst-labor-dialog" aria-labelledby="analystLaborTitle">
<h2 id="analystLaborTitle" class="card-title">勞報資料</h2>
<p id="analystLaborError" class="error" role="alert" hidden></p>
<form id="analystLaborForm" enctype="multipart/form-data" data-read-url="{{ ($laborListMode ?? false) ? '' : route('ppb.analysts.labor.show',$analyst) }}" data-save-url="{{ ($laborListMode ?? false) ? '' : route('ppb.analysts.labor.save',$analyst) }}">
<div id="analystLaborFields" class="analyst-labor-fields">
@csrf
<div class="analyst-labor-grid">
@foreach(['name'=>'姓名','phone'=>'聯絡電話','identity_number'=>'身分證字號','nationality'=>'國籍','registered_address'=>'戶籍地址','mailing_address'=>'通訊地址','payment_method'=>'支領方式','account'=>'帳戶'] as $field=>$label)
<div @class(['analyst-labor-wide'=>in_array($field,['registered_address','mailing_address'],true)]) @if($field==='account') id="labor-account-field" hidden @endif>
    <label class="field-label" for="labor-{{ $field }}">{{ $label }}</label>
    @if($field==='nationality')
        <select class="field" id="labor-nationality" name="nationality"><option value="">未選擇</option><option value="domestic">本國籍</option><option value="foreign_183">外國籍（在台滿 183 天）</option><option value="foreign_under_183">外國籍（在台未滿 183 天）</option></select>
    @elseif($field==='payment_method')
        <select class="field" id="labor-payment_method" name="payment_method"><option value="">未選擇</option><option value="bank">銀行轉帳</option><option value="cash">現金</option></select>
    @else
        <input class="field" id="labor-{{ $field }}" name="{{ $field }}" type="text" autocomplete="off" maxlength="{{ match($field){'name'=>100,'phone'=>50,'identity_number'=>30,default=>500} }}">
    @endif
</div>
@endforeach
</div>
<div class="analyst-labor-images">
@foreach(['front'=>'正面','back'=>'反面'] as $side=>$label)
<div><span class="field-label">身分證圖片{{ $label }}</span>
<div class="analyst-labor-picker">
<input id="labor-{{ $side }}" name="{{ $side }}" aria-label="選擇身分證{{ $label }}圖片" type="file" accept="image/jpeg,image/png,.jpg,.jpeg,.png">
<label class="action" for="labor-{{ $side }}">選擇檔案</label>
<span class="analyst-labor-filename" id="labor-filename-{{ $side }}">未選擇檔案</span>
<button class="link" type="button" id="labor-clear-{{ $side }}" aria-label="還原{{ $label }}預覽" hidden>還原</button>
</div>
<span class="analyst-labor-progress" role="status" id="labor-progress-{{ $side }}" hidden>上傳中…</span>
<button type="button" class="analyst-labor-preview" id="labor-preview-{{ $side }}" aria-label="放大檢視身分證{{ $label }}" aria-haspopup="dialog" disabled>
<span class="analyst-labor-placeholder" id="labor-placeholder-{{ $side }}" role="status">
    <svg aria-hidden="true" width="30" height="24" viewBox="0 0 30 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="1" y="2" width="28" height="20" rx="3"/><circle cx="9" cy="10" r="3"/><path d="M4 18q5-7 10 0M17 9h8m-8 5h6"/></svg>
    <span id="labor-message-{{ $side }}">尚未上傳{{ $label }}</span>
</span>
<img id="labor-image-{{ $side }}" alt="身分證{{ $label }}" data-url="{{ ($laborListMode ?? false) ? '' : route('ppb.analysts.labor.image',[$analyst,$side]) }}" hidden>
</button>
</div>
@endforeach
</div>
<p class="small-note">選檔後立即上傳並自動蓋章，文字欄位請另按「儲存」。圖片接受 JPEG、PNG，每面最多 5 MiB；可分次上傳，重新上傳僅取代該面。</p>
</div>
<div class="analyst-labor-actions"><button class="action" id="analystLaborSave" type="submit">儲存</button><button class="link" id="analystLaborClose" type="button">關閉</button></div>
</form></dialog>
<dialog id="laborZoom" aria-labelledby="laborZoomTitle">
<header><strong id="laborZoomTitle"></strong><button type="button" class="action" id="laborZoomClose" autofocus>關閉</button></header>
<img id="laborZoomImage" alt="">
</dialog>
<dialog id="analystLaborStatus" class="analyst-labor-dialog" aria-labelledby="analystLaborStatusTitle"><h2 id="analystLaborStatusTitle" class="card-title">操作提示</h2><p id="analystLaborMessage">勞報資料已儲存。</p><div class="analyst-labor-actions"><button class="action" id="analystLaborStatusClose" type="button" autofocus>關閉</button></div></dialog>
<script src="{{ asset('assets/ppb/analyst-labor-details.js') }}?v=7-stamp-v3" defer></script>
