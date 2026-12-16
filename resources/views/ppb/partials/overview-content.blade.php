{{-- Shared 排班總覽 content (admin + public). Public mode renders no admin links. --}}
@php
  $weekdays = ['日','一','二','三','四','五','六'];
  $groups = $games->getCollection()->groupBy(fn ($game) => $game->recommended_at?->timezone('Asia/Taipei')->format('Y-m-d'));
@endphp
<div class="ppb-ov">
  <form class="search-card" method="get" action="{{ url()->current() }}" aria-label="搜尋賽事">
    <div class="search-row">
      <label class="search-field"><span class="search-label">賽事編號</span><input type="text" name="match_no" value="{{ $matchNo }}" placeholder="例如：G31" maxlength="12" autocomplete="off"></label>
      <label class="search-field"><span class="search-label">日期</span><input type="text" name="match_date" value="{{ $matchDate }}" placeholder="賽事推薦時間" aria-label="賽事推薦時間" onfocus="this.type='date'" onblur="if(!this.value)this.type='text'"></label>
      <button type="submit" class="search-btn">搜尋</button>
    </div>
  </form>

  <div class="ov-panel">
    @forelse($groups as $group)
      @php
        $date = $group->first()->recommended_at?->timezone('Asia/Taipei');
      @endphp
      <section class="date-group">
        @if($date)<div class="date-header"><span class="date-label">{{ $date->format('m/d') }}（{{ $weekdays[$date->dayOfWeek] }}）</span></div>@endif
        @foreach($group as $game)
          @php
            $at = $game->recommended_at?->timezone('Asia/Taipei');
            // scheduleOverview.tpl:112-121 + ADM:812-820.
            $playType = (int) $game->play_type;
            $playValue = $game->play_value;
            if ($playType === 4) {
              $playText = '推 '.$playValue;
            } elseif ($playType === 5) {
              $playText = (string) $playValue;
            } else {
              $playText = '推 '.([1=>'讓分',2=>'不讓分',3=>'大小分'][$playType] ?? '');
              $playDisplay = $playType === 1 && is_numeric($playValue) && $playValue > 0 && !str_contains((string) $playValue, '+') ? '+'.$playValue : $playValue;
              if (!empty($playDisplay)) $playText .= ' '.$playDisplay;
            }
          @endphp
          @if(empty($public))<a class="ss-row" href="{{ route('ppb.games.show', $game) }}">@else<div class="ss-row">@endif
            <span class="tag {{ $game->game_type === 1 ? 'tag-g' : 'tag-e' }}">{{ $game->display_code }}</span>
            <span class="time-tag {{ $at && $at->format('H') === '11' ? 'time-11' : 'time-16' }}">{{ $at ? $at->format('G').'點' : '—' }}</span>
            <span class="play-tag" title="{{ $playText }}">{{ $playText }}</span>
            <span class="lottery" title="台彩賽事編號">{{ empty($game->lotteryNumber()) ? '8888' : $game->lotteryNumber() }}</span>
            <span class="matchup">@include('ppb.legacy-admin.matchup')@if($game->overview_has_long ?? $game->has_long_article)<span class="article-tag">分析文</span>@endif</span>
          @if(empty($public))</a>@else</div>@endif
        @endforeach
      </section>
    @empty
    @endforelse
  </div>
  @include('ppb.legacy-admin.think-pager', ['paginator' => $games, 'unit' => '筆', 'count' => $resultCount ?? null])
</div>
