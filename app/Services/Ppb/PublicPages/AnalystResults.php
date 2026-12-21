<?php
namespace App\Services\Ppb\PublicPages;
use App\Services\Ppb\PickResults;

use App\Services\Ppb\Evaluation\EvaluationSubjects;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Owner-verified AnalystPerformanceController rules; local V2 manuscript/result sources only. */
class AnalystResults
{
    public function rows():\Illuminate\Support\Collection
    {
        $substituted=DB::table('ppb_substitutions')->pluck('assignment_id')->flip();
        $open=DB::table('ppb_line_manuscript_states')->where('open_substitute',true)->pluck('assignment_id')->flip();
        $cleared=\App\Services\Ppb\Evaluation\AttendanceWaivers::clearedSubmissions(); // C2 / ADM:626-633
        $clearedSlots=\App\Services\Ppb\Evaluation\AttendanceWaivers::clearedAssignments();
        return DB::table('ppb_submissions as s')->join('ppb_games as g','g.id','=','s.game_id')
            ->whereIn('s.status', \App\Services\Ppb\ManuscriptStatus::FORMAL)
            ->where('g.status', '!=', 'cancelled')
            ->leftJoin('ppb_assignments as a',fn($j)=>$j->on('a.id','=','s.assignment_id')->on('a.game_id','=','s.game_id')->on('a.kind','=','s.kind'))
            ->leftJoin('ppb_legacy_pick_contents as l',fn($j)=>$j->on('l.source_pick_id','=','s.legacy_source_pick_id')->on('l.game_id','=','s.game_id')->on('l.kind','=','s.kind'))
            ->leftJoin('ppb_evaluation_ratings as r',fn($j)=>$j->on('r.source_id','=','s.id')->where('r.source_type','v2'))
            // PickResults precedence (ADM:2113-2140 toggles stored in V2 win).
            ->when($stored=app(PickResults::class)->available(),fn($q)=>$q
                ->leftJoin('ppb_pick_results as prl',fn($j)=>$j->on('prl.source_id','=','s.legacy_source_pick_id')->where('prl.source_type',PickResults::LEGACY))
                ->leftJoin('ppb_pick_results as pra',fn($j)=>$j->on('pra.source_id','=','s.assignment_id')->where('pra.source_type',PickResults::SLOT)))
            ->where(fn($q)=>$q->whereNotNull('g.recommended_at')->orWhere(fn($q)=>$q->where('s.status','legacy_imported')->whereNotNull('l.legacy_recommended_time')))->orderByDesc('g.recommended_at')->orderByDesc('s.id')
            ->get(['s.id','s.submitted_analyst_id','s.kind','s.status','s.game_id','s.assignment_id','s.legacy_source_pick_id','g.recommended_at',
                'a.original_analyst_id','a.current_analyst_id','l.legacy_is_substitute','l.legacy_is_win','l.legacy_recommended_time','r.result_state',...($stored?['prl.result_state as legacy_override','pra.result_state as slot_override']:[])])
            ->map(function($row)use($substituted,$open,$cleared,$clearedSlots){
                $legacy=!PickResults::native($row)&&$row->legacy_source_pick_id!==null;
                $row->win=$legacy?($row->legacy_override??$row->legacy_is_win):($row->slot_override??$row->result_state);
                $row->nonSub=$legacy?$row->legacy_is_substitute!==null&&(int)$row->legacy_is_substitute===0:
                    ($row->current_analyst_id!==null
                    &&(!isset($substituted[$row->assignment_id])||isset($cleared[$row->id])||isset($clearedSlots[$row->assignment_id]))
                    &&!isset($open[$row->assignment_id]));
                // Snapshot importer 000015:303 stores the then-current schedule time in Taipei.
                $row->at=$legacy&&$row->legacy_recommended_time?CarbonImmutable::parse($row->legacy_recommended_time,'Asia/Taipei'):CarbonImmutable::parse($row->recommended_at,'UTC')->tz('Asia/Taipei');
                $row->month=$row->at->format('Y-m');return $row;
            })->sortByDesc(fn($row)=>$row->at->timestamp)->values();
    }
    private function summary($rows,bool $ten=false):array
    {
        if($rows->isEmpty()||($ten&&$rows->count()<10))return ['rate'=>null,'wins'=>null,'losses'=>null];
        $wins=$rows->where('win',1)->count();$losses=$rows->where('win',2)->count();
        return ['rate'=>(int)round($wins/($wins+$losses)*100),'wins'=>$wins,'losses'=>$losses];
    }
    public function page(?string $month):array
    {
        $rows=$this->rows();$now=CarbonImmutable::now('Asia/Taipei');
        $months=$rows->pluck('month')->filter(fn($m)=>$m>=$now->subMonthsNoOverflow(6)->startOfMonth()->format('Y-m')&&$m<=$now->format('Y-m'))
            ->unique()->sortDesc()->take(6)->values();
        $selected=$month??$months->first();abort_if($month!==null&&!$months->contains($month),404);
        // Same local ordering and identities as the evaluation roster.
        $subjects=app(EvaluationSubjects::class)->all();$analysts=[];
        foreach($subjects as $subject){
            if(!in_array((int)$subject['user_type'],[0,1],true))continue;
            $own=$subject['native_id']===null?collect():$rows->where('submitted_analyst_id',$subject['native_id'])->filter(fn($r)=>$r->nonSub&&in_array((int)$r->win,[1,2],true));
            $regular=$own->where('kind','pick');$analysts[]=['subject_type'=>$subject['type'],'subject_id'=>$subject['id'],'id'=>(string)(app(\App\Services\Ppb\Evaluation\PublicAnalystIdentity::class)->id($subject)??''),'name'=>$subject['label'],'sort'=>$subject['sort'],
                'month'=>$this->summary($regular->where('month',$selected)),'recent'=>$this->summary($regular->take(10),true),
                'bonus'=>$this->summary($own->where('kind','bonus')->where('month',$selected))];
        }
        usort($analysts,fn($a,$b)=>($b['month']['rate']??-1)<=>($a['month']['rate']??-1)?:$a['sort']<=>$b['sort']);
        return compact('months','selected','analysts');
    }
}
