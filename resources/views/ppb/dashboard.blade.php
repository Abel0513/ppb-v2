{{-- PPB U2 2026-11-03 | structural-only conversion to CSDA actual admin shell. --}}
@extends('ppb.layout')
@section('title', '管理中心')
@section('body')
<div class="admin-layout">
    @include('ppb.partials.sidebar')
    <div class="admin-main">
        @include('ppb.partials.topbar')
        <main class="admin-content"><div class="admin-content-inner">
            <div class="eyebrow">ADMINISTRATION OVERVIEW</div>
            <h1 class="heading">歡迎回來，{{ $account->name }}</h1>
            <p class="sub">此帳號尚無可使用的後台頁面。若需使用後台，請聯繫管理員調整權限。</p>
            <div class="card"><h2 class="card-title">目前帳號權限</h2>
                <div class="roles">
                    @foreach($roleNames as $roleName)
                        <div class="role">{{ $roleName }}<small>已授權角色</small></div>
                    @endforeach
                </div>
            </div>
        </div></main>
    </div>
</div>
@endsection
