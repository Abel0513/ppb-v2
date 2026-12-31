@extends('ppb.layout')
@section('title','稿件管理')
@push('styles')
<link rel="stylesheet" href="{{ asset('assets/ppb/ppb-v2-lists.css') }}?v=20261126">
<style>
.manuscripts .search-row.ppb-list-filters{display:flex;max-width:100%;flex-wrap:wrap;align-items:center;gap:12px 16px}
.manuscripts .search-row label{display:inline-flex;align-items:center;gap:8px;max-width:100%;white-space:nowrap}
.manuscripts .search-row .field{min-width:0;max-width:220px}
.manuscripts td{white-space:nowrap}
.manuscripts td:nth-child(2){min-width:12em;white-space:normal;overflow-wrap:anywhere}
</style>
@endpush
@section('body')
<div class="admin-layout">@include('ppb.partials.sidebar')
<div class="admin-main">@include('ppb.partials.topbar')
<main class="admin-content"><div class="admin-content-inner manuscripts">
<h1 class="heading">稿件管理</h1>
<section class="card">
    <h2>長文列表</h2>
    @if($rows->getCollection()->contains(fn ($row) => isset($row->blocked)))
        <p role="alert">本頁有已儲存但尚未發布的賽事長文，請查看「發布狀態」並核對後處理。</p>
    @endif
    <form class="search-row ppb-list-filters" method="get" action="{{ route('ppb.manuscripts.index') }}">
        <label>關鍵字<input class="field" type="search" name="q" maxlength="255" placeholder="賽事、分析師或標題" value="{{ request('q') }}"></label>
        <label>分析師<select class="field" name="analyst">
            <option value="">全部分析師</option>
            @foreach($analysts as $id => $name)
                <option value="{{ $id }}" @selected(request('analyst') == $id)>{{ $name }}</option>
            @endforeach
        </select></label>
        <button class="action" type="submit">搜尋</button>
        <a class="link" href="{{ route('ppb.manuscripts.index') }}">清除篩選</a>
    </form>
    <div class="table-scroll"><table class="data-table">
        <thead><tr><th>日期</th><th>賽事／獨立長文</th><th>分析師</th><th>最新上傳時間</th><th>發布狀態</th><th>瀏覽</th></tr></thead>
        <tbody>
        @forelse($rows as $row)
            <tr>
                <td>{{ $row->date }}</td>
                <td>@if($row->type === 'standalone')<small>獨立長文</small><br>@endif<strong>{{ $row->label }}</strong></td>
                <td>{{ $row->name }}</td>
                <td>{{ $row->time }}</td>
                <td>{{ $row->publication }}</td>
                <td><a class="action" href="{{ route('ppb.manuscripts.show', [$row->type, $row->subject]) }}">瀏覽</a></td>
            </tr>
        @empty
            <tr><td colspan="6" class="empty">沒有符合條件的長文。</td></tr>
        @endforelse
        </tbody>
    </table></div>
    @include('ppb.legacy-admin.pager', ['paginator' => $rows])
</section>
</div></main></div></div>
@endsection
