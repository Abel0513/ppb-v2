@extends('ppb.legacy-admin.layout')
@section('title', '戰績排行榜')

@push('styles')
<style>
    /* Page-local viewport shell; do not change shared admin/sidebar/public-table CSS. */
    html, body { height:100%; min-height:0; overflow:hidden; }
    .admin-layout { height:100vh; height:100dvh; min-height:0; overflow:hidden; }
    .admin-main { height:100%; min-height:0; overflow:hidden; }
    /* Keep the real desktop topbar height; the compact mobile CSS already supplies its flow spacer. */
    .admin-topbar { flex-shrink:0; }
    .admin-main .admin-content { display:flex; flex-direction:column; flex:1 1 0; min-height:0; padding:16px; overflow:hidden; }
    .admin-content-inner { display:flex; flex-direction:column; flex:1 1 0; min-height:0; }
    .ppb-ranking-shell { width:100%; flex:1 1 0; min-height:0; overflow:hidden; }
    .ppb-ranking-shell iframe { width:100%; height:100%; border:0; display:block; }
</style>
@endpush

@section('legacy-content')
{{-- Owner-verified Index/index.tpl: main-content > iframe-shell; admin-card reuses the ported white/rounded/bordered shell. --}}
<div class="admin-card ppb-ranking-shell">
    @php
        $month = request()->query('month');
        $params = is_string($month) && preg_match('/\A[0-9]{4}-(?:0[1-9]|1[0-2])\z/', $month) ? ['month' => $month] : [];
    @endphp
    <iframe id="ppbRankingFrame" title="分析師戰績表" src="{{ route('ppb.performance.page', $params) }}"></iframe>
</div>
@endsection
