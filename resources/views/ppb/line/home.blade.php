<!DOCTYPE html>
<html lang="zh-Hant"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex,nofollow"><meta name="csrf-token" content="{{ csrf_token() }}">
<title>CSDA 分析師工作台</title>@include('ppb.partials.favicon')
<link rel="stylesheet" href="https://maxcdn.bootstrapcdn.com/font-awesome/4.7.0/css/font-awesome.min.css">
<link rel="stylesheet" href="{{ asset('assets/ppb/workbench-legacy.css') }}?v=20261213">
</head>
<body data-assigned-upload-url="{{ route('ppb.line.longtext') }}" data-standalone-upload="{{ route('ppb.line.longtext.standalone') }}">
{{-- dashboard.tpl:723-770; POST logout retains V2 CSRF/session boundary. --}}
<nav class="top-navbar">
    <div class="logo-section"><img src="{{ asset('Public/ui/images/LOGO3.png') }}" alt="Logo"><div class="logo-text"><div class="logo-title-zh">中華民國運動彩券發展協會</div><div class="logo-title-en">CHINESE SPORTS LOTTERY DEVELOPMENT ASSOCIATION</div></div></div>
    <div class="user-section"><img src="{{ asset('Public/ui/images/user.png') }}" alt="User"><span class="user-name">{{ $label }}</span><form method="post" action="{{ route('ppb.line.logout') }}">@csrf<button class="logout-btn" type="submit" style="background:none;cursor:pointer"><i class="fa fa-sign-out"></i> 登出</button></form></div>
</nav>
<button class="sidebar-toggle" id="sidebarToggle" onclick="toggleSidebar()" aria-label="收合側欄"><i class="fa fa-chevron-left" id="toggleIcon"></i></button>
<div class="sidebar" id="sidebar"><div class="sidebar-item active" id="nav-page1"><i class="fa fa-calendar si-icon"></i><span class="si-label">我的場次</span></div>@if($hasMultiPage)<div class="sidebar-item" id="nav-page3" onclick="openLongTextModal()" role="button" tabindex="0"><i class="fa fa-file-text si-icon"></i><span class="si-label">長文上傳</span></div>@endif</div>
<div class="main-with-sidebar" id="mainContent"><div class="page-panel active" id="page1"><div class="content-wrap">
@foreach($cards as $card)
@php $game=$card['game'];$date=$game->recommended_at?->timezone('Asia/Taipei');$timeClass=$date?->format('H')==='11'?'time-11':'time-16'; @endphp
<div class="card" id="card_{{ $game->id }}" data-game-id="{{ $game->id }}">
    <div class="card-header"><span class="tag {{ $game->game_type===1?'tag-g':'tag-e' }}">{{ $game->display_code }}</span><span class="date {{ $timeClass }}">{{ $date?->format('m/d') }}({{ $date?['日','一','二','三','四','五','六'][(int)$date->format('w')]:'' }})  {{ $date?->format('H') }}點</span><span class="date {{ $timeClass }}">{{ $game->lotteryNumber() ?: '8888' }}</span><span>{{ $game->matchup_text }}</span>
        <span class="header-recommend">@if($game->play_type===4)推 {{ $game->play_value }}@elseif($game->play_type===5){{ $game->play_value }}@else
推 {{ [1=>'讓分',2=>'不讓分',3=>'大小分',4=>'特殊玩法'][$game->play_type]??'' }} {{ $game->play_type===1&&is_numeric($game->play_value)&&$game->play_value>0&&!str_contains((string)$game->play_value,'+')?'+'.$game->play_value:$game->play_value }}@endif</span>
        <span class="save-status" id="status_{{ $game->id }}" aria-live="polite"></span>
    </div>
    <table class="pick-table"><thead><tr><th>類型</th><th>推薦投注</th><th>分析短文</th></tr></thead><tbody>
    {{-- DSH:807-898: render only my rows; compare verified analyst ID, never display name. --}}
    @foreach(['pick:1','pick:2','pick:3','pick:4','pick:5','bonus:1','long:1'] as $key)
    @php $slot=$card['slots'][$key]??null;$long=$key==='long:1';$bonus=$key==='bonus:1'; @endphp
    @if($slot&&$slot['analyst_id']===$analyst)
    @php $formId='pick_form_'.$slot['assignment_id'];$suffix=$slot['substitute_label']?($bonus?'('.$slot['substitute_label'].'代)':'( 代'.$slot['substitute_label'].' )'):''; @endphp
    <tr data-slot="{{ $key }}" data-assignment-id="{{ $slot['assignment_id'] }}"><td data-label="類型"><span class="type-badge {{ $long?'analysis':($bonus?'bonus':'') }}">{{ $long?'分析文':($bonus?'BONUS':'推薦＋短文') }}</span></td>
    @if($slot['locked']??false)
        <td colspan="2">已曠職，上稿已鎖定。</td>
    @elseif($long)
        <td data-label="推薦投注">@if($slot['editable'])<button class="upload-btn" data-long-upload data-pick-id="{{ $slot['assignment_id'] }}" data-revision="{{ $slot['revision_token'] }}" data-matchup="{{ $game->matchup_text }}"><i class="fa fa-upload"></i> 上傳分析文</button>@else—@endif</td>
        <td data-label="分析短文">@if(preg_match('~^https?://~i',$slot['recommend']))<a class="analysis-link" href="{{ $slot['recommend'] }}" target="_blank" rel="noopener noreferrer">{{ $slot['recommend'] }}</a>@else—@endif</td>
    @elseif($slot['editable'])
        <td data-label="推薦投注"><input class="input-field" type="text" name="recommend_pick" form="{{ $formId }}" data-pick="{{ $slot['assignment_id'] }}" data-card="{{ $game->id }}" data-field="recommend_pick" value="{{ $slot['recommend'] }}">@if($suffix)<span class="substitute-note">{{ $suffix }}</span>@endif</td>
        <td data-label="分析短文"><form data-workbench-autosave id="{{ $formId }}" data-revision="{{ $slot['revision_token'] }}" data-card="{{ $game->id }}" data-pick-id="{{ $slot['assignment_id'] }}" action="{{ route('ppb.line.upload.autosave') }}" method="post">@csrf<input class="input-field" type="text" name="short_analysis" data-pick="{{ $slot['assignment_id'] }}" data-card="{{ $game->id }}" data-field="short_analysis" value="{{ $slot['analysis'] }}"></form></td>
    @else
        <td data-label="推薦投注"><input class="input-readonly" type="text" readonly value="{{ $slot['recommend'].$suffix }}"></td><td data-label="分析短文"><input class="input-readonly" type="text" readonly value="{{ $slot['analysis'] }}"></td>
    @endif
    </tr>
    @endif
    @endforeach
    </tbody></table>
</div>
@endforeach
<div class="pagination-bar"><div class="pagination-info">共 {{ $total }} 筆 / 第 {{ $page }} 頁</div><div class="pagination-wrap">
@foreach(['first'=>'«','previous'=>'‹'] as $key=>$text)@if($pagination[$key]!==null)<a href="{{ route('ppb.line.home',['p'=>$pagination[$key]]) }}">{{ $text }}</a>@endif
@endforeach
@foreach($pagination['numbers'] as $number)@if($number===$pagination['current'])<span class="current">{{ $number }}</span>@else<a href="{{ route('ppb.line.home',['p'=>$number]) }}">{{ $number }}</a>@endif
@endforeach
@foreach(['next'=>'›','last'=>'»'] as $key=>$text)@if($pagination[$key]!==null)<a href="{{ route('ppb.line.home',['p'=>$pagination[$key]]) }}">{{ $text }}</a>@endif
@endforeach
</div></div>
</div></div></div>
@include('ppb.line.workbench-modals')
<script src="{{ asset('assets/ppb/workbench-autosave.js') }}?v=20261221" defer></script><script src="{{ asset('assets/ppb/workbench-legacy.js') }}?v=20261213c" defer></script>
</body></html>
