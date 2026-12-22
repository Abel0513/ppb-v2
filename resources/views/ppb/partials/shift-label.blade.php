@php
    $offer = $offers[$seat?->id] ?? null;
    $classes = 'ppb-shift-label'.($label === 'BONUS' ? ' ppb-shift-label-bonus' : '')
        .(!empty($offer['locked']) ? ' ppb-shift-label-substitute' : '');
    $canOffer = $canManage && !empty($offer['revision']) && $game->status === 'scheduled' && !$locked
        && !$game->submissions->contains(fn ($row) => $row->assignment_id == $seat->id
            || ($row->assignment_id === null && $row->status === 'legacy_imported'
                && $row->kind === $seat->kind && $row->submitted_analyst_id == $seat->current_analyst_id));
@endphp
@if($canOffer)
<button type="button" class="{{ $classes }}" data-offer-url="{{ route('ppb.assignments.line-offer', $seat) }}"
        data-revision="{{ $offer['revision'] }}" aria-pressed="{{ $offer['open'] ? 'true' : 'false' }}"
        title="{{ $offer['open'] ? '點擊取消開放代班' : '點擊開放代班' }}">{{ $label }}</button>
@else
<span class="{{ $classes }}">{{ $label }}</span>
@endif
