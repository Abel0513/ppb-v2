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
        // shiftPublic:1008-1018: unknown prefix is still a search, with no number filter. Bind values only.
        if(!empty($data['match_no'])){
            $prefix=strtoupper(mb_substr($data['match_no'],0,1));$number=(int)mb_substr($data['match_no'],1);
            if(in_array($prefix,['G','E'],true))$base->where('game_type',$prefix==='G'?1:2)->where('game_number',$number);
        }
        if(!empty($data['match_date'])){
            $day=$this->calendarDay($data['match_date']);
            if($day)$base->where('recommended_at','>=',$day->startOfDay()->utc())->where('recommended_at','<',$day->addDay()->startOfDay()->utc());
            else $base->whereRaw('1 = 0');
        }
        $total=(clone $base)->count();
        $first=(clone $base)->when(!$search,fn($q)=>$q->where('recommended_at','>=',now('Asia/Taipei')->startOfDay()->utc()))->orderBy('recommended_at')->orderBy('game_type')->orderBy('game_number')->orderBy('id')->get();
        $rest=(clone $base)->whereNotIn('id',$first->pluck('id'));
        $remaining=$total-$first->count();$virtualTotal=$first->count()<$size&&$remaining>0?$size+$remaining:$total;
        $pages=(int)ceil($virtualTotal/$size);
        $games=$page===1?$first:(clone $rest)->orderByDesc('recommended_at')->orderByDesc('game_type')->orderByDesc('game_number')->orderByDesc('id')->offset(($page-2)*$size)->limit($size)->get()->sortBy([['recommended_at','asc'],['game_type','asc'],['game_number','asc'],['id','asc']])->values();
        $cards=$games->map(function($game){
            $slots=app(AssignmentManuscripts::class)->forGame($game->id);$ordered=[];
            foreach(range(1,5) as $slotNo)$ordered[]=$slots['pick:'.$slotNo]??null;
            $ordered[]=$slots['bonus:1']??null;
            if(!empty($slots['long:1']['name']))$ordered[]=$slots['long:1'];
            foreach($ordered as &$slot){if(!$slot)continue;
                $a=PpbAnalyst::find($slot['analyst_id']);$slot['colors']=$a?->scheduleColors();$assignment=PpbAssignment::findOrFail($slot['assignment_id']);$s=app(AssignmentManuscripts::class)->row($assignment);
                $legacy=$s&&$s->status==='legacy_imported'?$s->legacy_source_pick_id:null;
                $win=$legacy?DB::table('ppb_legacy_pick_contents')->where('source_pick_id',$legacy)->where('game_id',$game->id)->where('kind',$assignment->kind)->value('legacy_is_win'):($s?DB::table('ppb_evaluation_ratings')->where('source_type','v2')->where('source_id',$s->id)->value('result_state'):null);
                $slot['win']=in_array((int)$win,[1,2],true)?(int)$win:0;
            }unset($slot);
            $reviewer=$game->reviewer_analyst_id?PpbAnalyst::find($game->reviewer_analyst_id):null;
            return compact('game','ordered','reviewer');
        });
        return compact('cards','page','pages','size','total','data','virtualTotal');
    }
    /** Confirmed formats only; no permissive Carbon parsing or raw SQL interpolation (L2/L6). */
    private function calendarDay(string $value):?CarbonImmutable
    {
        if(preg_match('~^(\d{4})[-/.](\d{1,2})[-/.](\d{1,2})$~D',$value,$m)
            || preg_match('~^(\d{4})(\d{2})(\d{2})$~D',$value,$m)){
            if(checkdate((int)$m[2],(int)$m[3],(int)$m[1]))return CarbonImmutable::create((int)$m[1],(int)$m[2],(int)$m[3],0,0,0,'Asia/Taipei');
        }
        return null;
    }

}
