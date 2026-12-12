<?php
namespace App\Services\Ppb\Evaluation;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Presentation adapter for ADM analyststats: no persistence, no new arithmetic. */
final class LegacyEvaluationPage
{
    public function records(array $report):array
    {
        $out=[];$today=CarbonImmutable::now('Asia/Taipei')->endOfDay()->format('Y-m-d H:i:s');
        $selected=$report['current']['selected'];
        $rows=array_filter($selected['records'],fn($p)=>(int)$p['is_long']===1?$p['recommended_time']<=$today:in_array((int)$p['is_win'],[1,2],true));
        foreach($selected['absences'] as $p)$rows[]=$p+['_page_absent'=>true];
        usort($rows,fn($a,$b)=>$a['recommended_time']<=>$b['recommended_time']);
        foreach($rows as $p){
            $game=null;$key=$p['_schedule_key'];
            if(str_starts_with($key,'legacy:')){
                $gid=(int)substr($key,7);
                $games=DB::table('ppb_games')->whereRaw((DB::getDriverName()==='sqlite'?"json_extract(CASE WHEN json_valid(notes) THEN notes ELSE '{}' END, '$.legacy_source_schedule_id') = ?":"CASE WHEN JSON_VALID(notes) THEN JSON_UNQUOTE(JSON_EXTRACT(notes, '$.legacy_source_schedule_id')) ELSE NULL END = ?"),[$gid])->get();
                if($games->count()===1)$game=$games->first();
            }elseif(str_starts_with($key,'v2:'))$game=DB::table('ppb_games')->where('id',(int)substr($key,3))->first();
            $content=$p['_source_type']==='legacy'?DB::table('ppb_legacy_pick_contents')->where('source_pick_id',$p['_source_id'])->first():DB::table('ppb_submissions')->where('id',$p['_source_id'])->first();
            $score=array_sum((new LegacyScheduleCalculator)->recordSections($p));
            // 待查證：賽事編號來源 — only the pre-cutover fallback. Stored legacy values always win.
            $out[]=array_replace($p,['id'=>$p['_source_type'].':'.$p['_source_id'],'game_id'=>LegacyPickGameCode::stored($p)??($p['_game_code']??''),'game_code_unverified'=>$p['_source_type']==='legacy'&&LegacyPickGameCode::stored($p)===null,'date'=>CarbonImmutable::parse($p['recommended_time'],'Asia/Taipei')->format('m/d').'('.['日','一','二','三','四','五','六'][CarbonImmutable::parse($p['recommended_time'],'Asia/Taipei')->dayOfWeek].')',
                'matchup'=>$game?->matchup_text??'-','recommend_pick'=>$content?->recommend_pick??'','is_substitute'=>(int)(bool)$p['_is_substitution'],'is_absent'=>isset($p['_page_absent']),'total_score'=>$score>0?$score:null,'is_win'=>isset($p['_page_absent'])?2:$p['is_win']]);
        }
        return $out;
    }
    public function data(array $report):array
    {
        $subject=$report['subject'];$performance=$report['current']['performance'];
        $stats=fn($r)=>['rate'=>$r['rate'],'win'=>$r['wins'],'lose'=>$r['losses']];
        $streak=$performance['streak'];$type=$streak['outcome']===1?'win':($streak['outcome']===2?'lose':'none');
        return ['report'=>$report,'analyst'=>['id'=>$subject['type'].':'.$subject['id'],'analyst_name'=>$subject['label'],'analyst_level_text'=>($subject['analyst_level']??null)==0?'新銳運彩分析師':'資深運彩分析師'],
            'rankImage'=>'/Public/ui/images/rank_'.([0=>'c',1=>'b',2=>'a',3=>'s'][$subject['rating_level']??-1]??'c').'.png',
            'currentMonth'=>$report['month'],'monthStats'=>$stats($performance['month']),'recent10Stats'=>$stats($performance['recent10']),'bonusStats'=>$stats($performance['bonus']),
            'streakStats'=>['type'=>$type,'text'=>$streak['count']?($streak['count'].'連'.($type==='win'?'勝':'敗')):'無資料'],
            'totalStats'=>['total'=>$report['current']['counts']['regular']],'totalEvaluationScore'=>$report['current']['view']['total_score'],
            'evaluation'=>array_replace($report['manual'],$report['current']['view']),'gameRecords'=>$this->records($report)];
    }
}
