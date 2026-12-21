<!doctype html>
<html lang="zh-Hant"><head>
    @include('ppb.partials.favicon')<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow">
@php $titles=['schedule'=>'班表查詢','upload'=>'短文+推薦上傳','longtext'=>'分析文上傳']; @endphp
<title>{{ $titles[$page] }}</title><link rel="stylesheet" href="{{ asset('assets/ppb/ppb-line-portal.css') }}"></head>
<body class="ppb-liff-{{ $page }}"><div class="page">
<div class="header"><div class="avatar">{{ mb_substr($label,0,2) }}</div><div><div class="user-name">{{ $label }}</div><div class="user-sub">{{ $titles[$page] }}</div></div></div>
@if(session('line_status'))<p role="status">{{ session('line_status') }}</p>@endif
@if($errors->any())<div role="alert">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
@if($page==='schedule')
<div class="section-title">影音班表（含今天起 31 天）</div>
@forelse($videos as $video)<div class="card"><div class="card-top"><span class="card-time">{{ $video['date'] }}　第 {{ $video['week'] }} 週</span><span class="badge badge-video">{{ $video['matchup'] }}</span></div>
<p>主持：{{ $video['host_name'] ?: '—' }}</p><div class="video-persons">@foreach($video['guests'] as $i=>$guest)@if($guest)<div class="video-person-chip"><div class="v-avatar">{{ mb_substr($guest,0,2) }}</div><span class="v-name">{{ $guest }}</span><span class="v-role">來賓 {{ $i+1 }}</span></div>@endif @endforeach</div><p>剪輯師：{{ $video['editor'] ?: '—' }}</p></div>@empty<p class="empty">目前沒有已對應本人身分的影音班表。</p>@endforelse
<div class="section-title">推薦場次</div>
@forelse($picks as $pick)<div class="card"><div class="card-top"><span class="card-time">{{ $pick['recommended_time'] }}</span><span class="badge {{ $pick['is_long']?'badge-long':($pick['is_bonus']?'badge-bonus':'badge-normal') }}">{{ $pick['is_long']?'長文':($pick['is_bonus']?'BONUS':'推薦+短文') }}</span></div>
<div class="matchup">{{ $pick['matchup'] }}@if($pick['is_substitute'])【代班】@endif</div><p class="badge {{ ($pick['recommend_pick']!==''||$pick['is_long'])&&$pick['short_analysis']!==''?'badge-done':'badge-pending' }}">{{ ($pick['recommend_pick']!==''||$pick['is_long'])&&$pick['short_analysis']!==''?'已上傳':'未上傳' }}</p>
@if($pick['recommend_pick']!=='')<p class="pick-label">推薦投注</p><p class="pick-value">{{ $pick['recommend_pick'] }}</p>@endif
@if($pick['short_analysis']!=='')<p class="pick-label">{{ $pick['is_long']?'分析文':'短文' }}</p><p class="pick-value preserve-text">{{ $pick['short_analysis'] }}</p>@endif</div>@empty<p class="empty">目前沒有待上傳場次</p>@endforelse
@else
<form method="post" enctype="multipart/form-data" action="{{ route(($standalone??false)?'ppb.line.longtext.standalone':($page==='longtext'?'ppb.line.longtext':'ppb.line.upload')) }}" id="submission-form" data-viewer="{{ $viewer }}" data-token-url="{{ route('ppb.line.session-token') }}">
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
<option value="{{ $pick['pick_id'] }}" @disabled($pick['locked']) @selected(!$pick['locked']&&(string)request()->query('pick_id')===(string)$pick['pick_id'])>{{ ($pick['locked']?'【上稿已鎖定】':'').$pick['date_label'].' '.$pick['matchup'].($pick['is_bonus']?'【BONUS】':'').($pick['is_substitute']?'【代班】':'').$suffix.'【'.($pick['publication_status']==='published'?'已發布':($pick['publication_status']==='uncertain'?'發布待核對':'待發布')).'】' }}</option>@endforeach</select>
<p id="play-type-text"></p><div class="divider"></div>
@endif
@if($page==='upload')<label class="field-label" for="recommend-pick">推薦投注</label><input type="text" name="recommend_pick" id="recommend-pick" required maxlength="3000" placeholder="例如：推 大分 52.5"><div class="divider"></div>
<div class="textarea-wrap"><label class="field-label" for="analysis-text">推薦短文</label><textarea id="analysis-text" name="short_analysis" required maxlength="60000" placeholder="請輸入推薦短文內容..."></textarea>
@if($page==='upload')<p id="draft-status" aria-live="polite"></p>@endif
<div class="char-count"><span id="char-num">0</span> 字</div></div>
@else
{{-- Old liff_longtext.html:75-83: tab buttons; the text panel is the flex textarea wrap holding the char count. --}}
<input type="hidden" name="mode" id="mode-input" value="text">
<div class="tab-row"><button type="button" class="tab active" id="tab-text">貼上文字</button><button type="button" class="tab" id="tab-file">上傳檔案</button></div>
<div id="panel-text" class="textarea-wrap"><label class="field-label" for="analysis-text">分析文內容</label><textarea id="analysis-text" name="text" maxlength="60000" required placeholder="請貼上分析文內容..."></textarea><div class="char-count"><span id="char-num">0</span> 字</div></div>
<div id="panel-file" hidden><label class="field-label" for="file-input">上傳檔案（docx / odt / txt / pdf）</label><input type="file" name="file" id="file-input" accept=".docx,.odt,.txt,.pdf" disabled><p>最多 5 MiB；轉為純文字呈現；原始檔於私有儲存留存。</p></div>
@endif
</div>
<div class="btn-row"><button type="reset" class="btn btn-cancel">取消</button><button type="submit" class="btn btn-submit" id="submit-button" @disabled(!$standalone && count($picks) && !collect($picks)->contains("editable",true))>確認上傳</button></div>
{{-- Old liff_upload.html:91 / liff_longtext.html:101: the notice text only. --}}
<p class="notice">上傳後將由系統自動發佈，請確認內容無誤</p>
</form>
@if($standalone)
<div id="standalone-result" class="card" role="status" hidden>
    <p id="publication-message"></p>
    <a id="article-link" target="_blank" rel="noopener noreferrer" hidden>開啟官網文章</a>
    <p><a href="{{ route('ppb.line.liff.longtext',['mode'=>'standalone']) }}">撰寫另一篇獨立長文</a></p>
</div>
@endif
<script>
(() => {
const picks={{ Illuminate\Support\Js::from($picks) }};
const form=document.getElementById('submission-form'), select=document.getElementById('game-select'), text=document.getElementById('analysis-text'), rec=document.getElementById('recommend-pick');
const count=()=>document.getElementById('char-num').textContent=Array.from(text.value).length;
text.addEventListener('input',count);
// Retry only an explicit CSRF rejection. Keep the same request ID, file and revision.
async function postWithSession(url, options) {
    const csrf = form.querySelector('input[name="_token"]');
    const send = () => {
        if (options.body instanceof FormData) options.body.set('_token', csrf.value);
        return fetch(url, {...options, method:'POST', redirect:'error',
            headers:{...options.headers, Accept:'application/json', 'X-CSRF-TOKEN':csrf.value}});
    };
    const response = await send();
    if (response.status !== 419) return response;
    const refresh = await fetch(form.dataset.tokenUrl, {cache:'no-store', redirect:'error', headers:{Accept:'application/json'}});
    const session = refresh.ok && await refresh.json().catch(() => null);
    if (!session?.token || !session.viewer || session.viewer !== form.dataset.viewer) {
        throw new Error('登入身分已變更或失效，請保留本頁內容並重新登入原帳號。');
    }
    csrf.value = csrf.defaultValue = session.token;
    const retry = await send();
    if (retry.status === 419) throw new Error('登入狀態已更新，內容仍在本頁，請重新登入後再試。');
    return retry;
}

async function sendManuscript() {
    const button = document.getElementById('submit-button');
    const selected = select?.value;
    const body = new FormData(form);
    form.inert = true;
    button.disabled = true;
    button.textContent = '上傳中...';
    try {
        const response = await postWithSession(form.action, {body});
        const data = await response.json().catch(() => null);
        if (!response.ok || !(data?.code === 200 || data?.id)) {
            throw new Error(({403:'請確認登入身分與上傳權限。',409:'稿件版本已變更，請先備份內容再重新整理。',
                422:'請確認稿件格式、內容及截稿時間。',423:'已曠職，上稿已鎖定。'})[response.status]
                || data?.msg || '無法確認送出結果，請先核對稿件。');
        }
        if (!select) {
            const result = document.getElementById('standalone-result');
            const messages = {
                published:'官網已發布。', submitted:'官網待發布。', pending:'官網待發布。',
                processing:'官網發布處理中。', failed:'官網發布失敗，請聯繫管理員。'
            };
            document.getElementById('publication-message').textContent = '獨立長文已儲存，' +
                (messages[data.status] || '官網發布狀態尚未確認，請勿重複上傳，請聯繫管理員核對。');
            if (data.status === 'published' && typeof data.view === 'string' && /^https:\/\/csdatw\.com\/[^\s]*$/.test(data.view)) {
                const link = document.getElementById('article-link');
                link.href = data.view;
                link.hidden = false;
            }
            form.remove();
            result.hidden = false;
            return true;
        }
        localDrafts.delete(selected);
        if (!localDrafts.size) {
            alert(data.msg);
            location.reload();
            return true;
        }
        // Keep other seats in memory. Only a deliberate submit may claim an open offer.
        const option = Array.from(select.options).find(item => item.value === selected);
        option.disabled = true;
        option.defaultSelected = false;
        option.textContent = option.textContent.replace(/【(待發布|發布待核對|已發布)】$/, '') + '【已送出】';
        const request = form.querySelector('input[name="request_id"]');
        request.value = request.defaultValue = data.next_request_id || crypto.randomUUID();
        select.value = '';
        if (modeInput) { modeInput.value = 'text'; mode(); }
        select.dispatchEvent(new Event('change'));
        form.inert = false;
        button.disabled = false;
        button.textContent = '確認上傳';
        alert(data.msg + ' 其他場次草稿已保留在本頁，請切換場次繼續編輯。');
        return false;
    } catch (error) {
        alert((error instanceof TypeError ? '連線異常，請先確認送出結果。' : error.message) + ' 已保留本頁內容。');
        form.inert = false;
        button.disabled = false;
        button.textContent = '確認上傳';
        return false;
    }
}
const localDrafts=new Map();
select?.addEventListener('change',()=>{const file=document.getElementById('file-input');if(file)file.value='';const server=picks.find(p=>String(p.pick_id)===select.value);const pick={...server,...localDrafts.get(select.value)};text.value=pick?.short_analysis??'';if(rec)rec.value=pick?.recommend_pick??'';document.getElementById('revision-token').value=pick?.revision_token||'';document.getElementById('play-type-text').textContent=pick?.play_type?'推薦玩法：'+pick.play_type+' '+(pick.play_value||''):'';const status=document.getElementById('draft-status');if(status)status.textContent='';count();});
@if($page==='upload')
// D18 / DSH:1265-1303: each assignment has its own 800ms timer; both fields are official saves.
const AUTOSAVE_DEBOUNCE_MS=800, autosaveTimers=new Map(), autosaveQueues=new Map();
const saveDraft=()=>{if(!select?.value)return;const selected=select.value;clearTimeout(autosaveTimers.get(selected));
const payload={pick_id:selected,recommend_pick:rec.value,short_analysis:text.value};
localDrafts.set(selected,payload);
if(picks.find(p=>String(p.pick_id)===selected)?.can_autosave===false){
    document.getElementById('draft-status').textContent='暫存於本頁，請按「確認上傳」完成送出。';
    return;
}
const show=message=>{if(select.value===selected)document.getElementById('draft-status').textContent=message;};
autosaveTimers.set(selected,setTimeout(()=>{show('儲存中...');const previous=autosaveQueues.get(selected)||Promise.resolve();
const job=previous.catch(()=>{}).then(async()=>{try{const response=await postWithSession({{ Illuminate\Support\Js::from(route('ppb.line.upload.autosave')) }},{headers:{'Content-Type':'application/json'},body:JSON.stringify({...payload,revision_token:picks.find(p=>String(p.pick_id)===selected)?.revision_token})});
const result=await response.json().catch(() => ({})) || {};
if ([401,403,419].includes(response.status)) throw new Error('登入已失效或權限不足，請重新登入。');
if(response.status===423){
    const option=Array.from(select.options).find(item=>item.value===selected);
    if(option&&!option.disabled){option.disabled=true;option.textContent='【上稿已鎖定】'+option.textContent;}
    if(select.value===selected){show('已曠職，上稿已鎖定。');select.value='';}
    document.getElementById('submit-button').disabled=!Array.from(select.options).some(item=>item.value&&!item.disabled);
    return false;
}
if(!response.ok || !result.saved || !result.revision_token)throw new Error(result.message||'儲存失敗');
const pick=picks.find(p=>String(p.pick_id)===selected);if(pick){pick.recommend_pick=payload.recommend_pick.trim();pick.short_analysis=payload.short_analysis.trim();pick.draft=null;pick.revision_token=result.revision_token;}
if(select.value===selected)document.getElementById('revision-token').value=result.revision_token;if(localDrafts.get(selected)===payload){localDrafts.delete(selected);show('✓ 已儲存');}return true;
}catch(e){if(e instanceof TypeError && autosaveQueues.get(selected)===job)autosaveQueues.delete(selected);show('✗ '+(e instanceof TypeError?'連線失敗，請稍後再試。':e.message||'儲存失敗'));return false;}});autosaveQueues.set(selected,job);},AUTOSAVE_DEBOUNCE_MS));};
text.addEventListener('input',saveDraft);rec.addEventListener('input',saveDraft);
let submitting=false;
form.addEventListener('submit',async event=>{
    event.preventDefault();
    if(submitting || !select.value)return;
    submitting=true;
    const selected=select.value, button=document.getElementById('submit-button');
    const reset=form.querySelector('button[type="reset"]');
    clearTimeout(autosaveTimers.get(selected));
    select.disabled=reset.disabled=button.disabled=text.readOnly=rec.readOnly=true;
    button.textContent='上傳中...';
    const pending=autosaveQueues.get(selected);
    const saved=!pending || await pending;
    select.disabled=reset.disabled=text.readOnly=rec.readOnly=false;
    if(!saved && autosaveQueues.get(selected)===pending)autosaveQueues.delete(selected);
    if(!saved || select.value!==selected){
        submitting=false;
        button.textContent='確認上傳';
        button.disabled=!Array.from(select.options).some(item=>item.value&&!item.disabled);
        const status=document.getElementById('draft-status');
        status.textContent+=' 尚未送出，請保留內容並確認儲存狀態後再試。';
        return;
    }
    document.getElementById('revision-token').value=picks.find(p=>String(p.pick_id)===selected).revision_token;
    submitting = await sendManuscript();
});
@endif
const modeInput=document.getElementById('mode-input');
const mode=()=>{if(!document.getElementById('panel-file'))return;const fileMode=modeInput?.value==='file';document.getElementById('tab-text').className='tab'+(fileMode?'':' active');document.getElementById('tab-file').className='tab'+(fileMode?' active':'');if(!document.getElementById('panel-file'))return;document.getElementById('panel-file').hidden=!fileMode;document.getElementById('panel-text').hidden=fileMode;text.disabled=fileMode;text.required=!fileMode;const input=document.getElementById('file-input');input.disabled=!fileMode;input.required=fileMode;};
document.getElementById('tab-text')?.addEventListener('click',()=>{modeInput.value='text';mode();});
document.getElementById('tab-file')?.addEventListener('click',()=>{modeInput.value='file';mode();});
mode();
if(select?.value)select.dispatchEvent(new Event('change'));
@if($page==='longtext')
text.addEventListener('input',()=>{
    if(select?.value)localDrafts.set(select.value,{short_analysis:text.value});
});
@endif
form.addEventListener('reset',()=>{
    if(select)localDrafts.delete(select.value);
    @if($page==='upload') clearTimeout(autosaveTimers.get(select.value)); @endif
    // Native reset restores the default selection after the reset event.
    setTimeout(()=>{
        mode();
        if(select)select.dispatchEvent(new Event('change'));
        else count();
    },0);
});
@if($page!=='upload')
form.addEventListener('submit', event => {
    event.preventDefault();
    if (!form.inert) void sendManuscript();
});
@endif
})();
</script>
@endif
</div></body></html>
