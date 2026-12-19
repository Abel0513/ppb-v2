@foreach($analysts as $a)
    @if($a['count'] > 0)
        <form hidden id="line-unbind-{{ $a['id'] }}" method="post" action="{{ route('ppb.line-analysts.unbind', $a['id']) }}"
              onsubmit="return confirm('確定解除此分析師的 LINE 綁定？原 LINE 將回到待綁定清單，歷史紀錄會保留。')">
            @csrf
            <input type="hidden" name="revision_token" value="{{ $a['revision'] }}">
            <input type="hidden" name="confirm" value="1">
        </form>
    @endif
@endforeach

<dialog id="line-dialog" aria-labelledby="line-dialog-title">
    <h2 class="card-title" id="line-dialog-title"></h2>
    <form method="post">
        @csrf
        @if(count($linePending['choices']))
            <input type="hidden" name="analyst_id">
            <input type="hidden" name="revision_token">
            <input type="hidden" name="contact_revision">
            <input type="hidden" name="confirm" value="1">
            <label>待綁定 LINE
                <select class="field" name="contact_id" required>
                    <option value="">請選擇</option>
                    @foreach($linePending['choices'] as $contact)
                        <option value="{{ $contact['id'] }}" data-version="{{ $contact['version'] }}"
                                data-bind="{{ route('ppb.line-analysts.bind', $contact['id']) }}">{{ $contact['name'] ?: '名稱未取得' }} {{ $contact['masked_id'] }}</option>
                    @endforeach
                </select>
            </label>
        @else
            <p>目前沒有待綁定 LINE，請先私訊官方帳號</p>
        @endif
        <div class="line-actions">
            <button class="action" type="button" onclick="this.closest('dialog').close()">取消</button>
            @if(count($linePending['choices']))
                <button class="action" type="submit" @disabled($blocked)>綁定</button>
            @endif
        </div>
    </form>
</dialog>
<script>
(() => {
    const dialog = document.getElementById('line-dialog');
    const form = dialog.querySelector('form');
    const submit = form.querySelector('button[type="submit"]');
    let target;
    document.querySelectorAll('button[aria-controls="line-dialog"]').forEach(button => {
        button.addEventListener('click', () => {
            target = button.dataset;
            form.reset();
            dialog.querySelector('h2').textContent = button.textContent + ' #' + target.analyst + ' ' + target.name;
            if (submit) submit.textContent = button.textContent;
            dialog.showModal();
        });
    });
    form.addEventListener('submit', event => {
        if (!submit || !target || (target.swap && !confirm('確定換綁？原 LINE 將回到待綁定清單，歷史紀錄會保留。'))) {
            event.preventDefault();
            return;
        }
        const fields = form.elements;
        const contact = fields.contact_id.selectedOptions[0].dataset;
        form.action = target.swap || contact.bind;
        fields.analyst_id.value = target.analyst;
        fields.revision_token.value = target.revision || contact.version;
        fields.contact_revision.value = contact.version;
    });
})();
</script>
