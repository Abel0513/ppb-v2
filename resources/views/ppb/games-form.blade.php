{{-- PPB B1 2026-11-04 | CSDA U2 shell, old scheduling fields retained. --}}
@extends('ppb.layout')
@section('title',$game ? '編輯賽事' : '建立賽事')
{{-- The schedule dialog uses the same form and validation as the full page. --}}
@if(request()->query('modal')==='1')
@push('styles')
<style>
  html,body{background:#fff!important;margin:0!important;min-height:0!important}
  .admin-sidebar,.admin-sidebar-reopen-button,.admin-sidebar-overlay,.admin-topbar,.admin-topbar-spacer{display:none!important}
  .admin-layout{display:block!important;min-height:0!important;background:#fff!important}
  .admin-main{display:block!important;width:100%!important;margin:0!important;max-width:none!important;min-width:0!important}
  .admin-content{padding:0!important;margin:0!important;background:#fff!important;min-height:0!important}
  .admin-content-inner{max-width:none!important;padding:15px 18px 25px!important;margin:0!important}
  .admin-content-inner > .eyebrow,.admin-content-inner > .heading,.admin-content-inner > .sub{display:none!important}
  .admin-content-inner > .card.form-panel{max-width:none!important;margin:0!important;border:0!important;box-shadow:none!important;padding:0!important}
  .ppb-sched-grid{grid-template-columns:1fr!important}
  .ppb-fieldset{margin:10px 0 20px!important}
  .admin-profile-dropdown{display:none!important}
  @media(max-width:640px){.admin-content-inner{padding:12px 14px 22px!important}}
</style>
@endpush
@endif

@section('body')
@php
 $isEdit = (bool)$game;
 // PPB UI6: insertion only from an explicit same-origin gap link; the service
 // still validates the anchor and every possibly affected G/E number.
 $fromInvalidSubmit = $errors->any() && in_array(old('position'), ['before','after'], true);
 $insertAnchor = (string) request()->query('anchor_id', $fromInvalidSubmit ? old('anchor_id', '') : '');
 $insertMonth = (string) request()->query('insert_month', $fromInvalidSubmit ? old('insert_month', '') : '');
 $insertType = (string) request()->query('game_type', $fromInvalidSubmit ? old('game_type', '1') : '1');
 $insertPosition = (string) request()->query('position', $fromInvalidSubmit ? old('position', '') : '');
 $isInsert = !$isEdit && ((request()->query('modal') === '1' && in_array($insertPosition, ['before','after'], true)) || $fromInvalidSubmit)
     && preg_match('/^[1-9][0-9]*$/D', $insertAnchor) === 1
     && preg_match('/^20[0-9]{2}-(0[1-9]|1[0-2])$/D', $insertMonth) === 1
     && in_array($insertType, ['1','2'], true);
 $requestedInsertDate = (string) request()->query('match_date', '');
 $insertDate = $isInsert && preg_match('/^20[0-9]{2}-(0[1-9]|1[0-2])-([0-3][0-9])$/D', $requestedInsertDate) === 1
     && substr($requestedInsertDate, 0, 7) === $insertMonth
     && checkdate((int)substr($requestedInsertDate, 5, 2), (int)substr($requestedInsertDate, 8, 2), (int)substr($requestedInsertDate, 0, 4))
         ? $requestedInsertDate : now('Asia/Taipei')->format('Y-m-d');
 // Follow-up 2026-12-16: ordinary add opens with an empty 賽事日期 like the old dialog.
 // 「＋ 在此插入」 and explicit ?match_date= links keep the date they pass, because an insert must stay in the anchor's month.
 $requestedAddDate = (string) request()->query('match_date', '');
 $addDate = preg_match('/^20[0-9]{2}-(0[1-9]|1[0-2])-([0-3][0-9])$/D', $requestedAddDate) === 1
     && checkdate((int)substr($requestedAddDate, 5, 2), (int)substr($requestedAddDate, 8, 2), (int)substr($requestedAddDate, 0, 4)) ? $requestedAddDate : '';
 $dateValue = old('match_date',$game?->recommended_at?->timezone('Asia/Taipei')->format('Y-m-d') ?? ($isInsert ? $insertDate : $addDate));
 $timeValue = old('match_time',$game?->recommended_at?->timezone('Asia/Taipei')->format('H:i') ?? '');
 $isManual = old('matchup_mode',$game?->matchup_mode ?? 'manual') === 'manual';
 $playType = (string)old('play_type',$game?->play_type ?? '');
 $playValue = old('play_value', in_array($game?->play_type,[1,2,3],true)?$game?->play_value:'');
 $special = old('special_play',$game?->play_type===4?$game?->play_value:'');
 $manualPlay = old('manual_play',$game?->play_type===5?$game?->play_value:'');
@endphp
<div class="admin-layout">@include('ppb.partials.sidebar')
<div class="admin-main">@include('ppb.partials.topbar')<main class="admin-content"><div class="admin-content-inner">
<h1 class="heading">{{ $isEdit ? '編輯賽事 '.$game->display_code : '建立賽事' }}</h1>
<p class="sub">5 位短文、1 位 BONUS 與核稿人為必填；本場有長文時也要選長文人員。</p>
<div class="card form-panel" style="width:100%;max-width:{{ $isEdit ? 1080 : 1000 }}px">
@if($errors->any())<div class="error" style="margin-bottom:16px"><strong>請修正以下資料：</strong><ul style="margin:5px 0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
@php
  $wpHeld = $game && ($game->hasVerifiedWp() || $game->hasUnresolvedWp());
  $canFillLottery = $game && !$game->hasUnresolvedWp() && (app(\App\Services\Ppb\Line\LongNumberSync::class)->hasPublication($game) || app(\App\Services\Ppb\Line\LineOperations::class)->canFillLotteryNumber($game) || (config('ppb_line.long_number_swap_enabled') && app(\App\Services\Ppb\Line\LongNumberSwap::class)->canClear($game)));
  // ADM:1365-1485: only unresolved WP blocks metadata; #177 still guards lottery_no.
  $metadataHeld = $game && $game->hasUnresolvedWp();
  $holdSlots = $metadataHeld;
@endphp
<form method="post" action="{{ $isEdit ? route('ppb.games.update',[$game,'modal'=>request()->query('modal')==='1' ? '1' : null]) : route('ppb.games.store') }}" id="ppbScheduleForm">@csrf @if($isEdit)@method('PUT')@endif
@if($isEdit)
@php
 $editRevision = old('revision_token', \App\Services\Ppb\ScheduleVersion::game($game));
 // A validation retry must retain the original baseline, including its absence on pre-rollout forms.
 // Never sign current values beside old input/revision: that would authorize stale fields as new edits.
 $editBaseline = session()->hasOldInput() ? old('edit_baseline')
     : app(\App\Services\Ppb\GameEditRevision::class)->token($game, $editRevision, $selected, $slotContent);
@endphp
<input type="hidden" name="revision_token" value="{{ $editRevision }}">
@if(is_string($editBaseline) && $editBaseline !== '')
<input type="hidden" name="edit_baseline" value="{{ $editBaseline }}">
@endif
@endif
<div class="ppb-sched-grid ppb-old-fields">
@if($isEdit)
    @php
      $lotteryNumber = $game?->lotteryNumber();
      $lotteryValue = $wpHeld ? $lotteryNumber : old('lottery_no', $lotteryNumber);
    @endphp
    <label class="field-label">台彩賽事編號<input class="field" name="lottery_no"  maxlength="255" value="{{ $lotteryValue }}" @readonly($wpHeld && !$canFillLottery)></label>
    @if($wpHeld)<label class="field-label">賽事編號<input class="field" value="{{ $game->display_code }}" readonly></label>@endif
{{-- Follow-up 2026-12-16: the owner approved same-month date moves from the edit screen; keep 賽事日期 right after 台彩賽事編號. --}}
<label class="field-label">賽事日期 <input class="field" type="date" name="match_date" id="matchDate" value="{{ $dateValue }}" @readonly($metadataHeld) required></label>
{{-- Preserve the type and actual kickoff independently of the recommendation slot. --}}
<input type="hidden" name="game_type" value="{{ old('game_type', $game->game_type) }}">
@unless($metadataHeld)<input type="hidden" name="starts_local" value="{{ old('starts_local',$game?->starts_at?->timezone('Asia/Taipei')->format('Y-m-d\TH:i')) }}">@endunless
@else
<label class="field-label">賽事類型
@if($isInsert)<input type="hidden" name="game_type" value="{{ $insertType }}">@endif
<select class="field" name="game_type" id="gameType" @disabled($isEdit || $isInsert)><option value="1" @selected((string)old('game_type',$game?->game_type ?? ($isInsert ? $insertType : '1'))==='1')>日常賽事</option><option value="2" @selected((string)old('game_type',$game?->game_type ?? ($isInsert ? $insertType : '1'))==='2')>額外加場</option></select></label>
<label class="field-label">賽事日期 <input class="field" type="date" name="match_date" id="matchDate" value="{{ $dateValue }}" @unless($isEdit) min="{{ now('Asia/Taipei')->toDateString() }}" @endunless @readonly($metadataHeld) required></label>
@endif
<label class="field-label">推薦時段 @if($metadataHeld)<input type="hidden" name="match_time" value="{{ $timeValue }}">@endif<select class="field" name="match_time" @disabled($metadataHeld) required><option value="">請選擇時段</option><option value="11:00" @selected($timeValue==='11:00')>11點</option><option value="16:00" @selected($timeValue==='16:00')>16點</option></select></label>
@if(!$isEdit)
<label class="field-label">核稿人員<select class="field" name="reviewer_analyst_id" @disabled($metadataHeld) required><option value="">請選擇核稿人員</option>@foreach($reviewers as $reviewer)<option data-analyst-label="{{ $reviewer->display_name ?: $reviewer->name }}" data-absence-style="reviewer" value="{{ $reviewer->id }}" @selected((string)old('reviewer_analyst_id',$game?->reviewer_analyst_id)===(string)$reviewer->id)>{{ $reviewer->display_name ?: $reviewer->name }}{{ isset($absences[$reviewer->id]) ? ' ( 當月曠職 '.$absences[$reviewer->id].' 場 )' : '' }}</option>@endforeach</select></label>
{{-- PPB UI6: ordinary add is append. A gap entry carries an explicit anchor;
     this is only a UI handoff to the existing, guarded ScheduleManager::create. --}}
<input type="hidden" name="position" value="{{ $isInsert ? $insertPosition : 'append' }}">
@if($isInsert)
<input type="hidden" name="anchor_id" value="{{ $insertAnchor }}">
<input type="hidden" name="insert_month" value="{{ $insertMonth }}">
<div class="ppb-insert-context" role="status">這場賽事將插入 {{ $insertMonth }} 的 {{ $insertType === '1' ? 'G' : 'E' }} 編號序列（參考賽事{{ $insertPosition === 'before' ? '之前' : '之後' }}）。伺服器仍會於提交時重新檢查 WP、投稿與編號衝突。</div>
@endif
@endif
{{-- M1/M2: old dialogs have no numbered section headings. --}}
{{-- PPB FX1 | 舊版操作：先選運動，或選手動填寫；既有 V2 後端欄位不變 --}}
@php
  $fixtureSportValue = $isManual ? 'manual' : (string)($fixtures->firstWhere('id',old('fixture_id',$game?->fixture_id))?->sport ?? '');
  $sportChoice = old('sport_choice', $game ? $fixtureSportValue : '');
@endphp
@if($metadataHeld)
<label class="field-label">對戰組合<input class="field" value="{{ $game->matchup_text }}" readonly></label>
@else
<div class="ppb-sched-grid{{ $isEdit ? ' ppb-edit-sport' : '' }}">
  <label class="field-label">對戰組合
    <select class="field" name="sport_choice" id="fixtureSport" required>
      <option value="">請選擇運動類型</option>
      <option value="manual" @selected($sportChoice==='manual')>手動填寫</option>
      @foreach($fixtures->pluck('sport')->unique() as $sport)
        <option value="{{ $sport }}" @selected($sportChoice===(string)$sport)>{{ $sport }}</option>
      @endforeach
    </select>
  </label>
</div>
<input type="hidden" name="matchup_mode" id="matchMode" value="{{ $sportChoice==='manual'?'manual':'fixture' }}">
<div id="fixtureSection" class="ppb-sched-grid">
  <label class="field-label">對戰組合
    <input type="hidden" name="fixture_stamp" id="fixtureStamp" value="">
    <select class="field" name="fixture_id" id="fixtureSelect">
      <option value="">請選擇對戰組合</option>
      @foreach($fixtures as $fixture)
        <option value="{{ $fixture->id }}" data-sport="{{ $fixture->sport }}" data-stamp="{{ \App\Services\Ppb\Schedule\FixtureIdentity::stamp($fixture) }}" @selected((string)old('fixture_id',$game?->fixture_id)===(string)$fixture->id)>{{ \App\Services\Ppb\Schedule\FixtureLabel::format($fixture) }}</option>
      @endforeach
    </select>
  </label>
</div>
<p class="small-note" id="fixtureEmpty" hidden>所選日期附近沒有賽程，可使用「手動填寫」。</p><p class="error" id="fixtureError" hidden>無法更新賽程與出勤資料。</p>
<div id="manualSection" class="ppb-sched-grid">
<label class="field-label">聯賽<input class="field" type="text" name="manual_league" maxlength="50" value="{{ old('manual_league',$isManual?$game?->league:'') }}" placeholder="例如：美國職籃"></label>
<label class="field-label">對戰組合<input class="field" type="text" name="manual_matchup" maxlength="255" value="{{ old('manual_matchup',$isManual && $game ? (($game->away_team==='—'?'':$game->away_team).'@'.($game->home_team==='—'?'':$game->home_team)) : '') }}" placeholder="例如：湖人@勇士"></label>
</div>
@endif
@if($isEdit)
<label class="field-label">核稿人員<select class="field" name="reviewer_analyst_id" @disabled($metadataHeld) required><option value="">請選擇核稿人員</option>@foreach($reviewers as $reviewer)<option data-analyst-label="{{ $reviewer->display_name ?: $reviewer->name }}" data-absence-style="reviewer" value="{{ $reviewer->id }}" @selected((string)old('reviewer_analyst_id',$game?->reviewer_analyst_id)===(string)$reviewer->id)>{{ $reviewer->display_name ?: $reviewer->name }}{{ isset($absences[$reviewer->id]) ? ' ( 當月曠職 '.$absences[$reviewer->id].' 場 )' : '' }}</option>@endforeach</select></label>
@endif
<div class="ppb-sched-grid ppb-play-grid">
<label class="field-label">玩法類型<select class="field" id="playType" name="play_type" required><option value="">請選擇玩法類型</option>@foreach([5=>'手動填寫',1=>'讓分',2=>'不讓分',3=>'大小分',4=>'特殊玩法'] as $id=>$label)<option value="{{ $id }}" @selected($playType===(string)$id)>{{ $label }}</option>@endforeach</select></label>
<label class="field-label ppb-play" data-play="1,3"><span id="playValueLabel">讓分比數</span><input class="field" name="play_value" maxlength="160" value="{{ $playValue }}" placeholder="例如 +1.5 / 215.5"></label>
<label class="field-label ppb-play" data-play="1,2,3">盤口類型<select class="field" name="market_type"><option value="">請選擇盤口類型</option><option value="1" @selected((string)old('market_type',$game?->market_type)==='1')>兩路盤</option><option value="2" @selected((string)old('market_type',$game?->market_type)==='2')>三路盤</option></select></label>
<label class="field-label ppb-play" data-play="4">賽事玩法<input class="field" name="special_play" maxlength="160" value="{{ $special }}" placeholder="例如角球數、第一節勝負"></label>
<label class="field-label ppb-play" data-play="5">手動填寫玩法<input class="field" name="manual_play" maxlength="160" value="{{ $manualPlay }}" placeholder="例如看盤決定"></label>
</div>
<div class="ppb-sched-grid">
@for($n=1;$n<=5;$n++)
@if($isEdit)<div class="ppb-analyst-slot">@endif
<div class="writer-choice" data-assigned="{{ $selected['short'][$n] ?? '' }}">
@include('ppb.partials.writer-group', ['slotLabel'=>'短文分析師'.$n])
<label class="field-label">短文-分析師{{ $n }}
@if(isset($lockedSlots[$n]))<input type="hidden" name="short[{{ $n }}]" value="{{ $lockedSlots[$n] }}">@endif
<select class="field" name="short[{{ $n }}]" data-short-slot data-current="{{ $selected['short'][$n] ?? '' }}" @disabled($holdSlots || isset($lockedSlots[$n])) @if(isset($lockedSlots[$n])) title="代班進行中，無法修改" @endif required><option value="">請選擇分析師</option>
@include('ppb.partials.writer-options', [
    'assignedId' => $selected['short'][$n] ?? null,
    'selectedId' => $lockedSlots[$n] ?? old('short.'.$n,$selected['short'][$n]??'')
])
</select></label>
</div>
@if($isEdit)
{{-- D19 / shift_edit_modal.tpl:8,539; ADM:1521-1546,1377-1378: raw prefilled text travels with the same form. --}}
@php $slotText=$slotContent['pick:'.$n]??[]; @endphp
<label class="field-label">推薦內容<input class="field" name="recommend_pick{{ $n }}" maxlength="3000" value="{{ old('recommend_pick'.$n,$slotText['recommend']??'') }}" @disabled($holdSlots)></label>
<label class="field-label">分析內容<textarea class="field" name="short_analysis{{ $n }}" maxlength="60000" @disabled($holdSlots)>{{ "\n".(string)old('short_analysis'.$n,$slotText['analysis']??'') }}</textarea></label>
</div>
@endif
@endfor
@if($isEdit)<div class="ppb-analyst-slot">@endif
<div class="writer-choice" data-assigned="{{ $selected['bonus'] ?? '' }}">
@include('ppb.partials.writer-group', ['slotLabel'=>'BONUS 分析師'])
<label class="field-label">BONUS-分析師
@if(isset($lockedSlots['bonus']))<input type="hidden" name="bonus_id" value="{{ $lockedSlots['bonus'] }}">@endif
<select class="field" name="bonus_id" @disabled($holdSlots || isset($lockedSlots['bonus'])) @if(isset($lockedSlots['bonus'])) title="代班進行中，無法修改" @endif required><option value="">請選擇分析師</option>
@include('ppb.partials.writer-options', [
    'assignedId' => $selected['bonus'] ?? null,
    'selectedId' => $lockedSlots['bonus'] ?? old('bonus_id',$selected['bonus']??'')
])
</select></label>
</div>
@if($isEdit)
@php $bonusText=$slotContent['bonus:1']??[]; @endphp
<label class="field-label">推薦內容<input class="field" name="recommend_pickb" maxlength="3000" value="{{ old('recommend_pickb',$bonusText['recommend']??'') }}" @disabled($holdSlots)></label>
<label class="field-label">分析內容<textarea class="field" name="short_analysisb" maxlength="60000" @disabled($holdSlots)>{{ "\n".(string)old('short_analysisb',$bonusText['analysis']??'') }}</textarea></label>
</div>
@endif
</div>
@unless($metadataHeld)<input type="hidden" name="has_long_article_present" value="1">@endunless
<label class="field-label" style="display:flex;flex-direction:row;justify-content:flex-start;gap:8px;align-items:center;margin-top:18px"><input type="checkbox" name="has_long_article" id="hasLong" @disabled($metadataHeld) value="1" @checked((bool)old('has_long_article',$game?->has_long_article ?? false))> 有長文</label>
<div class="writer-choice" id="longField" data-assigned="{{ $selected['long'] ?? '' }}">
@include('ppb.partials.writer-group', ['slotLabel'=>'長文分析師'])
<label class="field-label">長文-分析師<select class="field" name="long_id" @disabled($holdSlots || ($wpHeld && isset($selected['long']) && !config('ppb_line.wp_delete_enabled'))) @required((bool)old('has_long_article',$game?->has_long_article ?? false))><option value="">請選擇分析師</option>
@include('ppb.partials.writer-options', [
    'assignedId' => $selected['long'] ?? null,
    'selectedId' => old('long_id',$selected['long']??'')
])
</select></label>
</div>

<div class="toolbar" style="margin-top:24px"><button class="action" type="submit" @unless($isEdit) data-create-game @endunless>{{ $isEdit?'確定修改':'確定新增' }}</button><a class="link" data-close-schedule-form href="{{ $isEdit?route('ppb.games.show',$game):route('ppb.games.index') }}">取消</a></div>
</form>
</div></div></main></div></div>
<style>
.writer-choice:not([hidden]){display:grid;grid-template-columns:minmax(0,1fr);gap:10px;min-width:0}
.writer-choice:has([data-writer-group]):not([hidden]){grid-template-columns:minmax(90px,1fr) minmax(0,2fr)}
.writer-choice .field-label,.writer-choice .field{min-width:0;width:100%}
.ppb-sched-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px 18px;margin-bottom:16px}.ppb-sched-grid .field-label{min-width:0}.ppb-sched-grid .field{width:100%}.ppb-fieldset{border:1px solid #dce3ed;border-radius:12px;margin:12px 0 24px;padding:16px}.ppb-fieldset legend{padding:0 8px;font-weight:700}.ppb-hr{border:0;border-top:1px solid #e6ebf2;margin:26px 0 20px}.ppb-insert-context{font-size:12px;padding:8px 10px;margin:8px 0 15px;color:#48576c;background:#f6f8fc;border-left:2px solid #7183ab;border-radius:4px}[hidden]{display:none!important}@media(max-width:680px){.ppb-sched-grid{grid-template-columns:1fr}}</style>
<script>
(function(){
const q=(s)=>document.querySelector(s);
const writerTags = @json($writerTags ?? []);
const analystOptions = Array.from(document.querySelectorAll('[data-analyst-label]'));
for (const group of document.querySelectorAll('[data-writer-group]')) {
    const pair = group.closest('.writer-choice');
    const select = pair.querySelector('select[name]');
    const options = Array.from(select.options);
    group.disabled = select.disabled;
    group.addEventListener('change', () => {
        const previous = select.value;
        const matches = options.filter(option => !option.value || !group.value ||
            option.value === pair.dataset.assigned ||
            (writerTags[option.value] || []).some(id => String(id) === group.value));
        select.replaceChildren(...matches);
        select.value = matches.some(option => option.value === previous) ? previous : pair.dataset.assigned;
    });
}
const mode=q('#matchMode'),sport=q('#fixtureSport'),fixture=q('#fixtureSelect');
function fixtureFilter(){if(!fixture||!sport)return;Array.from(fixture.options).forEach((o,i)=>{if(i===0)return;o.hidden=!!sport.value&&o.dataset.sport!==sport.value});const selected=fixture.selectedOptions[0];if(selected&&selected.hidden)fixture.value='';}
function matchupMode(){if(!mode||!sport)return;const manual=sport.value==='manual';mode.value=manual?'manual':'fixture';q('#manualSection').hidden=!manual;q('#fixtureSection').hidden=manual||!sport.value;if(fixture)fixture.required=!manual&&!!sport.value;}
function playMode(){const value=q('#playType')?.value||'';const vl=q('#playValueLabel');if(vl)vl.textContent=value==='3'?'大小分基準':'讓分比數';document.querySelectorAll('.ppb-play').forEach(x=>x.hidden=!x.dataset.play.split(',').includes(value));}
function longMode(){const x=q('#longField');if(x)x.hidden=!q('#hasLong').checked;const l=q('[name=long_id]');if(l)l.required=!!q('#hasLong')?.checked;}
if(sport)sport.addEventListener('change',()=>{fixtureFilter();matchupMode()});if(q('#playType'))q('#playType').addEventListener('change',playMode);
if(q('#hasLong'))q('#hasLong').addEventListener('change',longMode);

if(fixture?.selectedOptions[0]?.dataset.sport && sport?.value!=='manual')sport.value=fixture.selectedOptions[0].dataset.sport;
fixtureFilter();matchupMode();playMode();longMode();
let optionsRequest;
if (fixture) q('#matchDate').addEventListener('change', async (event) => {
  refreshFixtureStamp();
  optionsRequest?.abort();
  if (!event.target.value) return;
  const controller = new AbortController();
  optionsRequest = controller;
  const url = new URL(@json(route('ppb.games.form-options', [], false)), location.origin);
  url.searchParams.set('date', event.target.value);
  const selected = fixture.value;
  if (selected) url.searchParams.set('fixture_id', selected);
  q('#fixtureError').hidden = true;
  try {
    const response = await fetch(url, {signal: controller.signal, headers: {Accept: 'application/json'}});
    if (!response.ok) throw new Error();
    const data = await response.json();
    if (controller.signal.aborted) return;
    const previousSport = sport.value;
    sport.length = 2;
    fixture.length = 1;
    for (const name of new Set(data.fixtures.map(item => item.sport))) sport.add(new Option(name, name));
    for (const item of data.fixtures) {
      const option = new Option(item.label, item.id);
      option.dataset.sport = item.sport;
      option.dataset.stamp = item.stamp;
      fixture.add(option);
    }
    sport.value = [...sport.options].some(option => option.value === previousSport) ? previousSport : '';
    fixture.value = selected;
    q('#fixtureEmpty').hidden = data.fixtures.length > 0;
    for (const option of analystOptions) {
      const count = data.absences[option.value];
      // ADM:45-47 analysts '( 當月曠職N場 )'; ADM:61-63 reviewers '( 當月曠職 N 場 )'.
      option.textContent = option.dataset.analystLabel + (count ? (option.dataset.absenceStyle === 'reviewer' ? ` ( 當月曠職 ${count} 場 )` : ` ( 當月曠職${count}場 )`) : '');
    }
    fixtureFilter();
    matchupMode();
    refreshFixtureStamp();
  } catch {
    if (!controller.signal.aborted) q('#fixtureError').hidden = false;
  }
});
function refreshFixtureStamp(){if(q('#fixtureStamp'))q('#fixtureStamp').value=fixture?.selectedOptions[0]?.dataset.stamp||'';}
fixture?.addEventListener('change',refreshFixtureStamp);refreshFixtureStamp();
const form = q('#ppbScheduleForm');
const addButton = form.querySelector('[data-create-game]');
if (addButton) window.addEventListener('pageshow', () => {
  addButton.disabled = false;
  addButton.textContent = '確定新增';
});
form.addEventListener('submit',function(e){
 if (addButton?.disabled) { e.preventDefault(); return; }
 refreshFixtureStamp();
 const shorts=Array.from(document.querySelectorAll('[data-short-slot]'));
 if(shorts.some(s=>s.value && s.value!==s.dataset.current && shorts.some(t=>t!==s && t.value===s.value))){e.preventDefault();alert('短文五個位置不可指派同一位分析師。');return;}
 const insertMonth=@json($isInsert ? $insertMonth : '');
 const insertType=@json($isInsert ? $insertType : '');
 if(insertMonth && (q('#matchDate')?.value||'').slice(0,7)!==insertMonth){
   e.preventDefault();alert('插入賽事的推薦日期必須與參考賽事同月份。');return;
 }
 if(insertType && q('#gameType')?.value!==insertType){
   e.preventDefault();alert('插入賽事的 G／E 類型必須與參考賽事相同。');return;
 }
 if (addButton && !e.defaultPrevented) {
   addButton.disabled = true;
   addButton.textContent = '新增中…';
 }
});
})();
</script>
<style>
/* M1/M2 (page audit 2026-12-16): match the old 新增賽事 / 修改賽事 dialogs (old-live captures). */
.ppb-old-fields,.ppb-analyst-grid{grid-template-columns:1fr!important}
.ppb-edit-sport{display:none!important}
.ppb-analyst-slot{display:grid;grid-template-columns:minmax(0,1fr);gap:12px;min-width:0;padding:16px;border:1px solid var(--admin-border);border-radius:12px;background:#f8fafc}
#ppbScheduleForm .ppb-analyst-slot .field-label{margin:0}
#ppbScheduleForm .ppb-analyst-slot .field-label:first-child{color:#253757;font-weight:700}
#ppbScheduleForm .ppb-analyst-slot .field{min-width:0;max-width:100%;background:#fff;font-weight:400}
#ppbScheduleForm .ppb-analyst-slot textarea.field{min-height:96px}
#ppbScheduleForm .field-label{display:flex;flex-direction:column;gap:6px;font-size:14px;font-weight:600;color:#555;margin-bottom:2px}
#ppbScheduleForm .ppb-sched-grid{gap:14px 18px}
#ppbScheduleForm .field{border-radius:6px;border:1px solid #ccd5e0;padding:8px 10px;font-size:14px;height:auto}
#ppbScheduleForm textarea.field{min-height:64px;resize:vertical}
#ppbScheduleForm .ppb-play-grid{grid-template-columns:1fr 1fr!important}
#ppbScheduleForm .ppb-play-grid > .field-label:not([data-play="1,3"]){grid-column:1/-1}
#ppbScheduleForm .ppb-play-grid > .field-label[data-play="1,3"][hidden]{display:none!important}
#ppbScheduleForm .toolbar{justify-content:flex-end;gap:12px}
#ppbScheduleForm .toolbar .action{height:40px;min-height:40px;padding:0 22px;border-radius:6px;background:#7da0f7;font-size:15px;font-weight:600}
#ppbScheduleForm .toolbar .action:disabled{opacity:.65;cursor:wait}
#ppbScheduleForm .toolbar a.link{display:inline-flex;align-items:center;height:40px;padding:0 22px;border-radius:6px;border:1px solid #d1d5db;background:#fff;color:#333;font-size:15px;font-weight:600;text-decoration:none}
</style>
@endsection
