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
#analystLaborForm .field,#analystLaborForm input[type=file]{width:100%;box-sizing:border-box}
#analystLaborForm .field{min-width:0}
.analyst-labor-guide{margin:16px 0 12px;padding:10px 12px;background:#f0f5fc;color:#334971;border-left:3px solid #6884b6;border-radius:6px;font-size:13px;line-height:1.6}
.analyst-labor-preview{margin-top:10px;height:156px}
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
<p class="analyst-labor-guide">身分證影本需蓋『勞保專用章』，註明『僅供申報使用，其他用途無效』並附日期；章與註記不可遮住姓名、身分證字號、戶籍地址。</p>
<div class="analyst-labor-images">
@foreach(['front'=>'正面','back'=>'反面'] as $side=>$label)
<div><label class="field-label" for="labor-{{ $side }}">身分證圖片{{ $label }}</label>
<input id="labor-{{ $side }}" name="{{ $side }}" type="file" accept="image/jpeg,image/png,.jpg,.jpeg,.png">
<div class="analyst-labor-preview">
<div class="analyst-labor-placeholder" id="labor-placeholder-{{ $side }}" role="status">
    <svg aria-hidden="true" width="30" height="24" viewBox="0 0 30 24" fill="none" stroke="currentColor" stroke-width="1.5"><rect x="1" y="2" width="28" height="20" rx="3"/><circle cx="9" cy="10" r="3"/><path d="M4 18q5-7 10 0M17 9h8m-8 5h6"/></svg>
    <span id="labor-message-{{ $side }}">尚未上傳{{ $label }}</span>
</div>
<img id="labor-image-{{ $side }}" alt="身分證{{ $label }}" data-url="{{ ($laborListMode ?? false) ? '' : route('ppb.analysts.labor.image',[$analyst,$side]) }}" hidden>
</div>
</div>
@endforeach
</div>
<p class="small-note">圖片接受 JPEG、PNG，每面最多 5 MiB；可分次上傳，重新上傳僅取代該面。</p>
</div>
<div class="analyst-labor-actions"><button class="action" id="analystLaborSave" type="submit">儲存</button><button class="link" id="analystLaborClose" type="button">關閉</button></div>
</form></dialog>
<dialog id="analystLaborStatus" class="analyst-labor-dialog" aria-labelledby="analystLaborStatusTitle"><h2 id="analystLaborStatusTitle" class="card-title">操作提示</h2><p id="analystLaborMessage">勞報資料已儲存。</p><div class="analyst-labor-actions"><button class="action" id="analystLaborStatusClose" type="button" autofocus>關閉</button></div></dialog>
<script src="{{ asset('assets/ppb/analyst-labor-details.js') }}?v=4-staff-width" defer></script>
