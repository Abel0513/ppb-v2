<?php
namespace App\Services\Ppb\PublicPages;
use App\Services\Ppb\PickResults;
use App\Models\{PpbGame,PpbAnalyst,PpbAssignment};
use App\Services\Ppb\Line\AssignmentManuscripts;
use App\Services\Ppb\Evaluation\EvaluationSubjects;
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
        $pages=$size===0?0:(int)ceil($virtualTotal/$size);
        $games=$page===1?$first:(clone $rest)->orderByDesc('recommended_at')->orderByDesc('game_type')->orderByDesc('game_number')->orderByDesc('id')->when($size!==0,fn($q)=>$q->offset(($page-2)*$size)->limit($size))->get()->sortBy([['recommended_at','asc'],['game_type','asc'],['game_number','asc'],['id','asc']])->values();
        // CTRL:1136-1146,1165-1173,1191-1199,1216-1236: one legacy-id reverse map per request.
        $reverse=array_flip(app(EvaluationSubjects::class)->mappings());
        $colors=fn($a)=>$a?->scheduleColors(isset($reverse[$a->id])?config('ppb_legacy_colors.'.$reverse[$a->id]):null);
        $cards=$games->map(function($game)use($colors){
            $slots=app(AssignmentManuscripts::class)->forGame($game->id);$ordered=[];
            foreach(range(1,5) as $slotNo)$ordered[]=$slots['pick:'.$slotNo]??null;
            $ordered[]=$slots['bonus:1']??null;
            if($game->has_long_article&&!empty($slots['long:1']['name']))$ordered[]=$slots['long:1'];
            foreach($ordered as &$slot){if(!$slot)continue;
                $a=PpbAnalyst::find($slot['analyst_id']);$slot['colors']=$colors($a);$assignment=PpbAssignment::findOrFail($slot['assignment_id']);$s=app(AssignmentManuscripts::class)->row($assignment);
                $legacy=$s&&$s->status==='legacy_imported'?$s->legacy_source_pick_id:null;
                // PickResults precedence: a V2 toggle (ADM:2113-2140) wins over the imported / rating value.
                $results=app(PickResults::class);
                $win=$legacy?($results->state(PickResults::LEGACY,(int)$legacy)??DB::table('ppb_legacy_pick_contents')->where('source_pick_id',$legacy)->where('game_id',$game->id)->where('kind',$assignment->kind)->value('legacy_is_win'))
                    :($results->state(PickResults::SLOT,(int)$assignment->id)??($s?DB::table('ppb_evaluation_ratings')->where('source_type','v2')->where('source_id',$s->id)->value('result_state'):null));
                $slot['win']=in_array((int)$win,[1,2],true)?(int)$win:0;
            }unset($slot);
            $reviewer=$game->reviewer_analyst_id?PpbAnalyst::find($game->reviewer_analyst_id):null;
            $reviewerColors=$colors($reviewer);
            return compact('game','ordered','reviewer','reviewerColors');
        });
        return compact('cards','page','pages','size','total','data','virtualTotal');
    }
    /** CTRL:1176-1181,1202-1207; remove only stored trailing suffixes before the single display suffix. */
    public static function recommendation(string $stored,?string $sub,bool $bonus=false):string
    {
        if(empty($sub))return $stored;
        do{$before=$stored;$stored=preg_replace(['/\s*\(\s*代[^()]*\)\s*$/u','/\s*\([^()]*代\s*\)\s*$/u'],'',$stored);}while($stored!==$before);
        return $stored.($bonus?'('.$sub.'代)':'( 代'.$sub.' )');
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
