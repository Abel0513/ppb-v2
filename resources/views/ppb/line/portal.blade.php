<!doctype html>
<html lang="zh-Hant"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow">
@php $titles=['schedule'=>'班表查詢','upload'=>'短文+推薦上傳','longtext'=>'分析文上傳','stats'=>'個人戰績']; @endphp
<title>{{ $titles[$page] }}</title><link rel="stylesheet" href="{{ asset('assets/ppb/ppb-line-portal.css') }}"></head>
<body><div class="page">
<div class="header"><div class="avatar">{{ mb_substr($label,0,2) }}</div><div><div class="user-name">{{ $label }}</div><div class="user-sub">{{ $titles[$page] }}</div></div></div>
<nav><a href="{{ route('ppb.line.home') }}">功能入口</a></nav>
@if($page==='stats')<form method="get"><label class="field-label" for="month">月份</label><input id="month" name="month" type="month" value="{{ $month }}"><button>查詢</button></form>@endif
@if(session('line_status'))<p role="status">{{ session('line_status') }}</p>@endif
@if($errors->any())<div role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
@if($page==='schedule')
<div class="section-title">本月影音班表（今天至月底）</div>
@forelse($videos as $video)<div class="card"><div class="card-top"><span class="card-time">{{ $video['date'] }}　第 {{ $video['week'] }} 週</span><span class="badge badge-video">{{ $video['matchup'] }}</span></div>
<p>主持：{{ $video['host_name'] ?: '—' }}</p><div class="video-persons">@foreach($video['guests'] as $i=>$guest)@if($guest)<div class="video-person-chip"><div class="v-avatar">{{ mb_substr($guest,0,2) }}</div><span class="v-name">{{ $guest }}</span><span class="v-role">來賓 {{ $i+1 }}</span></div>@endif @endforeach</div><p>剪輯師：{{ $video['editor'] ?: '—' }}</p></div>@empty<p class="empty">目前沒有已對應本人身分的影音班表。</p>@endforelse
<div class="section-title">推薦場次</div>
@forelse($picks as $pick)<div class="card"><div class="card-top"><span class="card-time">{{ $pick['recommended_time'] }}</span><span class="badge {{ $pick['is_long']?'badge-long':($pick['is_bonus']?'badge-bonus':'badge-normal') }}">{{ $pick['is_long']?'長文':($pick['is_bonus']?'BONUS':'推薦+短文') }}</span></div>
<div class="matchup">{{ $pick['matchup'] }}@if($pick['is_substitute'])【代班】@endif</div><p class="badge {{ ($pick['recommend_pick']!==''||$pick['is_long'])&&$pick['short_analysis']!==''?'badge-done':'badge-pending' }}">{{ ($pick['recommend_pick']!==''||$pick['is_long'])&&$pick['short_analysis']!==''?'已上傳':'未上傳' }}</p>
@if($pick['recommend_pick']!=='')<p class="pick-label">推薦投注</p><p class="pick-value">{{ $pick['recommend_pick'] }}</p>@endif
@if($pick['short_analysis']!=='')<p class="pick-label">{{ $pick['is_long']?'分析文':'短文' }}</p><p class="pick-value preserve-text">{{ $pick['short_analysis'] }}</p>@endif</div>@empty<p class="empty">目前沒有待上傳場次</p>@endforelse
@elseif($page==='stats')
<div class="card"><p>僅計 V2 原生及已匯入的本人資料；不連舊庫，歷史缺口不視為完整舊站戰績。</p>
@foreach(['month'=>'當月戰績','bonus'=>'BONUS','recent10'=>'近十場'] as $key=>$title)<h2>{{ $title }}</h2><p>勝 {{ $stats[$key]['wins'] ?? '—' }} ／ 敗 {{ $stats[$key]['losses'] ?? '—' }} ／ 勝率 {{ $stats[$key]['rate']===null?'—':$stats[$key]['rate'].'%' }}</p>@endforeach
<p>連續結果：{{ $stats['streak']['outcome']===1?'勝':($stats['streak']['outcome']===2?'敗':'—') }} {{ $stats['streak']['count'] }}</p></div>
@else
<form method="post" enctype="multipart/form-data" action="{{ route(($standalone??false)?'ppb.line.longtext.standalone':($page==='longtext'?'ppb.line.longtext':'ppb.line.upload')) }}" id="submission-form">
@csrf<input type="hidden" name="request_id" value="{{ (string) Illuminate\Support\Str::uuid() }}"><input type="hidden" name="revision_token" id="revision-token">
@if($page==='longtext')<nav><a href="{{ route('ppb.line.liff.longtext') }}">賽事長文</a> · <a href="{{ route('ppb.line.liff.longtext',['mode'=>'standalone']) }}">不綁賽事</a></nav>@endif
@if($standalone??false)
<div class="card">{{-- ULF dashboard.tpl:1931-1941,2459; LLF:271-277 --}}
<label class="field-label" for="standalone-category">文章分類</label><select id="standalone-category" name="category" required oninvalid="this.setCustomValidity('請選擇文章分類')" onchange="this.setCustomValidity('')"><option value="">— 請選擇分類 —</option><option value="117">長文分析推薦</option><option value="376">FWC世足專區</option></select>
{{-- ULF dashboard.tpl:1943-1955: author picker placeholder. --}}
@if($canChooseAuthor)<label class="field-label" for="standalone-author">指定作者</label><select id="standalone-author" name="author_analyst_id"><option value="">— 請選擇作者 —</option>@foreach($authors as $author)<option value="{{ $author->id }}">{{ $author->display_name?:$author->name }}</option>@endforeach</select>@endif
<div class="divider"></div>
@else
<div class="card"><label class="field-label" for="game-select">選擇場次</label><select id="game-select" name="pick_id" required><option value="">— {{ count($picks)?'請選擇場次':($page==='longtext'?'目前沒有長文場次':'目前沒有可上傳場次') }} —</option>
@php $counts=[];$indices=[];foreach($picks as $p)if(!$p['is_bonus'])$counts[$p['gid']]=($counts[$p['gid']]??0)+1; @endphp
@foreach($picks as $pick)@php $suffix='';if(!$pick['is_bonus']&&($counts[$pick['gid']]??0)>1){$indices[$pick['gid']]=($indices[$pick['gid']]??0)+1;$suffix=['','(一)','(二)','(三)'][$indices[$pick['gid']]]??'('.$indices[$pick['gid']].')';} @endphp
<option value="{{ $pick['pick_id'] }}">{{ $pick['date_label'].' '.$pick['matchup'].($pick['is_bonus']?'【BONUS】':'').($pick['is_substitute']?'【代班】':'').$suffix.'【'.($pick['publication_status']==='published'?'已發布':($pick['publication_status']==='uncertain'?'發布待核對':'待發布')).'】' }}</option>@endforeach</select>
<p id="play-type-text"></p><div class="divider"></div>
@endif
@if($page==='upload')<label class="field-label" for="recommend-pick">推薦投注</label><input type="text" name="recommend_pick" id="recommend-pick" required maxlength="3000" placeholder="例如：推 大分 52.5"><div class="divider"></div>
<label class="field-label" for="analysis-text">推薦短文</label><textarea id="analysis-text" name="short_analysis" required maxlength="60000" placeholder="請輸入推薦短文內容..."></textarea>
@else
<div class="tab-row"><label class="tab"><input type="radio" name="mode" value="text" checked>貼上文字</label><label class="tab"><input type="radio" name="mode" value="file">上傳檔案</label></div>
<div id="panel-text"><label class="field-label" for="analysis-text">分析文內容</label><textarea id="analysis-text" name="text" maxlength="60000" required placeholder="請貼上分析文內容..."></textarea></div>
<div id="panel-file" hidden><label class="field-label" for="file-input">上傳檔案（docx / odt / txt / pdf）</label><input type="file" name="file" id="file-input" accept=".docx,.odt,.txt,.pdf" disabled><p>最多 5 MiB；轉為純文字呈現；原始檔於私有儲存留存。</p></div>
@endif
@if($page==='upload')<p id="draft-status" aria-live="polite"></p>@endif
<div class="char-count"><span id="char-num">0</span> 字</div></div>
<div class="btn-row"><button type="reset" class="btn btn-cancel">取消</button><button type="submit" class="btn btn-submit" id="submit-button">確認上傳</button></div>
<p class="notice">{{ ($standalone??false)?'獨立長文不綁賽事。':($page==='upload'?'可上傳推薦時間前 24 小時至推薦時間後 1 小時的本人或開放代班場次；期限內可覆寫重送。':'本人長文可上傳至推薦時間後 1 小時，未來場次無上限；期限內可覆寫重送。') }} GPT／WP 開關關閉時只存 V2，標示待發布。</p>
</form>
<script>
(() => {
const picks={{ Illuminate\Support\Js::from($picks) }};
const form=document.getElementById('submission-form'), select=document.getElementById('game-select'), text=document.getElementById('analysis-text'), rec=document.getElementById('recommend-pick');
const count=()=>document.getElementById('char-num').textContent=Array.from(text.value).length;
text.addEventListener('input',count);
let seq=0, draftTimer=null, draftEpoch=0;
select?.addEventListener('change',()=>{clearTimeout(draftTimer);draftEpoch++;const pick=picks.find(p=>String(p.pick_id)===select.value);text.value=pick?.draft?.short_analysis??pick?.short_analysis??'';if(rec)rec.value=pick?.draft?.recommend_pick??pick?.recommend_pick??'';seq=Math.max(seq,pick?.draft?.seq??0);document.getElementById('revision-token').value=pick?.revision_token||'';document.getElementById('play-type-text').textContent=pick?.play_type?'推薦玩法：'+pick.play_type+' '+(pick.play_value||''):'';const status=document.getElementById('draft-status');if(status)status.textContent=pick?.draft?.stale?'草稿來自舊版本':'';count();});
@if($page==='upload')
// D18 / DSH:1265-1303: each assignment has its own 800ms timer; both fields are official saves.
const AUTOSAVE_DEBOUNCE_MS=800, autosaveTimers=new Map(), autosaveQueues=new Map();
const saveDraft=()=>{if(!select?.value)return;const selected=select.value;clearTimeout(autosaveTimers.get(selected));
const payload={pick_id:selected,recommend_pick:rec.value,short_analysis:text.value};
const show=message=>{if(select.value===selected)document.getElementById('draft-status').textContent=message;};
autosaveTimers.set(selected,setTimeout(()=>{show('儲存中...');const previous=autosaveQueues.get(selected)||Promise.resolve();
const job=previous.catch(()=>{}).then(async()=>{try{const response=await fetch({{ Illuminate\Support\Js::from(route('ppb.line.upload.autosave')) }},{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':form.querySelector('input[name="_token"]').value},body:JSON.stringify(payload)});
const result=await response.json();if(!response.ok)throw new Error(result.message||'儲存失敗');
const pick=picks.find(p=>String(p.pick_id)===selected);if(pick){pick.recommend_pick=payload.recommend_pick.trim();pick.short_analysis=payload.short_analysis.trim();pick.draft=null;pick.revision_token=result.revision_token;}
if(select.value===selected)document.getElementById('revision-token').value=result.revision_token;show('✓ 已儲存');
}catch(e){show('✗ '+(e.message||'儲存失敗'));}});autosaveQueues.set(selected,job);},AUTOSAVE_DEBOUNCE_MS));};
text.addEventListener('input',saveDraft);rec.addEventListener('input',saveDraft);
@endif
const mode=()=>{const fileMode=form.querySelector('input[name="mode"]:checked')?.value==='file';if(!document.getElementById('panel-file'))return;document.getElementById('panel-file').hidden=!fileMode;document.getElementById('panel-text').hidden=fileMode;text.disabled=fileMode;text.required=!fileMode;const input=document.getElementById('file-input');input.disabled=!fileMode;input.required=fileMode;};
form.querySelectorAll('input[name="mode"]').forEach(e=>e.addEventListener('change',mode));
form.addEventListener('reset',()=>{clearTimeout(draftTimer);@if($page==='upload') clearTimeout(autosaveTimers.get(select.value)); @endif draftEpoch++;setTimeout(()=>{mode();count();document.getElementById('revision-token').value='';const play=document.getElementById('play-type-text');if(play)play.textContent='';},0);});
form.addEventListener('submit',()=>{clearTimeout(draftTimer);@if($page==='upload') clearTimeout(autosaveTimers.get(select.value)); @endif draftEpoch++;const button=document.getElementById('submit-button');button.disabled=true;button.textContent='上傳中...';});
})();
</script>
@endif
</div></body></html>
