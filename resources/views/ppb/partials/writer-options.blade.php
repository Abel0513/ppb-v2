@foreach($analysts as $analyst)
    @continue(!($analyst->schedule_visible ?? true) && (int)$analyst->id !== (int)$assignedId)
    <option data-analyst-label="{{ $analyst->display_name ?: $analyst->name }}" value="{{ $analyst->id }}" @selected((string)$selectedId === (string)$analyst->id)>{{ $analyst->display_name ?: $analyst->name }}{{ isset($absences[$analyst->id]) ? ' ( 當月曠職'.$absences[$analyst->id].'場 )' : '' }}</option>
@endforeach
