<?php
namespace App\Services\Ppb\Line;
use App\Models\PpbGame;
use Illuminate\Support\Facades\DB;

class AnalystWorkbench
{
    /** ULF:204,209-211,257-264,291-311: all my games, independent of submission status. */
    public function page(int $analyst,int $page):array
    {
        $base=PpbGame::whereIn('id',DB::table('ppb_assignments')->select('game_id')->where('current_analyst_id',$analyst));
        // Legacy schedule.game_id is V2 game_number, not the stable database primary key.
        $first=(clone $base)->where('recommended_at','>=',now('Asia/Taipei')->startOfDay()->utc())
            ->orderBy('recommended_at')->orderBy('game_type')->orderBy('game_number')->orderBy('id')->limit(10)->get();
        $rest=(clone $base)->whereNotIn('id',$first->pluck('id'));
        $pages=1+(int)ceil((clone $rest)->count()/10);
        $games=$page===1?$first:(clone $rest)->orderByDesc('recommended_at')->offset(($page-2)*10)->limit(10)->get()->sortBy('recommended_at')->values();
        $cards=$games->map(fn($g)=>['game'=>$g,'slots'=>app(AssignmentManuscripts::class)->forGame($g->id)]);
        return compact('cards','page','pages','analyst');
    }
}
