<nav class="staff-tabs" aria-label="人員類別">
@foreach(['analyst'=>'分析師']+\App\Services\Ppb\StaffPayroll::TYPES as $key=>$label)
<a href="{{ route('ppb.analysts.index',['category'=>$key]) }}" @if($category===$key) aria-current="page" @endif>{{ $label }}</a>
@endforeach
</nav>
