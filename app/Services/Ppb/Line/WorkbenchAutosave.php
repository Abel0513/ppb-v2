<?php
namespace App\Services\Ppb\Line;

use App\Models\{PpbAssignment,PpbGame};
use Illuminate\Support\Facades\DB;

final class WorkbenchAutosave
{
    /** D18 / ULF:716-753: current owner only, trim and overwrite both fields, including blanks. */
    public function save(int $analyst,array $data):string
    {
        $hint=PpbAssignment::findOrFail($data['pick_id']);
        abort_unless($hint->status==='active'&&(int)$hint->current_analyst_id===$analyst&&in_array($hint->kind,['pick','bonus'],true),404);
        try{return DB::transaction(function()use($hint,$analyst,$data){
            $game=PpbGame::whereKey($hint->game_id)->lockForUpdate()->firstOrFail();
            $a=PpbAssignment::whereKey($hint->id)->lockForUpdate()->firstOrFail();
            // ULF:739-741: analyst id only; no page/time/published/substitute test. Long is not savePick.
            abort_unless($a->status==='active'&&(int)$a->current_analyst_id===$analyst&&in_array($a->kind,['pick','bonus'],true),404);
            $rows=DB::table('ppb_submissions')->where('assignment_id',$a->id)->orderBy('id')->lockForUpdate()->get();
            abort_if($rows->count()>1,409,'LINE_SUBMISSION_CONFLICT');
            if($row=$rows->first())abort_unless((int)$row->game_id===(int)$game->id&&$row->kind===$a->kind&&(int)$row->submitted_analyst_id===$analyst,409,'LINE_SUBMISSION_CONFLICT');
            // Keep the existing V2 import-identity proof when the official row becomes native,
            // as on ordinary portal submission; never change the archived source or score it.
            if($row&&$row->status==='legacy_imported'&&$row->legacy_source_pick_id!==null){
                $state=DB::table('ppb_line_manuscript_states')->where('assignment_id',$a->id)->lockForUpdate()->first();
                if(!$state||!$state->legacy_source_pick_id){
                    $proof=['legacy_source_pick_id'=>$row->legacy_source_pick_id,'source_analyst_id'=>$row->submitted_analyst_id,'content_sha256'=>hash('sha256',trim((string)($data['short_analysis']??''))),'updated_at'=>now()];
                    if($state)DB::table('ppb_line_manuscript_states')->where('assignment_id',$a->id)->update($proof);
                    else DB::table('ppb_line_manuscript_states')->insert($proof+['assignment_id'=>$a->id,'created_at'=>now()]);
                }
            }
            $values=['submitted_analyst_id'=>$analyst,'recommend_pick'=>trim((string)($data['recommend_pick']??'')),
                'analysis_text'=>trim((string)($data['short_analysis']??'')),'status'=>'submitted','submitted_at'=>now(),'updated_at'=>now()];
            if($rows->isEmpty())DB::table('ppb_submissions')->insert($values+['assignment_id'=>$a->id,'game_id'=>$game->id,'kind'=>$a->kind,'created_at'=>now()]);
            else DB::table('ppb_submissions')->where('id',$rows->first()->id)->update($values);
            DB::table('ppb_manuscript_drafts')->where('assignment_id',$a->id)->where('analyst_id',$analyst)->delete();
            // No kickoff/window check, GPT, scoring, attendance, Expert, or WP effect on this path.
            return app(AnalystPortal::class)->version($a,DB::table('ppb_submissions')->where('assignment_id',$a->id)->first(),$game);
        });}catch(\Illuminate\Database\QueryException $e){abort(503,'LINE_AUTOSAVE_UNAVAILABLE');}
    }
}
