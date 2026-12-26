<td>{{ $a['line_name'] }}</td>
<td>{{ $a['count'] ? $a['masked_id'] : '—' }}</td>
<td><span class="status {{ $a['count'] > 0 ? 'enabled' : 'disabled' }}">{{ $a['count'] > 0 ? '已綁定' : '未綁定' }}</span></td>
<td>
    <div class="line-actions">
        <button type="button" class="action" aria-haspopup="dialog" aria-controls="line-dialog"
                data-analyst="{{ $a['id'] }}" data-name="{{ $a['name'] }}"
                @if($a['count'] > 0)
                    data-swap="{{ route('ppb.line-analysts.swap', $a['id']) }}" data-revision="{{ $a['revision'] }}"
                @endif
                @disabled($blocked || $a['status'] !== 'active')>{{ $a['count'] > 0 ? '換綁' : '綁定' }}</button>
        @if($a['count'] > 0)
            <button type="submit" class="action" form="line-unbind-{{ $a['id'] }}" @disabled($unbindBlocked)>解除綁定</button>
        @endif
        @if(($showLaborAction ?? false) && app(\App\Services\Ppb\Labor\LaborAccess::class)->allowed(auth('ppb')->user()))
        <button type="button" class="action" aria-haspopup="dialog" aria-controls="analystLaborDialog" data-analyst-labor
                data-read-url="{{ route('ppb.analysts.labor.show',$a['id']) }}" data-save-url="{{ route('ppb.analysts.labor.save',$a['id']) }}"
                data-front-url="{{ route('ppb.analysts.labor.image',[$a['id'],'front']) }}" data-back-url="{{ route('ppb.analysts.labor.image',[$a['id'],'back']) }}">勞報資料</button>
        @endif
    </div>
</td>
