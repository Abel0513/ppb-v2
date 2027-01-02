{{-- PPB UI6 | 2026-11-04 | Zero-flow insert entry, existing ScheduleManager validation retained. --}}
@extends('ppb.layout')
@section('title', $readOnly ? '賽事排班（唯讀）' : '賽事排班')
@push('styles')
<link rel="stylesheet" href="{{ asset('assets/ppb/ppb-schedule-dialogs.css') }}?v=v2-style-20261126">
<link rel="stylesheet" href="{{ asset('assets/ppb/ppb-shift-ui4.css') }}?v=game-card-1">
@endpush
@section('body')
@php
    $weekdays = ['日','一','二','三','四','五','六'];
    $canManage = !$readOnly && auth('ppb')->user()->hasPpbPermission('schedules.manage');
    $submissionBlocks = $canManage && config('ppb_line.enabled')
        ? \App\Services\Ppb\Line\ShiftOffers::blockedBySubmissions($games->getCollection()) : [];
    $plays = [1=>'讓分',2=>'不讓分',3=>'大小分',4=>'特殊玩法',5=>'手動玩法'];
    $legacyColors = config('ppb_legacy_colors', []);
    $archivedPickByGameSlot = $pickDisplay['archived'] ?? [];
    $archivedAnalystIds = collect($archivedPickByGameSlot)->flatMap(fn ($slots) => array_values($slots))->pluck('analyst_id')->unique()->all();
    $pickColor = static fn ($pick) => match ((int) ($pick['is_win'] ?? 0)) {
        1 => '#22c55e', 2 => '#ef4444', default => null,
    };
    // shift.tpl:894-896 / 1014-1016: admins click 推薦 to cycle 勝／敗／未結算 (ADM:2113-2140).
    $resultUrl = static function ($game, $assignment, $pick) use ($canManage) {
        if (!$canManage) return null;
        if ($assignment) return route('ppb.games.pick-result', [$game->id, $assignment->id], false);
        $key = $pick['_result_key'] ?? null;
        return $key && $key[0] === \App\Services\Ppb\PickResults::LEGACY ? route('ppb.games.legacy-pick-result', [$game->id, $key[1]], false) : null;
    };
    $resultAttrs = static fn (?string $url) => $url
        ? new \Illuminate\Support\HtmlString(' data-result-url="'.e($url).'" role="button" tabindex="0" title="點擊切換 勝／敗／未結算"')
        : '';
    $archivedAnalysts = $archivedAnalystIds
        ? \App\Models\PpbAnalyst::query()->whereIn('id',array_values($archivedAnalystIds))
            ->get(['id','name','display_name'])->keyBy('id')
        : collect();
@endphp
<div class="admin-layout">@include('ppb.partials.sidebar')
  <div class="admin-main">@include('ppb.partials.topbar')
    <main class="admin-content ppb-shift-page"><div class="admin-content-inner ppb-shift-wrap">
      @if(session('status'))<div class="notice" @if(session('game_edit_modal')) data-game-edit-success="1" @endif>{{ session('status') }}</div>@endif
      @if($errors->any())<div class="error" role="alert">{{ $errors->first() }}</div>@endif
      {{-- PPB UI5 2026-11-04 | Old shift.tpl search fields / buttons, no extra filters. --}}
      <section class="ppb-shift-search-card" aria-label="搜尋賽事">
        <form method="get" action="{{ url()->current() }}" class="ppb-shift-search-form">
          <label class="ppb-shift-filter"><span>賽事編號</span><input type="text" name="match_no" value="{{ $matchNo }}" placeholder="例如：G31" maxlength="12" autocomplete="off"></label>
          <label class="ppb-shift-filter"><span>日期</span><input type="text" name="match_date" value="{{ $matchDate }}" placeholder="賽事推薦時間" aria-label="賽事推薦時間" onfocus="this.type='date'" onblur="if(!this.value)this.type='text'"></label>
          <button class="ppb-shift-search-btn" type="submit">搜尋</button>
          @if($canManage)
            <button type="button" class="ppb-shift-add-btn ppb-open-game-modal" aria-haspopup="dialog">新增賽事</button>
          @endif
        </form>
      </section>
      @if($canManage)
        <a href="{{ route('ppb.aliases.index') }}">隊名別名</a>
        {{-- Legacy mobile search was hidden. Keep add accessible on narrow screens. --}}
        <div class="ppb-shift-mobile-add"><button type="button" class="ppb-shift-add-btn ppb-open-game-modal" aria-haspopup="dialog">新增賽事</button></div>
      @endif
      @forelse($games as $game)
        @php
            $recommendAt = $game->recommended_at?->timezone('Asia/Taipei');
            $activeAssignments = $game->assignments->where('status','active');
            $short = $activeAssignments->where('kind','pick')->keyBy('slot_no');
            $bonus = $activeAssignments->firstWhere('kind','bonus');
            $long = $activeAssignments->firstWhere('kind','long');
            $reviewer = $reviewers->get($game->reviewer_analyst_id);
            $reviewerStyle = $reviewer?->scheduleColors($legacyColors[(int)$reviewer->id] ?? null);
            $isCancelled = $game->status === 'cancelled';
            $locked = !$readOnly && ($game->hasVerifiedWp() || $game->hasUnresolvedWp());
            // PPB INS2 | Every visible card boundary has a tiny entry. Controller
            // checks the FULL month/type number scope, including off-page games.
            // No JS/UI flag can bypass ScheduleManager's final transaction checks.
            $insertGap = $insertGaps[(int)$game->id] ?? null;
            $canShowInsert = $insertGap !== null;
            $canInsertSafely = $canShowInsert && ($insertGap['safe'] ?? false);
            $candidateDate = $recommendAt && $recommendAt->isFuture()
                ? $recommendAt->format('Y-m-d') : now('Asia/Taipei')->format('Y-m-d');
            $insertCreateUrl = $canInsertSafely ? route('ppb.games.create', [
                'modal' => '1', 'position' => $insertGap['position'],
                'anchor_id' => $insertGap['anchor_id'], 'game_type' => $game->game_type,
                'insert_month' => $game->month_key, 'match_date' => $candidateDate,
            ]) : null;
        @endphp
        <article id="ppb-game-{{ $game->id }}" class="ppb-shift-card" aria-label="賽事 {{ $game->display_code }}">
          @if($canShowInsert)
            @if($canInsertSafely)
              <button type="button" class="ppb-shift-insert ppb-open-game-modal"
                data-create-url="{{ $insertCreateUrl }}"
                aria-label="在 {{ $game->display_code }} 前方的卡片間插入賽事" title="在此插入賽事">＋ 在此插入</button>
            @else
              <button type="button" class="ppb-shift-insert ppb-shift-insert-hold ppb-insert-hold-open"
                data-reason="{{ $insertGap['reason'] }}"
                aria-label="查看 {{ $game->display_code }} 前方為何無法插入賽事" title="查看此處插入限制">＋ 在此插入</button>
            @endif
          @endif
          <div class="ppb-shift-header">
            <div class="ppb-shift-header-first">
              <span class="ppb-shift-tag {{ (int)$game->game_type === 1 ? 'ppb-shift-tag-g' : 'ppb-shift-tag-e' }}">{{ $game->display_code }}</span>
              @if($recommendAt)
                <span class="ppb-shift-time {{ $recommendAt->format('H') === '11' ? 'ppb-shift-time-11' : 'ppb-shift-time-16' }}">{{ $recommendAt->format('m/d') }}({{ $weekdays[$recommendAt->dayOfWeek] }}) {{ $recommendAt->format('H') }}點</span>
              @endif
              <span class="ppb-shift-number" title="台彩賽事編號">{{ $game->lotteryNumber() ?? '—' }}</span>
            </div>
            <strong class="ppb-shift-matchup">{{ $game->matchup_text ?: trim(($game->league ?: '').' '.($game->away_team ?: '').' @ '.($game->home_team ?: '')) }}</strong>
            <div class="ppb-shift-legends" aria-label="勝敗說明">
              <span class="ppb-shift-legend ppb-shift-win">勝</span>
              <span class="ppb-shift-legend ppb-shift-lose">敗</span>
              <span class="ppb-shift-legend ppb-shift-pending">未結算</span>
            </div>
            <div class="ppb-shift-reviewer">核稿：<span @if($reviewerStyle) style="@if($reviewerStyle['background']!==null)background-color:{{ $reviewerStyle['background'] }};@endif color:{{ $reviewerStyle['color'] }}" @endif>{{ $reviewer ? ($reviewer->display_name ?: $reviewer->name) : '未指派' }}</span></div>
            {{-- PPB OP1 2026-11-05 | Compact actions, preserving original routes and permissions. --}}
            @unless($readOnly)
            <div class="ppb-shift-actions">
              <details class="ppb-shift-manage">
                <summary class="ppb-shift-action ppb-shift-manage-toggle" aria-label="管理 {{ $game->display_code }}" title="管理賽事">⋯</summary>
                <div class="ppb-shift-manage-menu">
                  @if($canManage && !$isCancelled)
                    <a class="ppb-open-game-modal" href="{{ route('ppb.games.edit',$game) }}"
                      data-create-url="{{ route('ppb.games.edit',[$game,'modal'=>'1']) }}"
                      data-dialog-title="修改賽事" aria-haspopup="dialog">編輯／補齊人員</a>
                    @if(($deletionBlocks[$game->id]??null)===null)
                    <form id="delete-game-{{ $game->id }}" method="post" action="{{ route('ppb.games.destroy',$game) }}" onsubmit="return confirm('永久刪除此賽事及其全部稿件？操作不可復原，會依同月同類型規則補位 G/E 編號；不刪除官網 Expert 文章。')">
                      @csrf @method('DELETE')
                      <input type="hidden" name="revision_token" value="{{ \App\Services\Ppb\ScheduleVersion::game($game) }}">
                      <button type="submit">刪除賽事</button>
                    </form>
                    @else
                    <small>{{ $deletionBlocks[$game->id] }}</small>
                    @endif
                  @endif
                  <a href="{{ route('ppb.games.show',$game) }}">歷史紀錄／進階管理</a>
                  @if($locked)
                    <small>WP 已鎖定或待核對；不可任意改號或插入。</small>
                  @endif
                </div>
              </details>
            </div>
            @endunless
          </div>
          <div class="ppb-shift-prediction">{{ $plays[$game->play_type] ?? $game->legacyPrediction() ?? '玩法待補' }} {{ $game->play_value ?: '' }} @if($game->market_type) <span class="ppb-shift-market">／{{ (int)$game->market_type===2 ? '三路盤' : '兩路盤' }}</span>@endif</div>
          @for($slot=1;$slot<=5;$slot++)
            @php
              $assignment=$short->get($slot);
              $nameColor=$assignment?->currentAnalyst?->scheduleColors($legacyColors[(int)$assignment->current_analyst_id] ?? null);
              $legacyPreview = $pickDisplay['assigned'][$assignment?->id] ?? [];
              $legacyArchived = $assignment ? null : ($archivedPickByGameSlot[(int)$game->id][$slot] ?? null);
              $archiveAnalyst = $legacyArchived ? $archivedAnalysts->get((int)$legacyArchived['analyst_id']) : null;
              $archiveName = $legacyArchived ? ($archiveAnalyst ? ($archiveAnalyst->display_name ?: $archiveAnalyst->name) : '歷史分析師 #'.$legacyArchived['analyst_id']) : null;
              $unlinkedShort = $assignment || $legacyArchived ? null : ($pickDisplay['unlinked'][$game->id]['pick'][$slot] ?? null);
              if ($unlinkedShort) {
                  $archiveName = $unlinkedShort['name'];
                  $legacyPreview = $unlinkedShort['preview'];
              }
              if($legacyArchived) {
                  $legacyPreview = $legacyArchived['preview'];
                  $nameColor=$legacyColors[(int)$legacyArchived['analyst_id']] ?? null;
              }
              $previewColor = $pickColor($legacyPreview);
              $previewResultUrl = ($assignment || $legacyArchived || $unlinkedShort) ? $resultUrl($game, $assignment, $legacyPreview) : null;
            @endphp
            <div class="ppb-shift-row">
              @include('ppb.partials.shift-label', ['seat'=>$assignment, 'label'=>'推薦＋短文'])
              @include('ppb.partials.schedule-rating-trigger', ['slotAssignment' => $assignment, 'archivedName' => $archiveName, 'pick' => $legacyPreview, 'colors' => $nameColor])
              <span class="ppb-shift-pick @if($previewResultUrl) ppb-shift-pick-toggle @endif"{{ $resultAttrs($previewResultUrl) }} @if($previewColor) style="background-color:{{ $previewColor }}" @endif>{{ ($assignment || $legacyArchived || $unlinkedShort) ? (($legacyPreview['recommend_pick'] ?? null) ?: '尚未推薦') : '尚未指派' }}</span>
              <span class="ppb-shift-note">{{ ($legacyPreview['short_analysis'] ?? null) ?: (($assignment || $legacyArchived || $unlinkedShort) ? '分析內容…' : '—') }}</span>
            </div>
          @endfor
          @php
            $bonusColor=$bonus?->currentAnalyst?->scheduleColors($legacyColors[(int)$bonus->current_analyst_id] ?? null);
            $unlinkedBonus = $bonus ? null : ($pickDisplay['unlinked'][$game->id]['bonus'][1] ?? null);
            $legacyBonus = $pickDisplay['assigned'][$bonus?->id] ?? $unlinkedBonus['preview'] ?? [];
            $bonusPickColor = $pickColor($legacyBonus);
            $bonusResultUrl = ($bonus || $unlinkedBonus) ? $resultUrl($game, $bonus, $legacyBonus) : null;
          @endphp
          <div class="ppb-shift-row">
            @include('ppb.partials.shift-label', ['seat'=>$bonus, 'label'=>'BONUS'])
            @include('ppb.partials.schedule-rating-trigger', ['ratingKind'=>'bonus','slotAssignment' => $bonus, 'archivedName' => $unlinkedBonus['name'] ?? null, 'pick' => $legacyBonus, 'colors' => $bonusColor])
            <span class="ppb-shift-pick @if($bonusResultUrl) ppb-shift-pick-toggle @endif"{{ $resultAttrs($bonusResultUrl) }} @if($bonusPickColor) style="background-color:{{ $bonusPickColor }}" @endif>{{ ($bonus || $unlinkedBonus) ? (($legacyBonus['recommend_pick'] ?? null) ?: '尚未推薦') : '尚未指派' }}</span>
            <span class="ppb-shift-note">{{ ($legacyBonus['short_analysis'] ?? null) ?: (($bonus || $unlinkedBonus) ? '分析內容…' : '—') }}</span>
          </div>
          @if($game->has_long_article)
            @php
              $unlinkedLong = $long ? null : ($pickDisplay['unlinked'][$game->id]['long'][1] ?? null);
              $longColor=$long?->currentAnalyst?->scheduleColors($legacyColors[(int)$long->current_analyst_id] ?? null);
            @endphp
            <div class="ppb-shift-row ppb-shift-row-long">
              <span class="ppb-shift-label ppb-shift-label-long">分析文</span>
              @include('ppb.partials.schedule-rating-trigger', ['ratingKind'=>'long','slotAssignment' => $long, 'archivedName' => $unlinkedLong['name'] ?? null, 'pick' => $pickDisplay['assigned'][$long?->id] ?? $unlinkedLong['preview'] ?? [], 'colors' => $longColor])
              {{-- PPB CT6 | Old is_long=1 pick.recommend_pick stores WP URL; short_analysis is the WP post ID. --}}
              <span class="ppb-shift-long-note">
                @forelse($longArticleLinks[$game->id] ?? [] as $url)
                  @unless($loop->first)<br>@endunless
                  <a style="color:#0000ee;text-decoration:underline" href="{{ $url }}" target="_blank" rel="noopener noreferrer" title="開啟原 WordPress 分析文章">{{ $url }}</a>
                @empty
                  尚未提供長文連結
                @endforelse
              </span>
            </div>
          @endif
          {{-- PPB CT6 | WP lock is enforced by the backend and explained only in management actions. --}}
          @if($isCancelled)
            <div class="ppb-shift-footnotes"><span>已取消{{ $game->active_number ? '（保留編號）' : '（已釋出現行編號）' }}</span></div>
          @endif
        </article>
      @empty
        <div class="ppb-shift-empty">目前查詢條件下沒有賽事。請確認賽事編號或日期。</div>
      @endforelse
      <div class="ppb-shift-pagination" role="navigation" aria-label="賽事分頁">
        <div class="ppb-shift-pagination-info">共 {{ $games->total() }} 筆 / 第 {{ $games->currentPage() }} 頁</div>
        @if($games->hasPages())
          <div class="ppb-shift-pagination-links">
            @if($games->onFirstPage())
              <span aria-disabled="true">上一頁</span>
            @else
              <a href="{{ $games->previousPageUrl() }}" rel="prev">上一頁</a>
            @endif
            @php
              $firstPage = max(1, $games->currentPage()-2);
              $lastPage = min($games->lastPage(), $games->currentPage()+2);
            @endphp
            @if($firstPage > 1)
              <a href="{{ $games->url(1) }}" aria-label="第 1 頁">1</a>
              @if($firstPage > 2)<span class="ppb-shift-pagination-ellipsis">…</span>@endif
            @endif
            @foreach($games->getUrlRange($firstPage,$lastPage) as $number=>$url)
              @if($number == $games->currentPage())
                <span class="current" aria-current="page">{{ $number }}</span>
              @else
                <a href="{{ $url }}" aria-label="第 {{ $number }} 頁">{{ $number }}</a>
              @endif
            @endforeach
            @if($lastPage < $games->lastPage())
              @if($lastPage + 1 < $games->lastPage())<span class="ppb-shift-pagination-ellipsis">…</span>@endif
              <a href="{{ $games->url($games->lastPage()) }}" aria-label="最後一頁">{{ $games->lastPage() }}</a>
            @endif
            @if($games->hasMorePages())
              <a href="{{ $games->nextPageUrl() }}" rel="next">下一頁</a>
            @else
              <span aria-disabled="true">下一頁</span>
            @endif
          </div>
        @endif
      </div>
      @if($canManage)
      {{-- PPB INS2 | Explain blocked positions; never pretend a protected renumber worked. --}}
      <dialog id="ppbInsertHoldDialog" class="ppb-shift-cancel-dialog ppb-insert-hold-dialog" aria-labelledby="ppbInsertHoldTitle">
        <h2 id="ppbInsertHoldTitle">此處目前無法安全插入</h2>
        <p id="ppbInsertHoldReason"></p>
        <p>已發表或狀態不明的 WP 賽事、已有投稿／代班歷史的賽事都不得自動改號。您仍可使用「新增賽事」安排到同月份、同 G／E 類型最後。</p>
        <div class="ppb-shift-cancel-buttons"><button type="button" id="ppbInsertHoldClose">返回班表</button></div>
      </dialog>
      {{-- PPB UI5 | Keep existing secured V2 form and backend validation inside a legacy-style modal. --}}
      <dialog id="ppbAddGameDialog" class="ppb-shift-modal" aria-labelledby="ppbAddGameTitle">
        <div class="ppb-shift-modal-header"><strong id="ppbAddGameTitle">新增賽事</strong><button type="button" class="ppb-shift-modal-close" aria-label="關閉賽事表單">×</button></div>
        <iframe class="ppb-shift-modal-frame" title="新增賽事表單" data-src="{{ route('ppb.games.create', ['modal'=>'1']) }}" referrerpolicy="same-origin"></iframe>
      </dialog>
      <script>
      /* shift.tpl toggleWin (ADM:2113-2140): POST, then swap the colour; failures alert msg || '更新失敗'. */
      (function () {
        const token='{{ csrf_token() }}';
        @if(config('ppb_line.enabled'))
        document.querySelectorAll('button[data-offer-url]').forEach(button => {
          button.addEventListener('click', async () => {
            if (button.disabled) return;
            button.disabled = true;
            try {
              const response = await fetch(button.dataset.offerUrl, {
                method: 'POST', credentials: 'same-origin',
                headers: {'Accept':'application/json', 'X-CSRF-TOKEN':token, 'Content-Type':'application/json'},
                body: JSON.stringify({open:button.getAttribute('aria-pressed') !== 'true', revision_token:button.dataset.revision})
              });
              const data = await response.json();
              if (!response.ok || !data.ok) throw new Error();
              button.dataset.revision = data.revision_token;
              button.setAttribute('aria-pressed', String(data.open_substitute));
              button.classList.toggle('ppb-shift-label-substitute', data.open_substitute);
              button.title = data.open_substitute ? '點擊取消開放代班' : '點擊開放代班';
            } catch {
              alert('代班狀態更新失敗，請重新整理後再試。');
            } finally {
              button.disabled = false;
            }
          });
        });
        @endif
        const colors={1:'#22c55e',2:'#ef4444'};
        const toggle=async(el)=>{
          if(el.dataset.busy)return;
          el.dataset.busy='1';
          try{
            const response=await fetch(el.dataset.resultUrl,{method:'POST',credentials:'same-origin',
              headers:{'Accept':'application/json','X-CSRF-TOKEN':token,'X-Requested-With':'XMLHttpRequest'}});
            const res=await response.json().catch(()=>null);
            if(res && res.status==1){
              if(colors[res.is_win])el.style.backgroundColor=colors[res.is_win];else el.style.removeProperty('background-color');
              el.dataset.isWin=String(res.is_win);
            }else alert((res && res.msg) || '更新失敗');
          }catch(_){alert('更新失敗');}
          finally{delete el.dataset.busy;}
        };
        document.querySelectorAll('.ppb-shift-pick-toggle[data-result-url]').forEach(el=>{
          el.addEventListener('click',()=>toggle(el));
          el.addEventListener('keydown',event=>{if(event.key==='Enter'||event.key===' '){event.preventDefault();toggle(el);}});
        });
      })();
      /* Keep management menu dismissal independent of the removed cancellation dialog. */
      (function () {
        document.addEventListener('click',(event)=>{
          document.querySelectorAll('.ppb-shift-manage[open]').forEach(menu=>{
            if(!menu.contains(event.target))menu.removeAttribute('open');
          });
        });
      })();
      /* PPB INS2 | Visible blocked gap opens a non-mutating explanation. */
      (function () {
        const dlg=document.getElementById('ppbInsertHoldDialog');
        const reason=document.getElementById('ppbInsertHoldReason');
        if(!dlg || !reason)return;
        document.querySelectorAll('.ppb-insert-hold-open').forEach(button=>{
          button.addEventListener('click',()=>{
            reason.textContent=button.dataset.reason || '此處涉及不能安全順延的賽事。';
            if(!dlg.open)dlg.showModal();
          });
        });
        dlg.querySelector('#ppbInsertHoldClose').addEventListener('click',()=>dlg.close());
        dlg.addEventListener('click',event=>{if(event.target===dlg)dlg.close();});
      })();
      /* PPB UI5 2026-11-04 | No external APIs, writes or privileges from this UI script. */
      (function () {
        // Reload restores the previous scroll position even after replaceState changes the hash.
        if(window === window.top && document.querySelector('.ppb-shift-page .notice')){
          window.addEventListener('pageshow',()=>requestAnimationFrame(()=>{
            document.querySelector('.ppb-shift-card:target')?.scrollIntoView();
          }), {once:true});
        }
        const dialog=document.getElementById('ppbAddGameDialog');
        if(!dialog)return;
        const frame=dialog.querySelector('iframe');
        const close=()=>{dialog.close();};
        dialog.addEventListener('close',()=>frame.removeAttribute('src'));
        document.querySelectorAll('.ppb-open-game-modal').forEach(button=>button.addEventListener('click',event=>{
          event.preventDefault();
          const menu=button.closest('details');
          menu?.querySelector('summary')?.focus();
          menu?.removeAttribute('open');
          const title=button.dataset.dialogTitle || '新增賽事';
          dialog.querySelector('strong').textContent=title;
          frame.title=title;
          // Switching from a gap insertion to the ordinary add button must reset
          // the context: never accidentally submit a stale anchor.
          const nextUrl=button.dataset.createUrl || frame.dataset.src;
          if(frame.getAttribute('src')!==nextUrl)frame.setAttribute('src',nextUrl);
          if(!dialog.open)dialog.showModal();
        }));
        dialog.querySelector('.ppb-shift-modal-close').addEventListener('click',close);
        dialog.addEventListener('click',event=>{if(event.target===dialog)close();});
        frame.addEventListener('load',()=>{
          try {
            const loc=frame.contentWindow.location;
            if(loc.origin!==window.location.origin)return;
            frame.contentDocument.querySelector('[data-close-schedule-form]')?.addEventListener('click',event=>{
              event.preventDefault();
              close();
            });
            // A failed PUT shares the detail URL. Keep the retry link inside the dialog.
            if(frame.contentDocument.querySelector('[data-game-edit-conflict]'))return;
            if(/^\/admin\/games\/\d+\/?$/.test(loc.pathname)){
              window.location.assign(loc.href);
            } else if(loc.pathname==='/admin/games'){
              // Changing just the fragment would leave the previous card in the DOM.
              if(frame.contentDocument.querySelector('[data-game-edit-success]')){
                window.history.replaceState(window.history.state,'',loc.href);
                window.location.reload();
                return;
              }
              // Insert locates the new card. Append refreshes the current list and filters.
              if (loc.hash) window.location.assign(loc.href);
              else window.location.reload();
            }
          } catch (_) { /* A non-local frame will not be navigated. */ }
        });
      })();
      </script>
      @endif

      @include('ppb.partials.schedule-rating')
    </div></main>
  </div>
</div>

@endsection
