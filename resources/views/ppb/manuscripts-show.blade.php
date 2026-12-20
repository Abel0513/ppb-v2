@extends('ppb.layout')
@section('title','長文詳情')
@push('styles')
<link rel="stylesheet" href="{{ asset('assets/ppb/ppb-v2-lists.css') }}?v=20261126">
<style>
.manuscript-reader{overflow-wrap:anywhere}
.manuscript-reader .metadata{display:flex;flex-wrap:wrap;gap:8px 20px}
.manuscript-reader summary{cursor:pointer;font-weight:700;padding:12px 0}
.manuscript-reader .text{white-space:pre-wrap;line-height:1.85;margin-bottom:16px}
</style>
@endpush
@section('body')
<div class="admin-layout">@include('ppb.partials.sidebar')
<div class="admin-main">@include('ppb.partials.topbar')
<main class="admin-content"><div class="admin-content-inner manuscript-reader">
<a class="link" href="{{ route('ppb.manuscripts.index') }}">← 返回長文列表</a>
<h1 class="heading">{{ $row->label }}</h1>
<article class="card">
    <div class="metadata">
        <strong>{{ $row->name }}</strong><span>{{ $row->date }}</span><span>{{ $row->origin }}</span>
        <span>上傳時間（台灣） {{ $row->time }}</span><span>檔名 {{ $file ?: '—' }}</span>
        <span>{{ $row->publication }}</span>
    </div>
    @if($versions->isNotEmpty())
        <h2>版本紀錄</h2>
        <nav class="ppb-segments ppb-list-tabs" aria-label="版本紀錄">
            @foreach($versions as $version)
                <a href="{{ route('ppb.manuscripts.show', [$row->type, $row->subject, $version]) }}" @if($row->version_no == $version) aria-current="page" @endif>v{{ $version }}</a>
            @endforeach
        </nav>
    @endif
    <details open>
        <summary>原文</summary>
        <div class="text">{{ filled($raw) ? $raw : '未留存原文。' }}</div>
        @if($url)<p>歷史文章網址 {{ $url }}</p>@endif
    </details>
    @if(filled($adjusted))
        <details>
            <summary>AI 潤稿</summary>
            <div class="text">{{ $adjusted }}</div>
        </details>
    @endif
</article>
</div></main></div></div>
@endsection
