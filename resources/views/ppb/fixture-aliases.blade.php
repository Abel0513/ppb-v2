@extends('ppb.layout')
@section('title','隊名別名')
@section('body')
<div class="admin-layout">@include('ppb.partials.sidebar')
<div class="admin-main">@include('ppb.partials.topbar')
<main class="admin-content"><div class="admin-content-inner">
@if(session('status'))<p class="notice">{{ session('status') }}</p>@endif
@if($errors->any())<p class="error">{{ $errors->first() }}</p>@endif
<section class="card">
<h2>隊名別名</h2>
<p>對照限同球種、同聯盟，主客隊與開賽時間仍須符合。若要更改，請先移除舊對照。</p>
<form method="post" action="{{ route('ppb.aliases.save') }}" style="display:flex;gap:12px;align-items:end;flex-wrap:wrap">@csrf
@foreach(['sport'=>'球種','league'=>'聯盟','alias'=>'別名','canonical'=>'標準隊名'] as $key=>$label)
<label>{{ $label }}<input class="field" name="{{ $key }}" value="{{ old($key) }}" required></label>
@endforeach
<button class="btn">新增對照</button></form>
<div style="overflow:auto"><table><thead><tr><th>球種</th><th>聯盟</th><th>別名</th><th>標準隊名</th><th>操作</th></tr></thead><tbody>
@foreach($aliases as $a)
<tr><td>{{ $a->sport }}</td><td>{{ $a->league }}</td><td>{{ $a->alias }}</td><td>{{ $a->canonical }}</td>
<td><form method="post" action="{{ route('ppb.aliases.delete',$a->id) }}" onsubmit="return confirm('確認移除此對照？')">@csrf @method('DELETE')<button class="btn">移除</button></form></td></tr>
@endforeach
</tbody></table></div>
<h2>待人工確認</h2>
@forelse($pending as $entry)
@php($game=json_decode($entry->event_json,true))
<p>{{ $game['sport'] }} · {{ $game['league'] }} · {{ $game['away'] }} @ {{ $game['home'] }} · {{ $game['start'] }} UTC · {{ $entry->reason }}</p>
@empty
<p>目前沒有待確認項目</p>
@endforelse
{{ $pending->links() }}
</section></div></main></div></div>
@endsection
