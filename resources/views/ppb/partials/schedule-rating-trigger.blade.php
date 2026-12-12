{{-- shift.tpl:888–890: current schedule code and exact play label map, no legacy_prediction fallback. --}}
@php
    $analystName = $archivedName ?? ($slotAssignment?->currentAnalyst?->display_name ?: ($slotAssignment?->currentAnalyst?->name ?: '未指派'));
@endphp
@if($slotAssignment || isset($archivedName))
  <div class="analyst-name ppb-shift-name" data-open-rating onclick="openRating(this)" data-pick-id="{{ $slotAssignment?->id ?? 0 }}" data-type="{{ $ratingKind ?? 'short' }}"
    @if($slotAssignment) data-rating-url="{{ route('ppb.games.assignment-rating', [$game, $slotAssignment], false) }}" @endif
    data-game-id="{{ $game->display_code }}" data-matchup="{{ $game->matchup_text }}"
    data-game-info="{{ $recommendAt?->format('Y/m/d H:i') }} ｜ {{ [0=>'',1=>'讓分',2=>'不讓分',3=>'大小分',4=>'特殊玩法'][$game->play_type] ?? '' }} {{ $game->play_value }}"
    data-analyst-name="{{ $analystName }}" data-recommend="{{ ($pick['recommend_pick'] ?? null) ?: '尚未推薦' }}"
    @if($colors) style="@if($colors['background']!==null)background-color:{{ $colors['background'] }};@endif color:{{ $colors['color'] }}" @endif>{{ $analystName }}</div>
@else
  <span class="ppb-shift-name" data-pick-id="0" onclick="openRating(this)">{{ $analystName }}</span>
@endif
