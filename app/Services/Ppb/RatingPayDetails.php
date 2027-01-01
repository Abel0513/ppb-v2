<?php
namespace App\Services\Ppb;

use App\Services\Ppb\Evaluation\LegacyRatingCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Read-only rows from the same report that supplies the table. No salary formula copy. */
final class RatingPayDetails
{
    public function __construct(private LegacyRatingCalculator $pay) {}
    private array $games=[];
    private function primeGames(array $rows):void
    {
        $native=[];$legacy=[];$this->games=[];
        foreach($rows as $row){$key=$row['_schedule_key']??'';if(!preg_match('/^(v2|legacy):([1-9][0-9]*)$/D',$key,$m))continue;
            $this->games[$key]=null;if($m[1]==='v2')$native[]=(int)$m[2];else $legacy[]=(int)$m[2];}
        if($native)foreach(DB::table('ppb_games')->whereIn('id',array_unique($native))->get() as $game)$this->games['v2:'.$game->id]=$game;
        if($legacy){
            $expression=DB::getDriverName()==='sqlite'?"CAST(json_extract(CASE WHEN json_valid(notes) THEN notes ELSE '{}' END, '$.legacy_source_schedule_id') AS INTEGER)":"CASE WHEN JSON_VALID(notes) THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(notes, '$.legacy_source_schedule_id')) AS UNSIGNED) ELSE NULL END";
            $matches=DB::table('ppb_games')->whereIn(DB::raw($expression),array_unique($legacy))->get()->groupBy(fn($g)=>(int)(json_decode($g->notes,true)['legacy_source_schedule_id']??0));
            foreach($matches as $id=>$games)if($games->count()===1)$this->games['legacy:'.$id]=$games->first();
        }
    }
    private function game(array $row):?object
    {
        $key=$row['_schedule_key']??'';
        if(!array_key_exists($key,$this->games))return null;
        return $this->games[$key];
    }
    public function gameNo(array $row):string
    {
        $stored=\App\Services\Ppb\Evaluation\LegacyPickGameCode::stored($row);if($stored!==null)return $stored;
        // 待查證：賽事編號來源 — retain the existing display until cutover supplies the stored value.
        if(isset($row['_game_code']))return $row['_game_code'];
        $game=$this->game($row);return $game?((int)$game->game_type===1?'G':'E').$game->game_number:'—';
    }
    private function attendanceNumber(array $row,array $schedule):string
    {
        // AnalystRating:768/812 uses schedule.game_id, unlike the manuscript's stored pick.game_id.
        if(isset($schedule['game_id']))return (string)$schedule['game_id'];
        if(isset($schedule['_display_code']))return preg_replace('/^[GE]/','',$schedule['_display_code']);
        $game=$this->game($row);return $game?(string)$game->game_number:'';
    }
    private function date(?string $value):string {return $value?CarbonImmutable::parse($value,'Asia/Taipei')->format('m/d'):'—';}
    private function matchup(array $row):string
    {
        $game=$this->game($row);if(!$game)return '—';
        return $game->matchup_text?:($game->away_team&&$game->home_team?$game->away_team.'@'.$game->home_team:'—');
    }
    public function build(array $report,string $kind,string $month,string $name):array
    {
        $current=$report['current'];$meta=$report['_pay_details'];$rows=[];$salary=$current['salary'];
        $needed=$kind==='absence'?array_map(fn($a)=>['_schedule_key'=>$a['_detail_schedule_key']??'missing'],$meta['attendance']):($kind==='short'?$current['selected']['salary_short']:($kind==='long'?$current['selected']['salary_long']:[]));
        $this->primeGames($needed);

        if($kind==='short'){
            $picks=$current['selected']['salary_short'];usort($picks,fn($a,$b)=>$a['recommended_time']<=>$b['recommended_time']);
            foreach($picks as $p){$market=(int)$meta['schedules'][$p['_schedule_key']]['market_type'];$bonus=(int)$p['is_bonus'];$win=(int)$p['is_win'];$level=$current['level'];
                $base=$this->pay->shortPickPay($level,$market,$bonus,2);$amount=$this->pay->shortPickPay($level,$market,$bonus,$win);
                $gameNo = $this->gameNo($p).($bonus === 1 ? ' BONUS' : '').(!empty($p['_is_substitution']) ? '（代班）' : '');
                $rows[]=['gameNo'=>$gameNo,'gameNoUnverified'=>($p['_source_type']??null)==='legacy'&&\App\Services\Ppb\Evaluation\LegacyPickGameCode::stored($p)===null,'gameDate'=>$this->date($p['recommended_time']),'matchup'=>$this->matchup($p),'type'=>$market===2?'三路盤':'兩路盤','result'=>$win===1?'勝':'敗','ratingLevel'=>$level??2,'ratingText'=>['C','B','A','S'][$level??2],'basePay'=>$base,'targetPay'=>$amount-$base,'pay'=>$amount];
            }$total=$salary['short'];
        }elseif($kind==='long'){
            $picks=$current['selected']['salary_long'];usort($picks,fn($a,$b)=>$a['recommended_time']<=>$b['recommended_time']);
            foreach($picks as $p)$rows[]=['gameNo'=>$this->gameNo($p),'gameNoUnverified'=>($p['_source_type']??null)==='legacy'&&\App\Services\Ppb\Evaluation\LegacyPickGameCode::stored($p)===null,'gameDate'=>$this->date($p['recommended_time']),'matchup'=>$this->matchup($p),'pay'=>$this->pay->longPickPay(1)];$total=$salary['long'];
        }elseif($kind==='absence'){
            $deductions=$this->pay->attendanceDeductions(array_map(fn($a)=>(int)$a['attendance_status'],$meta['attendance']));
            foreach($meta['attendance'] as $i=>$a){$p=['_schedule_key'=>$a['_detail_schedule_key']??'missing'];$s=$meta['schedules'][$p['_schedule_key']]??[];if(isset($s['_game_code'])||isset($s['_display_code']))$p['_game_code']=$s['_game_code']??$s['_display_code'];
                $rows[]=['date'=>$this->date($a['recommended_time']),'gameNo'=>$this->attendanceNumber($p,$s),'matchup'=>$this->matchup($p),'type'=>(int)$a['attendance_status']===1?'遲到':'曠職','deductAmount'=>$deductions['deductions'][$i]];
            }
            if($deductions['lateTotal']!==$salary['late']||$deductions['absentTotal']!==$salary['absent'])throw new \RuntimeException('PAY_DETAILS_TOTAL_MISMATCH');
            return ['code'=>1,'month'=>$month,'analyst'=>$name,'lateTotal'=>$salary['late'],'absentTotal'=>$salary['absent'],'totalPay'=>$salary['late']+$salary['absent'],'rows'=>$rows];
        }else{
            $videos=array_values($meta['videos']);
            // Legacy bridge has counts only; do not guess which snapshot cards were counted twice.
            if(isset($meta['native_video_count'])&&count($videos)!==$meta['native_video_count'])$videos=[];
            foreach($videos as $v)$rows[]=['date'=>CarbonImmutable::parse($v['scheduled_at'],'UTC')->tz('Asia/Taipei')->format('m/d'),'week'=>isset($v['week_no'])?([1=>'第一周',2=>'第二周',3=>'第三周',4=>'第四周',5=>'第五周'][$v['week_no']]??''):'','pay'=>$this->pay->videoPay(1)];
            while(count($rows)<intdiv($salary['video'],400))$rows[]=['date'=>'—','week'=>'—','pay'=>$this->pay->videoPay(1)];$total=$salary['video'];
        }
        if(array_sum(array_column($rows,'pay'))!==$total)throw new \RuntimeException('PAY_DETAILS_TOTAL_MISMATCH');
        return ['code'=>1,'month'=>$month,'analyst'=>$name,'totalPay'=>$total,'rows'=>$rows];
    }
}
