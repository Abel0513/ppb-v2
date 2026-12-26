{{-- PPB U2 2026-11-03 | structural-only conversion to CSDA actual admin shell. --}}
{{-- PPB AN2 2026-11-04 | Legacy COMMENT: 0 analyst / 1 analyst+reviewer / 2 reviewer / 3 host. --}}
{{-- PPB A3 | 2026-11-03 | Editable analyst profile --}}
@extends('ppb.layout')
@section('title',$analyst ? '編輯分析師' : '新增分析師')
@section('body')
<div class="admin-layout">@include('ppb.partials.sidebar')
<div class="admin-main">@include('ppb.partials.topbar')<main class="admin-content"><div class="admin-content-inner"><h1 class="heading">{{ $analyst ? '編輯分析師' : '新增分析師' }}</h1>
<div class="card form-panel">@if($errors->any())<div class="error">{{ $errors->first() }}</div>@endif
@include('ppb.partials.analyst-profile-form')
</div>

</div></main></div></div>
@endsection
