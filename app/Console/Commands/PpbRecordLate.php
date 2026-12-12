<?php
namespace App\Console\Commands;

use App\Models\{PpbAssignment,PpbGame};
use App\Services\Ppb\Evaluation\EvaluationSubjects;
use App\Services\Ppb\Line\{LineAudit,AnalystPortal};
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PpbRecordLate extends Command
{
    protected $signature='ppb:record-late';
    protected $description='D22: record late attendance only at 11:15/16:15 Taipei; no LINE messages';
    public function handle():int
    {
        // TSK:117-133: only these two invocations record attendance, not the six reminder runs.
        $time=now('Asia/Taipei')->toImmutable();
        if(!in_array($time->format('H:i'),['11:15','16:15'],true))return self::SUCCESS;
        // TSK:319-339: inclusive +/-5400s, all kinds of active assignments.
        foreach(PpbGame::whereBetween('recommended_at',[$time->subSeconds(5400)->utc(),$time->addSeconds(5400)->utc()])->orderBy('recommended_at')->cursor() as $hint){
            DB::transaction(function()use($hint){
                $game=PpbGame::whereKey($hint->id)->lockForUpdate()->firstOrFail();
                // D22 final owner decision: TSK:67-115 does not exclude cancelled games.
                foreach(PpbAssignment::where('game_id',$game->id)->where('status','active')->orderBy('id')->lockForUpdate()->get() as $a){
                    // TSK:67-115: only is_substitute=0; preserve V2 explicit and imported markers.
                    $imported=DB::table('ppb_submissions as s')->join('ppb_legacy_pick_contents as l','l.source_pick_id','=','s.legacy_source_pick_id')
                        ->where('s.assignment_id',$a->id)->whereColumn('s.game_id','l.game_id')->whereColumn('s.kind','l.kind')->where('l.legacy_is_substitute','!=',0)->exists();
                    if(app(AnalystPortal::class)->open($a)||$imported||(int)$a->current_analyst_id!==(int)$a->original_analyst_id
                        ||DB::table('ppb_substitutions')->where('assignment_id',$a->id)->exists())continue;
                    $rows=DB::table('ppb_submissions')->where('assignment_id',$a->id)->lockForUpdate()->get();
                    if($rows->contains(function($s){
                        if($s->status==='legacy_imported'&&$s->legacy_source_pick_id){
                            $l=DB::table('ppb_legacy_pick_contents')->where('source_pick_id',$s->legacy_source_pick_id)->where('game_id',$s->game_id)->where('kind',$s->kind)->first();
                            return $l&&(trim((string)$l->recommend_pick)!==''||trim((string)$l->short_analysis)!=='');
                        }
                        return trim((string)$s->recommend_pick)!==''||trim((string)$s->analysis_text)!=='';
                    }))continue;
                    $subject=app(EvaluationSubjects::class)->forNative((int)$a->current_analyst_id);
                    $query=DB::table('ppb_evaluation_attendance')->where('game_id',$game->id)->where('subject_type',$subject['type'])->where('subject_id',$subject['id']);
                    $old=$query->lockForUpdate()->first();
                    if(($old&&$old->attendance_status===null&&$old->waived_submission_id!==null)||\App\Services\Ppb\Evaluation\AttendanceWaivers::rows([$game->id])->contains(fn($w)=>$w->subject_type===$subject['type']&&(int)$w->subject_id===(int)$subject['id'])){LineAudit::event($game->id,'late.skipped',['code'=>'WAIVER_UNVERIFIED','assignment_id'=>$a->id]);continue;}
                    // TSK:104-107: overwrite 2 (absent) as well as any other existing status.
                    $values=['attendance_status'=>1,'revision'=>$old?(int)$old->revision+1:1,'updated_at'=>now()];
                    if($old)$query->update($values);else $query->insert($values+['game_id'=>$game->id,'subject_type'=>$subject['type'],'subject_id'=>$subject['id'],'created_at'=>now()]);
                    LineAudit::event($game->id,'late.recorded',['assignment_id'=>$a->id]);
                }
            });
        }
        return self::SUCCESS;
    }
}
