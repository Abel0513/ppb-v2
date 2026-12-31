<?php
declare(strict_types=1);
namespace App\Services\Ppb\Evaluation;

/** Exact source selectors, kept separate from the already verified arithmetic. */
final class LegacyMonthSelector
{
    private const SUBSTITUTE_PAY_START_MONTH = '2026-12';

    public function select(array $rows, string $subjectKey, string $month, array $schedules): array
    {
        if (!preg_match('/^[12][0-9]{3}-(0[1-9]|1[0-2])$/D',$month)) throw new \InvalidArgumentException('Invalid month.');
        $out=array_fill_keys(['rated','cache_update','absences','settled_view','settled_rating','regular','bonus','salary_short','salary_long','records'],[]);
        foreach($rows as $p){
            if(substr($p['recommended_time'],0,7)!==$month)continue;
            $own=$p['_author_key']===$subjectKey;$absence=($p['_absence_key']??null)===$subjectKey;
            $nonSub=$p['_is_substitution']===false;$long=$p['is_long']!==null&&(int)$p['is_long']===1;$short=$p['is_long']!==null&&(int)$p['is_long']===0;
            $bonus=$p['is_bonus']!==null&&(int)$p['is_bonus']===1;$regular=$p['is_bonus']!==null&&(int)$p['is_bonus']===0;
            $resolved=in_array((int)$p['is_win'],[1,2],true);
            if($absence&&$regular)$out['absences'][]=$p;
            if(!$own)continue;
            $out['records'][]=$p;
            if((float)$p['score_delivery_time']>0){
                $out['cache_update'][]=$p;
                if($resolved&&$short&&$nonSub)$out['rated'][]=$p;
            }
            if($resolved&&$short&&$regular){
                $out['settled_view'][]=$p;
                if($nonSub){$out['settled_rating'][]=$p;$out['regular'][]=$p;}
            }
            if($resolved&&$bonus&&$nonSub)$out['bonus'][]=$p;
            if(isset($schedules[$p['_schedule_key']])){
                if($long)$out['salary_long'][]=$p;
                elseif ($short && $resolved && ($nonSub || ($month >= self::SUBSTITUTE_PAY_START_MONTH && $p['_is_substitution'] === true))) {
                    // The author check above excludes the original owner's absence copy.
                    $out['salary_short'][] = $p;
                }
            }
        }
        return $out;
    }

    public function legacyRows(array $snapshot): array
    {
        $rows=[];
        foreach($snapshot['picks'] as $values){
            if(count($values)!==count($snapshot['pick_columns']))throw new \RuntimeException('SOURCE_MATRIX_INCOMPLETE');
            $p=array_combine($snapshot['pick_columns'],$values);
            $p['_source_type']='legacy';$p['_source_id']=(int)$p['id'];
            $p['_author_key']='legacy:'.(int)$p['analyst_name'];
            $p['_is_substitution']=$p['is_substitute']===null?null:(int)$p['is_substitute']!==0;
            $p['_absence_key']=(int)$p['is_substitute']>1?'legacy:'.(int)$p['is_substitute']:null;
            $p['_schedule_key']=$p['gid']===null?'legacy:missing':'legacy:'.(int)$p['gid'];$rows[]=$p;
        }
        return $rows;
    }
}
