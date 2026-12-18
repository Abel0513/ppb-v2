<?php
namespace App\Services\Ppb\Line;
use App\Models\PpbGame;
use App\Services\Ppb\PublicPages\ThinkPageWindow;
use Illuminate\Support\Facades\DB;

class AnalystWorkbench
{
    /** ULF dashboard:204,209-211,257-311: virtual first page, then DESC slice and ASC display. */
    public function page(int $analyst,int $page):array
    {
        $base=PpbGame::whereIn('id',DB::table('ppb_assignments')->select('game_id')->where('current_analyst_id',$analyst));
        $first=(clone $base)->where('recommended_at','>=',now('Asia/Taipei')->startOfDay()->utc())
            ->orderBy('recommended_at')->orderBy('game_type')->orderBy('game_number')->limit(10)->get();
        $total=(clone $base)->count();$remaining=$total-$first->count();
        $virtualTotal=$first->count()<10&&$remaining>0?10+$remaining:$total;
        $pages=max(1,(int)ceil($virtualTotal/10));
        $rest=(clone $base)->whereNotIn('id',$first->pluck('id'));
        $games=$page===1?$first:(clone $rest)->orderByDesc('recommended_at')->orderByDesc('game_type')->orderByDesc('game_number')
            ->offset(($page-2)*10)->limit(10)->get()->sortBy([['recommended_at','asc'],['game_type','asc'],['game_number','asc']])->values();
        $cards=$games->map(function($g){
            $manuscripts=app(AssignmentManuscripts::class);$slots=$manuscripts->forGame($g->id);
            foreach($slots as &$slot){
                $assignment=\App\Models\PpbAssignment::findOrFail($slot['assignment_id']);
                $slot['locked']=app(SubmissionDeadline::class)->locked($assignment,$g,(int)$slot['analyst_id']);
                $slot['revision_token']=app(AnalystPortal::class)->version($assignment,$manuscripts->row($assignment),$g);
            }unset($slot);
            return ['game'=>$g,'slots'=>$slots];
        });
        $pagination=app(ThinkPageWindow::class)->build($pages,$page,$total>0);
        return compact('cards','page','pages','analyst','total','virtualTotal','pagination');
    }
}
