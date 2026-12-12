@extends('ppb.legacy-admin.layout')
@section('title', '戰績排行榜')

@section('legacy-content')
{{-- Owner-verified Admin/View/Index/index.tpl:965,979: standalone ranking inside the retained admin shell. --}}
<h1 class="admin-page-title">戰績排行榜</h1>
<iframe id="ppbRankingFrame" title="分析師戰績表" src="{{ route('ppb.public.ranking') }}"
    style="display:block;width:100%;height:calc(100vh - 140px);min-height:600px;border:0;background:#f8fafc;"></iframe>
@endsection
