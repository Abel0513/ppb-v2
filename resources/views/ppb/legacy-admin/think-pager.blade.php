{{-- ThinkPHP Page theme %FIRST% %UP_PAGE% %LINK_PAGE% %DOWN_PAGE% %END% (rollPage 10): « ‹ numbers › ». --}}
@php $window=(new \App\Services\Ppb\PublicPages\ThinkPageWindow)->build($paginator->lastPage(),$paginator->currentPage(),$paginator->total()>0); @endphp
<div class="pagination-bar">
  <div class="pagination-info">共 {{ $count ?? $paginator->total() }} {{ $unit ?? '筆' }} / 第 {{ $paginator->currentPage() }} 頁</div>
  <div class="pagination-wrap">
  {{-- ThinkPHP Page::show() wraps its links in a plain div inside .pagination-wrap. --}}
  <div class="pagination-links">
  @foreach(['first'=>'«','previous'=>'‹'] as $key=>$label)@if($window[$key])<a href="{{ $paginator->url($window[$key]) }}">{{ $label }}</a>@endif @endforeach
  @foreach($window['numbers'] as $n)@if($n===$window['current'])<span class="current">{{ $n }}</span>@else<a href="{{ $paginator->url($n) }}">{{ $n }}</a>@endif @endforeach
  @foreach(['next'=>'›','last'=>'»'] as $key=>$label)@if($window[$key])<a href="{{ $paginator->url($window[$key]) }}">{{ $label }}</a>@endif @endforeach
  </div>
  </div>
</div>
