<style>
.analyst-labor-dialog{width:min(660px,92vw);max-height:85vh;overflow:auto;box-sizing:border-box;border:0;border-radius:12px;padding:24px}
/* Keep actions outside the scroll area; only the editable fields scroll. */
#analystLaborDialog[open]{display:flex;flex-direction:column;overflow:hidden;max-height:85vh;max-height:85dvh}
#analystLaborDialog > h2{flex-shrink:0}
#analystLaborForm{display:flex;flex-direction:column;min-height:0;overflow:hidden}
.analyst-labor-fields{min-height:0;overflow:auto;overscroll-behavior:contain}
#analystLaborForm > .analyst-labor-actions{flex-shrink:0}
.analyst-labor-dialog::backdrop{background:rgba(15,23,42,.45)}
.analyst-labor-dialog .field{width:100%;box-sizing:border-box}
.analyst-labor-images{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:16px}
.analyst-labor-images img{display:block;max-width:100%;max-height:180px;margin-top:10px}
.analyst-labor-actions{display:flex;justify-content:flex-end;gap:12px;margin-top:20px}
</style>
@unless($laborListMode ?? false)<button class="action" type="button" id="analystLaborOpen">勞報資料</button>@endunless
<dialog id="analystLaborDialog" class="analyst-labor-dialog" aria-labelledby="analystLaborTitle">
<h2 id="analystLaborTitle" class="card-title">勞報資料</h2>
<p id="analystLaborError" class="error" role="alert" hidden></p>
<form id="analystLaborForm" enctype="multipart/form-data" data-read-url="{{ ($laborListMode ?? false) ? '' : route('ppb.analysts.labor.show',$analyst) }}" data-save-url="{{ ($laborListMode ?? false) ? '' : route('ppb.analysts.labor.save',$analyst) }}">
<div class="analyst-labor-fields">
@csrf
@foreach(['name'=>'姓名','phone'=>'聯絡電話','identity_number'=>'身分證','registered_address'=>'戶籍地址','mailing_address'=>'通訊地址','account'=>'帳戶'] as $field=>$label)
<label class="field-label" for="labor-{{ $field }}">{{ $label }}</label>
<input class="field" id="labor-{{ $field }}" name="{{ $field }}" type="text" autocomplete="off" maxlength="{{ match($field){'name'=>100,'phone'=>50,'identity_number'=>30,default=>500} }}">
@endforeach
<label class="field-label" for="labor-nationality">國籍</label>
<select class="field" id="labor-nationality" name="nationality"><option value="">未選擇</option><option value="domestic">本國籍</option><option value="foreign_183">外國籍（在台滿 183 天）</option><option value="foreign_under_183">外國籍（在台未滿 183 天）</option></select>
<label class="field-label" for="labor-payment_method">支領方式</label>
<select class="field" id="labor-payment_method" name="payment_method"><option value="">未選擇</option><option value="bank">銀行轉帳</option><option value="cash">現金</option></select>
<div class="analyst-labor-images">
@foreach(['front'=>'正面','back'=>'反面'] as $side=>$label)
<div><label class="field-label" for="labor-{{ $side }}">身分證圖片{{ $label }}</label>
<input id="labor-{{ $side }}" name="{{ $side }}" type="file" accept="image/jpeg,image/png,.jpg,.jpeg,.png">
<img id="labor-image-{{ $side }}" alt="身分證{{ $label }}" data-url="{{ ($laborListMode ?? false) ? '' : route('ppb.analysts.labor.image',[$analyst,$side]) }}" hidden>
</div>
@endforeach
</div>
<p class="small-note">圖片接受 JPEG、PNG，每面最多 5 MiB；可分次上傳，重新上傳僅取代該面。</p>
</div>
<div class="analyst-labor-actions"><button class="action" id="analystLaborSave" type="submit">儲存</button><button class="link" id="analystLaborClose" type="button">關閉</button></div>
</form></dialog>
<dialog id="analystLaborStatus" class="analyst-labor-dialog" aria-labelledby="analystLaborStatusTitle"><h2 id="analystLaborStatusTitle" class="card-title">操作提示</h2><p>勞報資料已儲存。</p><div class="analyst-labor-actions"><button class="action" id="analystLaborStatusClose" type="button" autofocus>關閉</button></div></dialog>
<script src="{{ asset('assets/ppb/analyst-labor-details.js') }}?v=2-list-entry" defer></script>
