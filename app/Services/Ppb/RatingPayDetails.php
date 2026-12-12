<?php
namespace App\Services\Ppb;

use App\Services\Ppb\Evaluation\LegacyRatingCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Read-only rows from the same report that supplies the table. No salary formula copy. */
final class RatingPayDetails
{
    public function __construct(private LegacyRatingCalculator $pay) {}
    private static function game(array $row):?object
    {
        $key=$row['_schedule_key']??'';if(!preg_match('/^(v2|legacy):[1-9][0-9]*$/D',$key))return null;
        if(str_starts_with($key,'v2:'))return DB::table('ppb_games')->where('id',(int)substr($key,3))->first();
        $matches=DB::table('ppb_games')->where('notes','like','%"legacy_source_schedule_id"%')->get()->filter(fn($g)=>(int)(json_decode($g->notes,true)['legacy_source_schedule_id']??0)===(int)substr($key,7));
        return $matches->count()===1?$matches->first():null;
    }
    public static function gameNo(array $row):string
    {
        if(isset($row['_game_code']))return $row['_game_code'];
        $game=self::game($row);return $game?((int)$game->game_type===1?'G':'E').$game->game_number:'—';
    }
    private function date(?string $value):string {return $value?CarbonImmutable::parse($value,'Asia/Taipei')->format('m/d'):'—';}
    private function matchup(array $row):string
    {
        $game=self::game($row);if(!$game)return '—';
        return $game->matchup_text?:($game->away_team&&$game->home_team?$game->away_team.'@'.$game->home_team:'—');
    }
    public function build(array $report,string $kind,string $month,string $name):array
    {
        $current=$report['current'];$meta=$report['_pay_details'];$rows=[];$salary=$current['salary'];
        if($kind==='short'){
            $picks=$current['selected']['salary_short'];usort($picks,fn($a,$b)=>$a['recommended_time']<=>$b['recommended_time']);
            foreach($picks as $p){$market=(int)$meta['schedules'][$p['_schedule_key']]['market_type'];$bonus=(int)$p['is_bonus'];$win=(int)$p['is_win'];$level=$current['level'];
                $base=$this->pay->shortPickPay($level,$market,$bonus,2);$amount=$this->pay->shortPickPay($level,$market,$bonus,$win);
                $rows[]=['gameNo'=>self::gameNo($p).($bonus===1?' BONUS':''),'gameDate'=>$this->date($p['recommended_time']),'matchup'=>$this->matchup($p),'type'=>$market===2?'三路盤':'兩路盤','result'=>$win===1?'勝':'敗','ratingLevel'=>$level??2,'ratingText'=>['C','B','A','S'][$level??2],'basePay'=>$base,'targetPay'=>$amount-$base,'pay'=>$amount];
            }$total=$salary['short'];
        }elseif($kind==='long'){
            $picks=$current['selected']['salary_long'];usort($picks,fn($a,$b)=>$a['recommended_time']<=>$b['recommended_time']);
            foreach($picks as $p)$rows[]=['gameNo'=>self::gameNo($p),'gameDate'=>$this->date($p['recommended_time']),'matchup'=>$this->matchup($p),'pay'=>$this->pay->longPickPay(1)];$total=$salary['long'];
        }elseif($kind==='absence'){
            $deductions=$this->pay->attendanceDeductions(array_map(fn($a)=>(int)$a['attendance_status'],$meta['attendance']));
            foreach($meta['attendance'] as $i=>$a){$p=['_schedule_key'=>$a['_detail_schedule_key']??'missing'];$s=$meta['schedules'][$p['_schedule_key']]??[];if(isset($s['_game_code'])||isset($s['_display_code']))$p['_game_code']=$s['_game_code']??$s['_display_code'];
                $rows[]=['date'=>$this->date($a['recommended_time']),'gameNo'=>self::gameNo($p),'matchup'=>$this->matchup($p),'type'=>(int)$a['attendance_status']===1?'遲到':'曠職','deductAmount'=>$deductions['deductions'][$i]];
            }
            if($deductions['lateTotal']!==$salary['late']||$deductions['absentTotal']!==$salary['absent'])throw new \RuntimeException('PAY_DETAILS_TOTAL_MISMATCH');
            return ['code'=>1,'month'=>$month,'analyst'=>$name,'lateTotal'=>$salary['late'],'absentTotal'=>$salary['absent'],'totalPay'=>$salary['late']+$salary['absent'],'rows'=>$rows];
        }else{
            $videos=array_values(array_filter($meta['videos'],fn($v)=>!$v['cancelled']));
            // Legacy bridge has counts only; do not guess which snapshot cards were counted twice.
            if(isset($meta['native_video_count'])&&count($videos)!==$meta['native_video_count'])$videos=[];
            foreach($videos as $v)$rows[]=['date'=>CarbonImmutable::parse($v['scheduled_at'],'UTC')->tz('Asia/Taipei')->format('m/d'),'week'=>isset($v['week_no'])?([1=>'第一周',2=>'第二周',3=>'第三周',4=>'第四周',5=>'第五周'][$v['week_no']]??''):'','pay'=>$this->pay->videoPay(1)];
            while(count($rows)<intdiv($salary['video'],400))$rows[]=['date'=>'—','week'=>'—','pay'=>$this->pay->videoPay(1)];$total=$salary['video'];
        }
        if(array_sum(array_column($rows,'pay'))!==$total)throw new \RuntimeException('PAY_DETAILS_TOTAL_MISMATCH');
        return ['code'=>1,'month'=>$month,'analyst'=>$name,'totalPay'=>$total,'rows'=>$rows];
    }
}
