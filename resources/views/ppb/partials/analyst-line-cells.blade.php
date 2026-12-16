<td>{{ $a['line_name'] }}</td><td>{{ $a['count']?$a['masked_id']:'—' }}</td><td>{{ $a['count']>1?'異常：重複':($a['count']===1?(config('ppb_line.mode')==='production'?'已綁定（正式）':'已綁定（測試）'):'未綁定') }}<p class="small-note">正式 line_id：{{ $a['formal']?'有':'無' }}</p></td><td>
@if($a['count']>=1)
<form method="post" action="{{ route('ppb.line-analysts.unbind',$a['id']) }}" onsubmit="return confirm('確定解除此分析師的 LINE 綁定？原 LINE 將回到待綁定清單，歷史紀錄會保留。')">@csrf<input type="hidden" name="revision_token" value="{{ $a['revision'] }}"><input type="hidden" name="confirm" value="1"><button class="action" @disabled($unbindBlocked)>解除綁定</button></form>
@if($a['status']==='active'&&$linePending['contacts'])
<form method="post" action="{{ route('ppb.line-analysts.swap',$a['id']) }}" onsubmit="return confirm('確定換綁？原 LINE 將回到待綁定清單，歷史紀錄會保留。')">@csrf<input type="hidden" name="revision_token" value="{{ $a['revision'] }}"><input type="hidden" name="confirm" value="1"><label>待綁定 LINE<select class="field" name="contact_id" required onchange="this.form.contact_revision.value=this.selectedOptions[0].dataset.version||''"><option value="">請選擇</option>@foreach($linePending['contacts'] as $c)@if($c['version']&&!$c['bound'])<option value="{{ $c['id'] }}" data-version="{{ $c['version'] }}">{{ $c['name']?:'名稱未取得' }} {{ $c['masked_id'] }}</option>@endif @endforeach</select></label><input type="hidden" name="contact_revision" value=""><label>正式姓名（暫用名必填）<input class="field" name="formal_name" maxlength="100"></label><button class="action" @disabled($blocked)>換綁</button></form>
@endif
@endif
</td>
