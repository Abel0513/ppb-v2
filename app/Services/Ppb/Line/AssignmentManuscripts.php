<?php
namespace App\Services\Ppb\Line;
use App\Models\{PpbAssignment,PpbAnalyst};
use App\Services\Ppb\Evaluation\EvaluationSubjects;
use App\Services\Ppb\LegacyDisplayLabels;
use Illuminate\Support\Facades\{DB,Schema};

/** Local-only values shared by the workbench and ADM:1521-1546 prefill. */
final class AssignmentManuscripts
{
    public function row(PpbAssignment $a,bool $lock=false):?object
    {
        $query=DB::table('ppb_submissions')->where('assignment_id',$a->id)->orderBy('id');
        $rows=($lock?$query->lockForUpdate():$query)->get();abort_if($rows->count()>1,409,'LINE_SUBMISSION_CONFLICT');
        if($rows->isNotEmpty())return $rows->first();
        // Retained imports may precede assignment_id linking; use only a unique, same-game/kind/author row.
        $query=DB::table('ppb_submissions')->whereNull('assignment_id')->where('game_id',$a->game_id)->where('kind',$a->kind)
            ->where('submitted_analyst_id',$a->current_analyst_id)->where('status','legacy_imported');
        $rows=($lock?$query->lockForUpdate():$query)->get();
        abort_if($rows->count()>1||($rows->isNotEmpty()&&PpbAssignment::where('game_id',$a->game_id)->where('kind',$a->kind)->where('current_analyst_id',$a->current_analyst_id)->count()!==1),409,'LINE_SUBMISSION_CONFLICT');
        return $rows->first();
    }
    public function forGame(int $game):array
    {
        $out=[];$map=null;
        foreach(PpbAssignment::where('game_id',$game)->orderBy('id')->get() as $a){
            if(!in_array($a->kind,['pick','bonus','long'],true))continue;
            $s=$this->row($a);
            $legacy=$s?->legacy_source_pick_id?DB::table('ppb_legacy_pick_contents')->where('source_pick_id',$s->legacy_source_pick_id)->where('game_id',$game)->where('kind',$a->kind)->first():null;
            $rec=$s?->status==='legacy_imported'&&$legacy?(string)$legacy->recommend_pick:(string)($s?->recommend_pick??'');
            $body=$s?->status==='legacy_imported'&&$legacy?(string)$legacy->short_analysis:(string)($s?->analysis_text??'');
            $analyst=PpbAnalyst::find($a->current_analyst_id);$sub=null;
            // C2 / ADM:626-633: an attendance delete cleared this pick's is_substitute; keep A as original for history only.
            $cleared=(($s&&isset(\App\Services\Ppb\Evaluation\AttendanceWaivers::clearedSubmissions([(int)$game])[(int)$s->id])||isset(\App\Services\Ppb\Evaluation\AttendanceWaivers::clearedAssignments([(int)$game])[(int)$a->id])));
            // ULF:363-367: display-only substitution suffix; never append it to editable values.
            if($cleared)$sub=null;
            elseif((int)$a->current_analyst_id!==(int)$a->original_analyst_id)$sub=PpbAnalyst::find($a->original_analyst_id)?->name;
            else {
                $old=(int)($legacy?->legacy_is_substitute??0);
                if(!$old&&Schema::hasTable('ppb_line_manuscript_states')&&DB::table('ppb_line_manuscript_states')->where('assignment_id',$a->id)->where('open_substitute',true)->exists())$old=1;
                if($old>0){
                    $map??=app(EvaluationSubjects::class)->mappings();
                    $sub=isset($map[$old])?PpbAnalyst::find($map[$old])?->name:LegacyDisplayLabels::unmappedAnalyst($old);
                }
            }
            $key=$a->kind.':'.($a->slot_no?:1);
            abort_if(isset($out[$key]),409,'LINE_ASSIGNMENT_CONFLICT');
            $out[$key]=['assignment_id'=>$a->id,'analyst_id'=>(int)$a->current_analyst_id,
                'name'=>$analyst?->display_name?:($analyst?->name??''),'recommend'=>$rec,'analysis'=>$body,'substitute_label'=>$sub];
        }
        return $out;
    }
}
