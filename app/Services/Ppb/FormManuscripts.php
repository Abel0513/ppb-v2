<?php
namespace App\Services\Ppb;
use App\Models\PpbGame;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class FormManuscripts
{
    /** ADM:1373-1380,1422: same form's raw text values; never substitute marker or score fields. */
    public function apply(PpbGame $game,array $patch):void
    {
        foreach($game->assignments()->where('status','active')->whereIn('kind',['pick','bonus'])->lockForUpdate()->get() as $a){
            $key=$a->kind==='bonus'?'b':(string)$a->slot_no;if(!isset($patch[$key]))continue;
            $rows=DB::table('ppb_submissions')->where('assignment_id',$a->id)->lockForUpdate()->get();
            if($rows->count()>1)throw ValidationException::withMessages(['schedule'=>'稿件資料重複，請先核對。']);
            $row=$rows->first();$values=['updated_at'=>now()];
            if(array_key_exists('recommend',$patch[$key]))$values['recommend_pick']=$patch[$key]['recommend'];
            if(array_key_exists('analysis',$patch[$key]))$values['analysis_text']=$patch[$key]['analysis'];
            if($row){
                // Imported manuscript display must use the now-edited native copy, retaining source proof.
                if($row->status==='legacy_imported'&&$row->legacy_source_pick_id!==null){
                    $state=DB::table('ppb_line_manuscript_states')->where('assignment_id',$a->id)->lockForUpdate()->first();
                    $archive=DB::table('ppb_legacy_pick_contents')->where('source_pick_id',$row->legacy_source_pick_id)->where('game_id',$game->id)->where('kind',$a->kind)->first();
                    $values+=['recommend_pick'=>(string)($archive?->recommend_pick??$row->recommend_pick),'analysis_text'=>(string)($archive?->short_analysis??$row->analysis_text)];
                    $proof=['legacy_source_pick_id'=>$row->legacy_source_pick_id,'source_analyst_id'=>$state?->source_analyst_id??$row->submitted_analyst_id,'content_sha256'=>hash('sha256',$values['analysis_text']),'updated_at'=>now()];
                    if($state)DB::table('ppb_line_manuscript_states')->where('assignment_id',$a->id)->update($proof);
                    else DB::table('ppb_line_manuscript_states')->insert($proof+['assignment_id'=>$a->id,'created_at'=>now()]);
                    $values+=['status'=>'submitted','submitted_at'=>$row->submitted_at??now()];
                }
                DB::table('ppb_submissions')->where('id',$row->id)->update($values);
            }elseif(($values['recommend_pick']??'')!==''||($values['analysis_text']??'')!==''){
                DB::table('ppb_submissions')->insert($values+['assignment_id'=>$a->id,'game_id'=>$game->id,'kind'=>$a->kind,'submitted_analyst_id'=>$a->current_analyst_id,'status'=>'submitted','submitted_at'=>now(),'created_at'=>now()]);
            }
        }
    }
}
