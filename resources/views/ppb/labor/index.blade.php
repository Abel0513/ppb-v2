@extends('ppb.layout')
@section('title','勞報管理')
@push('styles')
<link rel="stylesheet" href="{{ asset('assets/ppb/ppb-v2-lists.css') }}?v=20261126">
<style>
.labor-management .labor-create-row{display:flex;flex-wrap:wrap;align-items:center;gap:15px}
.labor-management .labor-create-row label{margin:0}
.labor-management .labor-create-row select{flex:0 1 auto;min-width:0;max-width:100%}
.labor-management .labor-actions{display:flex;flex-wrap:wrap;align-items:center;gap:12px}
.labor-management .labor-actions form{margin:0}
.labor-management .labor-section{margin-top:24px}
.labor-management .labor-section .card-title{margin-bottom:18px}
.labor-management .labor-batch-actions{margin-bottom:18px}
.labor-management .labor-create-row .action,.labor-management .labor-batch-actions .action{min-height:38px;padding:0 16px;font-size:13px}
.labor-management .action.labor-secondary{background:#edf0fb;color:#2f4391;border:1px solid #cfd7e5}
.labor-management .labor-actions .link{font-size:13px;white-space:nowrap;text-decoration:none}
.labor-management .labor-actions button.link{appearance:none;border:0;background:transparent;padding:0;min-height:0;font-family:inherit;line-height:inherit;cursor:pointer}
.labor-management .labor-actions .link:hover{text-decoration:underline}
.labor-management .labor-actions .link:focus-visible{outline:2px solid #6577b9;outline-offset:4px;border-radius:2px}
.labor-management .labor-section .data-table{min-width:640px}
.labor-management .labor-document-actions{display:flex;flex-wrap:wrap;align-items:center;gap:8px}
.labor-management .labor-document-label{font-size:12px;color:#64748b}
.labor-management .labor-signature-history-link button{appearance:none;border:0;background:transparent;padding:0;font:inherit;font-size:13px;cursor:pointer}
.labor-management .labor-identity,.labor-management .labor-date,.labor-management .labor-status{white-space:nowrap}
</style>
@endpush
@section('body')
<div class="admin-layout">@include('ppb.partials.sidebar')<div class="admin-main">@include('ppb.partials.topbar')
<main class="admin-content"><div class="admin-content-inner labor-management">
<h1 class="heading">勞報管理</h1>
@if($errors->any())<div class="error">{{ $errors->first() }}</div>@endif
<form class="card labor-create-row" method="post" action="{{ route('ppb.labor.salary.create') }}">@csrf
<label for="laborAnalyst">分析師</label><select id="laborAnalyst" name="analyst_id" class="admin-user-edit-button" required><option value="">請選擇分析師</option>
@foreach($analysts as $a)<option value="{{ $a->id }}">{{ $a->display_name ?: $a->name }}</option>@endforeach</select>
<button class="action" type="submit" @disabled(!($salaryReady ?? false))>產生上月勞務報酬單</button></form>
@include('ppb.labor.documents')
@include('ppb.labor.preview')
@include('ppb.labor.status-dialog')
@include('ppb.labor.signature-history')
</div></main></div></div>
@endsection
