<?php
namespace App\Services\Ppb\Evaluation;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Page-only ADM:2699,2711–2719 range. Never changes the selected-month evaluation or reader contract. */
class LegacyEvaluationLongRows
{
    public function __construct(private LocalEvaluationData $data) {}
    public function read(array $report):array
    {
        $start=CarbonImmutable::parse($report['month'].'-01','Asia/Taipei')->startOfDay();
        $end=CarbonImmutable::now('Asia/Taipei')->startOfDay()->addDay();
        if($start>=$end)return [];
        $subject=$report['subject'];$key=$subject['type'].':'.$subject['id'];
        // Existing V2 attribution/removed-manuscript/LINE replacement rules also apply to cutover copies.
        $rows=$this->data->records($start,$end,longSubject:$subject)->filter(fn($p)=>(int)$p['is_long']===1&&$p['_author_key']===$key)->values();
        if($rows->isEmpty())return [];
        $ratings=DB::table('ppb_evaluation_ratings')->where('subject_type',$subject['type'])->where('subject_id',$subject['id'])
            ->whereBetween('month',[$report['month'],$end->subDay()->format('Y-m')])->whereIntegerInRaw('source_id',$rows->pluck('_source_id')->unique()->all())
            ->get()->keyBy(fn($r)=>$r->source_type.':'.$r->source_id);
        return $rows->map(function($p)use($ratings){$rating=$ratings->get($p['_source_type'].':'.$p['_source_id']);
            if($rating)foreach(LegacyScheduleCalculator::RATING_FIELDS as $field)$p[$field]=(int)$rating->$field;
            return $p;
        })->all();
    }
}
