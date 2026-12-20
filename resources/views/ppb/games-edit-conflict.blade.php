@extends('ppb.layout')
@section('title', '賽事資料已變更')
@section('body')
<main class="admin-content" data-game-edit-conflict>
    <div class="admin-content-inner">
        <h1 class="heading">賽事資料已變更</h1>
        <p class="error" role="alert">這次修改未儲存。請重新載入最新資料，確認變更後再編輯並儲存。</p>
        <a class="action" href="{{ route('ppb.games.edit', [$game, 'modal' => 1]) }}">重新載入賽事</a>
    </div>
</main>
@endsection
