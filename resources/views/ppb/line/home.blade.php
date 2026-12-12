<!doctype html>
<html lang="zh-Hant"><head>
    @include('ppb.partials.favicon')<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>分析師工作台</title><link rel="stylesheet" href="{{ asset('assets/ppb/ppb-line-portal.css') }}"></head>
<body><div class="page"><h1>分析師工作台</h1><p>已登入：{{ $label }}</p>
<nav>@foreach(['schedule'=>'班表查詢','upload'=>'短文+推薦上傳','longtext'=>'分析文上傳','stats'=>'個人戰績'] as $key=>$title)<a href="{{ route('ppb.line.liff.'.$key) }}">{{ $title }}</a> @endforeach</nav>
{{-- D18 / ULF:198-423,204,209-211,257-264,291-311; DSH:807-890 --}}
@forelse($cards as $card)
<article class="card" data-game-id="{{ $card['game']->id }}"><h2>{{ $card['game']->display_code }} {{ $card['game']->recommended_at?->timezone('Asia/Taipei')->format('n/j H:i') }}</h2><p class="matchup">{{ $card['game']->matchup_text }}</p>
@foreach(['pick:1'=>'一般 1','pick:2'=>'一般 2','pick:3'=>'一般 3','pick:4'=>'一般 4','pick:5'=>'一般 5','bonus:1'=>'BONUS','long:1'=>'長文'] as $key=>$title)
@php $slot=$card['slots'][$key]??null;$long=$key==='long:1';$mine=$slot&&$slot['analyst_id']===$analyst;$editable=$page===1&&$mine&&!$long; @endphp
<section data-slot="{{ $key }}" @if($slot)data-assignment-id="{{ $slot['assignment_id'] }}"@endif><h3>{{ $title }}：{{ $slot['name']??'尚未指派' }}</h3>
@if($editable)
<form data-workbench-autosave data-pick-id="{{ $slot['assignment_id'] }}" action="{{ route('ppb.line.upload.autosave') }}" method="post">@csrf
<label>推薦投注<input type="text" class="field" name="recommend_pick" maxlength="3000" value="{{ $slot['recommend'] }}"></label>
@if($slot['substitute_label'])<span class="substitute-note">( 代{{ $slot['substitute_label'] }} )</span>@endif
<label>分析短文<textarea name="short_analysis" maxlength="60000">{{ $slot['analysis'] }}</textarea></label><p data-save-status aria-live="polite"></p></form>
@else
<p class="pick-value preserve-text">{{ $slot['recommend']??'' }}@if($slot&&$slot['substitute_label']) ( 代{{ $slot['substitute_label'] }} )@endif</p><p class="pick-value preserve-text">{{ $slot['analysis']??'' }}</p>
@endif
@if($long&&$mine)<a href="{{ route('ppb.line.liff.longtext',['pick_id'=>$slot['assignment_id']]) }}" data-long-upload>上傳長文</a>@endif
</section>
@endforeach
{{-- Additional retained long slots stay read-only too; no arbitrary choice among distinct assignments. --}}
@foreach($card['slots'] as $extraKey=>$extra)
@if(str_starts_with($extraKey,'long:')&&$extraKey!=='long:1')
<section data-slot="{{ $extraKey }}" data-assignment-id="{{ $extra['assignment_id'] }}"><h3>長文：{{ $extra['name'] }}</h3><p class="preserve-text">{{ $extra['recommend'] }}</p><p class="preserve-text">{{ $extra['analysis'] }}</p>
@if($extra['analyst_id']===$analyst)<a href="{{ route('ppb.line.liff.longtext',['pick_id'=>$extra['assignment_id']]) }}" data-long-upload>上傳長文</a>@endif</section>
@endif
@endforeach
</article>
@empty<p class="empty">目前沒有安排您的班次。</p>@endforelse
<nav aria-label="班表分頁">@if($page>1)<a href="{{ route('ppb.line.liff.analyst',['page'=>$page-1]) }}">上一頁</a>@endif <span>第 {{ $page }} / {{ $pages }} 頁</span> @if($page<$pages)<a href="{{ route('ppb.line.liff.analyst',['page'=>$page+1]) }}">下一頁</a>@endif</nav>
<dialog id="long-upload-dialog"><button type="button" data-close-long>關閉</button><iframe title="長文上傳" style="width:85vw;height:80vh;border:0" src="about:blank"></iframe></dialog>
<form method="post" action="{{ route('ppb.line.logout') }}">@csrf<button type="submit">登出</button></form>
</div><script src="{{ asset('assets/ppb/workbench-autosave.js') }}" defer></script></body></html>
