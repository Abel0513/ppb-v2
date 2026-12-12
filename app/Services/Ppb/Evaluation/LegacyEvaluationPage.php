<?php
namespace App\Services\Ppb\Evaluation;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Presentation adapter for ADM analyststats: no persistence, no new arithmetic. */
final class LegacyEvaluationPage
{
    public function records(array $report,array $additionalLongRows=[]):array
    {
        $out=[];$today=CarbonImmutable::now('Asia/Taipei')->endOfDay()->format('Y-m-d H:i:s');$start=$report['month'];
        $start.='-01 00:00:00';$selected=$report['current']['selected'];
        $regular=array_values(array_filter($selected['records'],fn($p)=>$p['is_long']!==null&&(int)$p['is_long']===0&&in_array((int)$p['is_win'],[1,2],true)));
        // ADM:2702–2729; MySQL5.7 rowid input order, independently for A/B/C.
        $regular=LegacyFilesortOrder::sort($regular);
        $long=[];
        // The live selected-month snapshot wins duplicate source identities; later months use available V2/cutover rows.
        foreach(array_merge($selected['records'],$additionalLongRows) as $p){
            if((int)$p['is_long']!==1||$p['recommended_time']<$start||$p['recommended_time']>$today)continue;
            $key=$p['_source_type'].':'.$p['_source_id'];if(!isset($long[$key]))$long[$key]=$p;
        }
        $long=LegacyFilesortOrder::sort(array_values($long));
        $absences=LegacyFilesortOrder::sort(array_map(fn($p)=>$p+['_page_absent'=>true],$selected['absences']));
        // ADM:2738–2743 / PHP-5.6.40 Zend/zend_qsort.c: intentionally UNSTABLE, no secondary key.
        $rows=LegacyPhp56Sort::usort(array_merge($regular,$long,$absences),fn($a,$b)=>$a['recommended_time']<=>$b['recommended_time']);
        [$games,$legacyContents,$nativeContents]=$this->primeRows($rows);
        foreach($rows as $p){
            $game=$games[$p['_schedule_key']]??null;
            $content=($p['_source_type']==='legacy'?$legacyContents:$nativeContents)[$p['_source_id']]??null;
            $stored=$p['_source_type']==='legacy'?($content->legacy_pick_game_code??null):null;
            $score=array_sum((new LegacyScheduleCalculator)->recordSections($p));
            // 待查證：賽事編號來源 — only the pre-cutover fallback. Stored legacy values always win.
            $out[]=array_replace($p,['id'=>$p['_source_type'].':'.$p['_source_id'],'game_id'=>$stored??($p['_game_code']??''),'game_code_unverified'=>$p['_source_type']==='legacy'&&$stored===null,'date'=>CarbonImmutable::parse($p['recommended_time'],'Asia/Taipei')->format('m/d').'('.['日','一','二','三','四','五','六'][CarbonImmutable::parse($p['recommended_time'],'Asia/Taipei')->dayOfWeek].')',
                'matchup'=>$game?->matchup_text??'-','recommend_pick'=>$content?->recommend_pick??'','is_substitute'=>(int)(bool)$p['_is_substitution'],'is_absent'=>isset($p['_page_absent']),'total_score'=>$score>0?$score:null,'is_win'=>isset($p['_page_absent'])?2:$p['is_win']]);
        }
        return $out;
    }
    private function primeRows(array $rows):array
    {
        $nativeGames=$legacyGames=$nativeIds=$legacyIds=[];$games=[];
        foreach($rows as $p){
            if(preg_match('/^(v2|legacy):([1-9][0-9]*)$/D',$p['_schedule_key'],$key)){
                if($key[1]==='legacy')$legacyGames[]=(int)$key[2];else $nativeGames[]=(int)$key[2];
            }
            if($p['_source_type']==='legacy')$legacyIds[]=(int)$p['_source_id'];else $nativeIds[]=(int)$p['_source_id'];
        }
        if($nativeGames)foreach(DB::table('ppb_games')->whereIntegerInRaw('id',array_unique($nativeGames))->get() as $g)$games['v2:'.$g->id]=$g;
        if($legacyGames){
            $expression=DB::getDriverName()==='sqlite'?"CAST(json_extract(CASE WHEN json_valid(notes) THEN notes ELSE '{}' END, '$.legacy_source_schedule_id') AS INTEGER)":"CASE WHEN JSON_VALID(notes) THEN CAST(JSON_UNQUOTE(JSON_EXTRACT(notes, '$.legacy_source_schedule_id')) AS UNSIGNED) ELSE NULL END";
            $matches=DB::table('ppb_games')->whereIn(DB::raw($expression),array_unique($legacyGames))->get()->groupBy(fn($g)=>(int)(json_decode($g->notes,true)['legacy_source_schedule_id']??0));
            foreach($matches as $id=>$group)if($group->count()===1)$games['legacy:'.$id]=$group->first();
        }
        $legacyContents=$legacyIds?DB::table('ppb_legacy_pick_contents')->whereIntegerInRaw('source_pick_id',array_unique($legacyIds))->get()->keyBy('source_pick_id')->all():[];
        $nativeContents=$nativeIds?DB::table('ppb_submissions')->whereIntegerInRaw('id',array_unique($nativeIds))->get()->keyBy('id')->all():[];
        return [$games,$legacyContents,$nativeContents];
    }
    public function data(array $report,array $additionalLongRows=[]):array
    {
        $subject=$report['subject'];$performance=$report['current']['performance'];
        $stats=fn($r)=>['rate'=>$r['rate'],'win'=>$r['wins'],'lose'=>$r['losses']];
        $streak=$performance['streak'];$type=$streak['outcome']===1?'win':($streak['outcome']===2?'lose':'none');
        return ['report'=>$report,'analyst'=>['id'=>$subject['type'].':'.$subject['id'],'analyst_name'=>$subject['label'],'analyst_level_text'=>($subject['analyst_level']??null)==0?'新銳運彩分析師':'資深運彩分析師'],
            'rankImage'=>'/Public/ui/images/rank_'.([0=>'c',1=>'b',2=>'a',3=>'s'][$subject['current_rating_level']??$subject['rating_level']??-1]??'c').'.png',
            'currentMonth'=>$report['month'],'monthStats'=>$stats($performance['month']),'recent10Stats'=>$stats($performance['recent10']),'bonusStats'=>$stats($performance['bonus']),
            'streakStats'=>['type'=>$type,'text'=>$streak['count']?($streak['count'].'連'.($type==='win'?'勝':'敗')):'無資料'],
            'totalStats'=>['total'=>$report['current']['counts']['regular']],'totalEvaluationScore'=>$report['current']['view']['total_score'],
            'evaluation'=>array_replace($report['manual'],$report['current']['view']),'gameRecords'=>$this->records($report,$additionalLongRows)];
    }
}
