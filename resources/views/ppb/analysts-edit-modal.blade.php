@extends('ppb.layout')
@section('title','編輯分析師')
@push('styles')
<style>
.analyst-edit-modal{height:100vh;height:100dvh;box-sizing:border-box;display:flex;flex-direction:column;overflow:hidden;padding:20px 24px;background:#fff}
.analyst-edit-modal h1{flex-shrink:0;font-size:20px;margin:0 0 10px;padding-right:64px}
.analyst-edit-modal .analyst-profile-form{display:flex;flex-direction:column;flex:1;min-height:0;overflow:hidden}
.analyst-edit-modal .analyst-profile-fields{overflow:auto;min-height:0;padding-right:8px;overscroll-behavior:contain}
.analyst-edit-modal .analyst-profile-actions{flex-shrink:0;padding-top:12px;border-top:1px solid #e5e9f0;gap:14px;margin-top:12px!important}
.analyst-edit-modal .analyst-profile-three{display:grid;grid-template-columns:2fr 1fr 1.3fr;gap:16px}
.analyst-edit-modal .analyst-profile-pair{display:grid;grid-template-columns:1fr 1fr;gap:16px}
.analyst-edit-modal .analyst-profile-pair>div,.analyst-edit-modal .analyst-profile-three>div{min-width:0}
.analyst-edit-modal #analystEditCancel{min-height:42px;padding:0 12px;background:transparent;cursor:pointer}
.analyst-edit-modal .field{width:100%;box-sizing:border-box}
.analyst-edit-modal .small-note{line-height:1.5;font-size:12px}
.analyst-edit-modal .analyst-profile-three .small-note{display:none}
.analyst-edit-modal .analyst-type-note{line-height:1.5;font-size:12px;color:#596579;margin:12px 0 0}
@media(max-width:640px){.analyst-edit-modal{padding:16px}.analyst-edit-modal .analyst-profile-three,.analyst-edit-modal .analyst-profile-pair{grid-template-columns:1fr;gap:0}}
</style>
@endpush
@section('body')
<main class="admin-content-inner analyst-edit-modal">
<h1>編輯分析師</h1>
@if($errors->any())<div class="error" role="alert">{{ $errors->first() }}</div>@endif
@include('ppb.partials.analyst-profile-form',['profileModal'=>true])
</main>
<script>
(() => {
    const close = () => parent.postMessage({type:'ppb-analyst-edit-close'},location.origin);
    document.getElementById('analystEditCancel').addEventListener('click',close);
    document.addEventListener('keydown',event => { if(event.key === 'Escape'){event.preventDefault();close();} });
})();
</script>
@endsection
