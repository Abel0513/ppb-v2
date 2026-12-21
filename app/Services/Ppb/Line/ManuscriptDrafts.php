<?php
namespace App\Services\Ppb\Line;
use App\Services\Ppb\AssignmentEligibility;
use App\Models\{PpbAssignment,PpbGame};
use App\Services\Ppb\GameStartTime;
use Illuminate\Support\Facades\DB;

final class ManuscriptDrafts
{
    public function save(int $analyst,array $data): bool
    {
        $hint=PpbAssignment::findOrFail($data['pick_id']);$portal=app(AnalystPortal::class);
        abort_unless($portal->accessible($hint,$analyst,'short'),404);
        $hint->loadMissing('game');
        try { return DB::transaction(function()use($hint,$analyst,$data,$portal){
            $game=app(GameStartTime::class)->lockGame($hint->game);
            $a=PpbAssignment::whereKey($hint->id)->lockForUpdate()->firstOrFail();$a->setRelation('game',$game);
            AssignmentEligibility::lock([$analyst]);
            abort_unless($portal->accessible($a,$analyst,'short'),404);app(GameStartTime::class)->assertUploadOpen($game);
            app(SubmissionDeadline::class)->assertOpen($a, $game, $analyst);
            $query=DB::table('ppb_manuscript_drafts')->where('assignment_id',$a->id)->where('analyst_id',$analyst);$old=$query->lockForUpdate()->first();
            if($old && (int)$old->draft_seq>=(int)$data['draft_seq'])return false;
            $values=['recommend_pick'=>$data['recommend_pick']??null,'body'=>$data['short_analysis']??null,'base_revision'=>$data['revision_token'],'draft_seq'=>$data['draft_seq'],'updated_at'=>now()];
            DB::table('ppb_manuscript_drafts')->upsert($values+['assignment_id'=>$a->id,'analyst_id'=>$analyst,'created_at'=>$old?->created_at??now()],['assignment_id','analyst_id'],array_keys($values));
            return true;
        }, 3); } catch (\Illuminate\Database\QueryException $e) { abort(503,'LINE_DRAFT_UNAVAILABLE'); }
    }
}
