<td data-label="LINE 顯示名稱">{{ $a['line_name'] ?: '—' }}</td>
<td data-label="綁定狀態"><span class="status {{ $a['count'] > 0 ? 'enabled' : 'disabled' }}">{{ $a['count'] > 0 ? '已綁定' : '未綁定' }}</span></td>
<td class="binding-tools">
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
    </div>
</td>
