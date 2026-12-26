{{-- PPB U2 2026-11-03 | structural-only conversion to CSDA actual admin shell. --}}
{{-- PPB AN2 2026-11-04 | Legacy COMMENT: 0 analyst / 1 analyst+reviewer / 2 reviewer / 3 host. --}}
{{-- PPB A3 | 2026-11-03 | Editable analyst profile --}}
@extends('ppb.layout')
@section('title',$analyst ? '編輯分析師' : '新增分析師')
@section('body')
<div class="admin-layout">@include('ppb.partials.sidebar')
<div class="admin-main">@include('ppb.partials.topbar')<main class="admin-content"><div class="admin-content-inner"><h1 class="heading">{{ $analyst ? '編輯分析師' : '新增分析師' }}</h1>
<div class="card form-panel">@if($errors->any())<div class="error">{{ $errors->first() }}</div>@endif
<form method="post" action="{{ $analyst ? route('ppb.analysts.update',$analyst) : route('ppb.analysts.store') }}">@csrf @if($analyst)@method('PUT')@endif
<label class="field-label" for="name">姓名</label><input class="field" id="name" name="name" required maxlength="100" value="{{ old('name',$analyst?->name) }}">
<label class="field-label" for="status">狀態</label><select class="field" name="status" id="status"><option value="active" @selected(old('status',$analyst?->status ?? 'active')==='active')>啟用</option><option value="inactive" @selected(old('status',$analyst?->status)==='inactive')>停用</option></select>
<label class="field-label" for="user_type">身分類型</label>
<select class="field" id="user_type" name="user_type">
    @foreach([0=>'分析師', 1=>'核稿＋分析師', 2=>'核稿', 3=>'主持人'] as $type => $label)
        <option value="{{ $type }}" @selected((string)old('user_type',$analyst?->user_type ?? 0)===(string)$type)>{{ $label }}</option>
    @endforeach
</select>
<p class="small-note">短文／BONUS／長文可指派給「分析師」或「核稿＋分析師」。核稿可指派給「核稿＋分析師」或「核稿」。主持人不參與分析稿或核稿指派。</p>
<label class="field-label" for="color">排班文字色（選填）</label><input class="field" id="color" name="color" maxlength="7" pattern="#[0-9a-fA-F]{6}" value="{{ old('color',$analyst?->color) }}">
<label class="field-label" for="background">排班背景色（選填）</label><input class="field" id="background" name="background" maxlength="7" pattern="#[0-9a-fA-F]{6}" value="{{ old('background',$analyst?->background) }}">
{{-- Hue-ordered pairs. The form test verifies WCAG contrast for every combination offered. --}}
@php
    $schedulePalette = [
        ['#881337','#FFE4E6'], ['#FFFFFF','#9A3412'], ['#713F12','#FEF3C7'],
        ['#365314','#ECFCCB'], ['#FFFFFF','#166534'], ['#064E3B','#D1FAE5'],
        ['#FFFFFF','#115E59'], ['#164E63','#CFFAFE'], ['#FFFFFF','#075985'],
        ['#1E3A8A','#DBEAFE'], ['#FFFFFF','#3730A3'], ['#4C1D95','#EDE9FE'],
        ['#FFFFFF','#6B21A8'], ['#701A75','#FAE8FF'], ['#FFFFFF','#9D174D'],
    ];
@endphp
<div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin-top:10px">
    <button type="button" class="action" id="random-colors">隨機產生</button>
    <output id="schedule-preview" for="color background" style="padding:5px 12px;border-radius:6px;font-weight:600">排班預覽</output>
</div>
<script>
(() => {
    const palette = @json($schedulePalette);
    const color = document.getElementById('color');
    const background = document.getElementById('background');
    const preview = document.getElementById('schedule-preview');
    const valid = /^#[0-9a-f]{6}$/i;
    function refresh() {
        preview.style.color = valid.test(color.value) ? color.value : '#111827';
        preview.style.backgroundColor = valid.test(background.value) ? background.value : '#FFFFFF';
    }
    document.getElementById('random-colors').addEventListener('click', () => {
        const current = palette.findIndex(([, bg]) => bg === background.value.toUpperCase());
        // Skip adjacent hues, including the wrap from pink to red.
        const index = current < 0 ? Math.floor(Math.random() * palette.length)
            : (current + 3 + Math.floor(Math.random() * (palette.length - 5))) % palette.length;
        [color.value, background.value] = palette[index];
        refresh();
    });
    color.addEventListener('input', refresh);
    background.addEventListener('input', refresh);
    refresh();
})();
</script>
<label class="field-label" for="wp_photo">WordPress 照片附件 ID（選填）</label><input class="field" id="wp_photo" name="wp_photo" type="number" min="1" max="{{ PHP_INT_MAX }}" step="1" value="{{ old('wp_photo',$analyst?->wp_photo) }}">
<label class="field-label" for="author_id">WordPress 作者來源 ID（選填）</label><input class="field" id="author_id" name="author_id" type="number" min="0" max="{{ PHP_INT_MAX }}" step="1" value="{{ old('author_id',$analyst?->author_id) }}">
<label class="field-label" for="rating_level">初始級別（選填）</label>
<select class="field" id="rating_level" name="rating_level">
    <option value="">未提供</option>
    @foreach([3=>'S級', 2=>'A級', 1=>'B級', 0=>'C級'] as $level => $label)
        <option value="{{ $level }}" @selected((string)old('rating_level',$analyst?->rating_level)===(string)$level)>{{ $label }}</option>
    @endforeach
</select>
<label class="field-label" for="analyst_level">資歷（選填）</label>
<select class="field" id="analyst_level" name="analyst_level">
    <option value="">未提供</option>
    @foreach([0=>'新銳分析師', 1=>'資深分析師'] as $level => $label)
        <option value="{{ $level }}" @selected((string)old('analyst_level',$analyst?->analyst_level)===(string)$level)>{{ $label }}</option>
    @endforeach
</select>
<label class="field-label" for="internal_notes">內部備註（選填）</label><textarea class="field" name="internal_notes" id="internal_notes" maxlength="2000" style="width:100%;max-width:100%;box-sizing:border-box;min-height:120px;resize:vertical;padding:12px">{{ old('internal_notes',$analyst?->internal_notes) }}</textarea>
<div class="toolbar" style="margin-top:22px"><button class="action" type="submit">{{ $analyst ? '儲存修改' : '建立分析師' }}</button><a class="link" href="{{ route('ppb.analysts.index') }}">取消</a></div></form>
</div>
@if($analyst && app(\App\Services\Ppb\Labor\LaborAccess::class)->allowed(auth('ppb')->user()))
@include('ppb.labor.analyst-details-dialog')
@endif
</div></main></div></div>
@endsection
