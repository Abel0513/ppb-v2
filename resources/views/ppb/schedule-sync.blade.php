@extends('ppb.layout')
@section('title','官方賽程同步')
@section('body')
<div class="admin-layout">@include('ppb.partials.sidebar')<div class="admin-main">@include('ppb.partials.topbar')<main class="admin-content"><div class="admin-content-inner"><section class="card">
<h1>官方賽程同步</h1>
<p>同步：{{ config('ppb_schedule.sync_enabled')?'已啟用':'關閉' }}；模式：{{ config('ppb_schedule.sync_mode')==='apply'?'apply':'preview' }}；JBOT 建議：{{ config('ppb_schedule.jbot_enabled')?'已啟用':'關閉' }}</p>
<p>已核准官方列數：{{ $state?->row_count ?? 0 }}</p>
@if($run)
<p>最近執行：{{ \Carbon\CarbonImmutable::parse($run->finished_at,'UTC')->tz('Asia/Taipei')->format('Y-m-d H:i:s') }}；結果：{{ $run->result }}</p>
<p>官方更新：{{ $run->udt ? \Carbon\CarbonImmutable::createFromTimestampMs($run->udt,'UTC')->tz('Asia/Taipei')->format('Y-m-d H:i:s') : '—' }}</p>
<dl>@foreach(json_decode($run->counts,true)??[] as $key=>$value)@if(is_numeric($value))<dt>{{ $key }}</dt><dd>{{ $value }}</dd>@endif @endforeach</dl>
@else<p>尚無執行紀錄。</p>@endif
@if($state?->review_digest)<p>待審核原因：{{ $state->review_reason }}</p><p>計畫雜湊：<code>{{ $state->review_digest }}</code></p>
<p>核對私有審核計畫後，請在伺服器執行：</p><code>php artisan ppb:sync-official-schedule --approve={{ $state->review_digest }}</code>@endif
</section></div></main></div></div>
@endsection
