@php
    $tagSelection = old('schedule_visible') !== null ? (array)old('schedule_tags', []) : $checkedTags;
@endphp
<fieldset class="schedule-settings">
    <legend>賽事排班</legend>
    <input type="hidden" name="schedule_visible" value="0">
    <label><input type="checkbox" role="switch" name="schedule_visible" value="1"
        @checked(old('schedule_visible', $analyst?->schedule_visible ?? true))>賽事排班顯示</label>
    <p class="small-note">關閉後，已指派的席位仍會保留，不影響帳號啟用狀態。</p>
    <div class="tag-options" role="group" aria-label="分析師標籤">
        <strong>分析師標籤</strong>
        @foreach($scheduleTags as $id => $name)
            <label><input type="checkbox" name="schedule_tags[]" value="{{ $id }}" @checked(in_array($id, $tagSelection))>{{ $name }}</label>
        @endforeach
    </div>
    <label for="newScheduleTag">新增標籤</label>
    <input class="field" id="newScheduleTag" name="new_schedule_tag" maxlength="40" value="{{ old('new_schedule_tag') }}" placeholder="儲存時新增並套用至這位分析師">
</fieldset>
<style>
.schedule-settings{min-width:0;margin:16px 0 0;padding:12px 16px 16px;border:1px solid #dbe3ef;border-radius:12px;background:#f8fafc;font-size:14px;color:#253757}
.schedule-settings legend{padding:0 6px;font-weight:700}
.schedule-settings label,.schedule-settings .tag-options{display:flex;align-items:center;gap:8px;overflow-wrap:anywhere}
.schedule-settings .tag-options{flex-wrap:wrap;gap:10px 18px;margin:14px 0}
.schedule-settings input[type=checkbox]{margin:0;width:17px;height:17px;accent-color:#245bb5;flex-shrink:0}
.schedule-settings input[role=switch]{appearance:none;width:36px;height:21px;background:#738199;border-radius:12px;padding:3px;cursor:pointer}
.schedule-settings input[role=switch]::before{content:"";display:block;width:15px;height:15px;background:white;border-radius:50%}
.schedule-settings input[role=switch]:checked{background:#245bb5}
.schedule-settings input[role=switch]:checked::before{transform:translateX(15px)}
.schedule-settings .small-note{margin:6px 0;color:#53637c}
.schedule-settings .field{margin-top:6px;background:white}
</style>
