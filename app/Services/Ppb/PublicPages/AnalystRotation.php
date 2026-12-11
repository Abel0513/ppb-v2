<?php
namespace App\Services\Ppb\PublicPages;
use App\Models\{PpbGame,PpbAnalyst,PpbAssignment};
use App\Services\Ppb\Line\AssignmentManuscripts;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class AnalystRotation
{
    public function page(array $data):array
    {
        $page=(int)($data['p']??1);$size=(int)($data['r']??10);$base=PpbGame::query();
        $search=!empty($data['match_no'])||!empty($data['match_date']);
        if(!empty($data['match_no'])){$base->where('game_type',strtoupper($data['match_no'][0])==='G'?1:2)->where('game_number',(int)substr($data['match_no'],1));}
        if(!empty($data['match_date'])){$day=CarbonImmutable::parse($data['match_date'],'Asia/Taipei');$base->where('recommended_at','>=',$day->startOfDay()->utc())->where('recommended_at','<',$day->addDay()->startOfDay()->utc());}
        $total=(clone $base)->count();
        $first=(clone $base)->when(!$search,fn($q)=>$q->where('recommended_at','>=',now('Asia/Taipei')->startOfDay()->utc()))->orderBy('recommended_at')->orderBy('game_type')->orderBy('game_number')->orderBy('id')->get();
        $rest=(clone $base)->whereNotIn('id',$first->pluck('id'));$pages=1+(int)ceil((clone $rest)->count()/$size);
        $games=$page===1?$first:(clone $rest)->orderByDesc('recommended_at')->offset(($page-2)*$size)->limit($size)->get()->sortBy('recommended_at')->values();
        $cards=$games->map(function($game){
            $slots=app(AssignmentManuscripts::class)->forGame($game->id);$ordered=[];
            foreach(PpbAssignment::where('game_id',$game->id)->where('kind','pick')->orderBy('id')->get() as $a){if(count($ordered)>=5)break;$ordered[]=$slots['pick:'.$a->slot_no];}
            for($i=count($ordered);$i<5;$i++)$ordered[]=null;
            $ordered[]=$slots['bonus:1']??null;
            if(!empty($slots['long:1']['analyst_id']))$ordered[]=$slots['long:1'];
            foreach($ordered as &$slot){if(!$slot)continue;
                $a=PpbAnalyst::find($slot['analyst_id']);$slot['colors']=$a?->scheduleColors();$s=DB::table('ppb_submissions')->where('assignment_id',$slot['assignment_id'])->first();
                $legacy=$s&&$s->status==='legacy_imported'?$s->legacy_source_pick_id:null;
                $win=$legacy?DB::table('ppb_legacy_pick_contents')->where('source_pick_id',$legacy)->value('legacy_is_win'):($s?DB::table('ppb_evaluation_ratings')->where('source_type','v2')->where('source_id',$s->id)->value('result_state'):null);
                $slot['win']=in_array((int)$win,[1,2],true)?(int)$win:0;
            }unset($slot);
            $reviewer=$game->reviewer_analyst_id?PpbAnalyst::find($game->reviewer_analyst_id):null;
            return compact('game','ordered','reviewer');
        });
        return compact('cards','page','pages','size','total','data');
    }
}
