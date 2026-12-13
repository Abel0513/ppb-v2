<!DOCTYPE html>
<html>
<head>
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta charset="utf-8" />
<title>分析師輪值表</title>
@include('ppb.partials.favicon')
<style>{!! file_get_contents(resource_path('views/ppb/public/rotation-old.css')) !!}</style>
</head>
<body>
<!-- 搜尋：shift.tpl:745-765, isAdmin=false -->
<form class="card search-card" method="get" onsubmit="this.p.value=1;">
    <input type="hidden" name="p" value="1">
    <div class="search-row-horizontal">
        <div class="search-field-horizontal">
            <span class="search-label">賽事編號</span>
            <input type="text" name="match_no" placeholder="例如：G31">
        </div>
        <div class="search-field-horizontal">
            <span class="search-label">日期</span>
            <input type="text" name="match_date"
                   placeholder="賽事推薦時間"
                   onfocus="this.type='date'"
                   onblur="if(!this.value)this.type='text'">
        </div>
        <button type="submit" class="search-btn">搜尋</button>
    </div>
</form>
@foreach($cards as $card)
@php
$g=$card['game'];$time=$g->recommended_at?->copy()->tz('Asia/Taipei');$timeClass=$time?->format('H')==='11'?'time-11':'time-16';
$dateText=$time?$time->format('m/d').'('.['日','一','二','三','四','五','六'][$time->dayOfWeek].')':'';
$number=$g->lotteryNumber();$number=empty($number)?'8888':$number;
$play=(string)$g->play_value;$typeLabel=[0=>'',1=>'讓分',2=>'不讓分',3=>'大小分',4=>'特殊玩法'][$g->play_type??0]??'';
if((int)$g->play_type===1&&is_numeric($play)&&(float)$play>0&&!str_contains($play,'+'))$play='+'.$play;
$playText=match((int)$g->play_type){4=>'推 '.$play,5=>$play,default=>'推 '.$typeLabel.' '.$play};
// E: existing legacyPrediction contract, only when no supported play type; never repair data.
$legacyPrediction=$g->legacyPrediction();
if(!in_array((int)$g->play_type,[1,2,3,4,5],true)&&$legacyPrediction!==null&&$legacyPrediction!=='')$playText=$legacyPrediction;
$reviewer=$card['reviewer'];$reviewerName=$reviewer?($reviewer->display_name?:$reviewer->name):'';$rc=$card['reviewerColors'];
$gameInfo=($time?->format('Y/m/d H:i')??'').' ｜ '.$typeLabel.' '.$g->play_value;
@endphp
<div class="card" data-game-id="{{ $g->id }}">
    <!-- 桌機版：shift.tpl:772-804 -->
    <div class="desktop-header">
        <div class="card-header">
            <span class="tag {{ $g->game_type===1?'tag-g':'tag-e' }}">{{ $g->display_code }}</span>
            <span class="date {{ $timeClass }}">{{ $dateText }}  {{ $time?->format('H') }}點</span>
            <span class="date {{ $timeClass }}">{{ $number }}</span>
            <span>{{ $g->matchup_text }}</span>
            <div class="win-legend">
                <span class="legend-item legend-win">&nbsp;勝&nbsp;</span>
                <span class="legend-item legend-lose">&nbsp;敗&nbsp;</span>
                <span class="legend-item legend-pending">未結算</span>
            </div>
            @if($reviewerName!=='')
            <span style="font-size: 15px; font-weight: 800; color: #666; margin-right: 4px;">核稿:</span>
            <span style="background: {{ $rc['background']??'#f0f0f0' }}; color: {{ $rc['color']??'#333' }}; padding: 4px 12px; border-radius: 4px; font-size: 14px; font-weight: 600; border: 1px solid #ddd;">
                {{ $reviewerName }}
            </span>
            @endif
        </div>
    </div>
    <!-- 手機版：shift.tpl:815-864 -->
    <div class="mobile-header">
        <div class="row1">
            <span class="tag {{ $g->game_type===1?'tag-g':'tag-e' }}">{{ $g->display_code }}</span>
            <span class="date {{ $timeClass }}">{{ $dateText }} {{ $time?->format('H') }}點</span>
            <span class="date {{ $timeClass }}">{{ $number }}</span>
        </div>
        <div class="row2">
            <div class="mobile-matchup">{{ $g->matchup_text }}</div>
            <div class="win-legend">
                <span class="legend-item legend-win">勝</span>
                <span class="legend-item legend-lose">敗</span>
                <span class="legend-item legend-pending">未結算</span>
            </div>
        </div>
        @if($reviewerName!=='')
        <div class="mobile-reviewer">
            <span style="font-size: 15px; font-weight: 800; color: #666; margin-right: 4px;">核稿:</span>
            <span style="background: {{ $rc['background']??'#f0f0f0' }}; color: {{ $rc['color']??'#333' }}; padding: 4px 12px; border-radius: 4px; font-size: 14px; font-weight: 600; border: 1px solid #ddd;">
                {{ $reviewerName }}
            </span>
        </div>
        @endif
    </div>
    <div class="prediction">{{ $playText }}</div>
    @foreach(array_slice($card['ordered'],0,6) as $index=>$slot)
    @php
    $bonus=$index===5;$recommend=(string)($slot['recommend']??'');$sub=$slot['substitute_label']??'';
    $recommend=\App\Services\Ppb\PublicPages\AnalystRotation::recommendation($recommend,$sub,$bonus);
    @endphp
    <div class="recommend-line">
        <div class="recommend-line-row1">
            <div class="label-box {{ $bonus?'label-bouns ':'' }}{{ !empty($sub)?'label-substitute':'' }}">{{ $bonus?'BONUS':'推薦＋短文' }}</div>
            <div class="analyst-name" style="background: {{ $slot['colors']['background']??'#e8f1ff' }}; color: {{ $slot['colors']['color']??'#1e4fa3' }};"
                 data-analyst-name="{{ $slot['name']??'' }}"
                 data-recommend="{{ $recommend }}"
                 data-game-id="{{ $g->display_code }}"
                 data-matchup="{{ $g->matchup_text }}"
                 data-game-info="{{ $gameInfo }}"
                 data-type="{{ $bonus?'bonus':'short' }}">{{ $slot['name']??'' }}</div>
        </div>
        <div class="analyst-recommend is-win-{{ $slot['win']??0 }}">{{ empty($recommend)?'尚未推薦':$recommend }}</div>
        <div class="note-inline">{{ empty($slot['analysis'])?'分析內容…':$slot['analysis'] }}</div>
    </div>
    @endforeach
    @if(isset($card['ordered'][6]))
    @php
    $slot=$card['ordered'][6];
    @endphp
    <div class="recommend-line recommend-line-analysis">
        <div class="recommend-line-row1">
            <div class="label-box label-analysis">分析文</div>
            <div class="analyst-name"
                 data-analyst-name="{{ $slot['name'] }}"
                 data-type="long"
                 style="background: {{ $slot['colors']['background']??'#e8f1ff' }}; color: {{ $slot['colors']['color']??'#1e4fa3' }};">{{ $slot['name'] }}</div>
        </div>
        <div class="note-inline-full">
            @if(preg_match('~^https?://~i',(string)$slot['recommend']))
                <a href="{{ $slot['recommend'] }}" target="_blank" rel="noopener noreferrer">{{ $slot['recommend'] }}</a>
            @else
                分析文網址…
            @endif
        </div>
    </div>
    @endif
</div>
@endforeach
@php
$pagination=app(\App\Services\Ppb\PublicPages\ThinkPageWindow::class)->build($pages,$page,$total>0);
$link=fn($class,$target,$text)=>'<a class="'.$class.'" href="'.e(route('ppb.public.rotation',array_merge($data,['p'=>$target]))).'">'.$text.'</a>';
$numbers='';foreach($pagination['numbers'] as $n)$numbers.=$n===$pagination['current']?'<span class="current">'.$n.'</span>':$link('num',$n,$n);
$parts=[$pagination['first']!==null?$link('first',$pagination['first'],'«'):'',$pagination['previous']!==null?$link('prev',$pagination['previous'],'‹'):'',$numbers,$pagination['next']!==null?$link('next',$pagination['next'],'›'):'',$pagination['last']!==null?$link('end',$pagination['last'],'»'):''];
// D: owner GET probes for r<=0. Think\Page constructor clamps only pagination's nowPage to 1.
if($size<=0){$parts=[];if($size===0)$parts=[max(1,$page)===1?'<span class="current">1</span>':$link('prev',$page-1,'‹')];}
@endphp
<div class="pagination-bar">
    <div class="pagination-info">
        共 {{ $total }} 筆 / 第 {{ $page }} 頁
    </div>
    <div class="pagination-wrap">{!! $total>0?'<div>'.implode(' ',$parts).'</div>':'' !!}</div>
</div>
<script>
function adjustOverflowFontSize() {
    document.querySelectorAll('.analyst-name').forEach(function(element) {
        var text = element.textContent || element.innerText;
        var textLength = text.length;

        if (window.innerWidth <= 640) {
            if (textLength <= 6) {
                element.style.fontSize = '12px';
            } else {
                element.style.fontSize = '11px';
            }
        } else {
            if (textLength <= 6) {
                element.style.fontSize = '14px';
            } else {
                element.style.fontSize = '11px';
            }
        }
    });
}

document.addEventListener('DOMContentLoaded', adjustOverflowFontSize);
window.addEventListener('load', adjustOverflowFontSize);
window.addEventListener('resize', adjustOverflowFontSize);
</script>
</body>
</html>