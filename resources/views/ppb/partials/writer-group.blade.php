@if(!empty($scheduleTags))
<label class="field-label">群組
    <select class="field" data-writer-group aria-label="{{ $slotLabel }}群組">
        <option value="">全部</option>
        @foreach($scheduleTags as $id => $name)
            <option value="{{ $id }}">{{ $name }}</option>
        @endforeach
    </select>
</label>
@endif
