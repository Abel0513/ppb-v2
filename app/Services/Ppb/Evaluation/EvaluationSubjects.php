<?php
declare(strict_types=1);
namespace App\Services\Ppb\Evaluation;

use App\Models\PpbAnalyst;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Legacy IDs, V2 analyst IDs and login-account IDs are never interchangeable. */
class EvaluationSubjects
{
    public function mappings(): array
    {
        return \App\Support\Ppb\RequestMemo::remember('evaluation.mappings', fn () => $this->computeMappings());
    }

    private function computeMappings(): array
    {
        $pairs=DB::table('ppb_submissions as s')->join('ppb_legacy_pick_contents as p','p.source_pick_id','=','s.legacy_source_pick_id')
            ->where('s.status','legacy_imported')->whereNotNull('s.submitted_analyst_id')->whereColumn('s.game_id','p.game_id')->whereColumn('s.kind','p.kind')
            ->select('p.legacy_analyst_id','s.submitted_analyst_id')->distinct()->get();
        // A LINE overwrite may replace a V2 imported copy; retain its original identity evidence,
        // never remap the old author to the substitute who just submitted the replacement.
        if (\App\Support\Ppb\RequestMemo::hasTable('ppb_line_manuscript_states')) {
            $pairs = $pairs->concat(DB::table('ppb_line_manuscript_states as lm')
                ->join('ppb_assignments as a', 'a.id', '=', 'lm.assignment_id')
                ->join('ppb_legacy_pick_contents as p', 'p.source_pick_id', '=', 'lm.legacy_source_pick_id')
                ->whereColumn('a.game_id', 'p.game_id')->whereColumn('a.kind', 'p.kind')->whereNotNull('lm.source_analyst_id')
                ->get(['p.legacy_analyst_id', 'lm.source_analyst_id as submitted_analyst_id']));
        }
        $forward=[];$reverse=[];
        foreach($pairs as $pair){$a=(int)$pair->legacy_analyst_id;$b=(int)$pair->submitted_analyst_id;if($a<=0||$b<=0)continue;$forward[$a][$b]=true;$reverse[$b][$a]=true;}
        $verified=[];
        foreach($forward as $legacy=>$candidates){
            if(count($candidates)!==1)continue;
            $native=(int)array_key_first($candidates);
            if(count($reverse[$native])===1)$verified[(int)$legacy]=$native;
        }
        // Explicit links (migration 000018) win over derived evidence; keep the mapping one-to-one.
        $links=$this->explicitLinks();
        foreach($verified as $legacy=>$native)if(isset($links[$legacy])||in_array($native,$links,true))unset($verified[$legacy]);
        return $links+$verified;
    }

    /** @return array<int,int> legacy analyst id => V2 analyst id */
    private function explicitLinks(): array
    {
        if(!\App\Support\Ppb\RequestMemo::hasTable('ppb_legacy_analyst_links'))return [];
        $links=[];
        foreach(DB::table('ppb_legacy_analyst_links')->get(['legacy_analyst_id','analyst_id']) as $row)$links[(int)$row->legacy_analyst_id]=(int)$row->analyst_id;
        return $links;
    }

    public function all(): array
    {
        $reverse = array_flip($this->mappings());
        $optional = array_intersect(['rating_level','analyst_level','sort_id','line_name'], Schema::getColumnListing('ppb_analysts'));
        $out = [];
        foreach (PpbAnalyst::whereIn('user_type', [0,1])->orderBy('id')
            ->get(['id','name','display_name','status','user_type',...$optional]) as $analyst) {
            $legacy = $reverse[$analyst->id] ?? null;
            $out[] = [
                'type' => $legacy === null ? 'v2' : 'legacy', 'id' => $legacy ?? (int)$analyst->id,
                'native_id' => (int)$analyst->id, 'mapped' => true,
                'label' => $analyst->display_name ?: $analyst->name,
                'sort' => (int)($analyst->sort_id ?? (100000 + $analyst->id)),
                'rating_level' => $analyst->rating_level, 'analyst_level' => $analyst->analyst_level,
                'user_type' => $analyst->user_type, 'status' => $analyst->status,
                'line_name' => $analyst->line_name,
            ];
        }
        usort($out,fn($a,$b)=>[$a['sort'],$a['id']]<=>[$b['sort'],$b['id']]);return $out;
    }

    public function get(string $type,int $id): array
    {
        foreach($this->all() as $subject)if($subject['type']===$type&&$subject['id']===$id)return $subject;
        abort(404);
    }

    public function forNative(int $id): array
    {
        foreach($this->mappings() as $legacy=>$native)if($native===$id)return ['type'=>'legacy','id'=>$legacy];
        return ['type'=>'v2','id'=>$id];
    }
    /** L1: single public namespace; never equate a native PK to a legacy id. */
    public function publicId(array $subject):?int { return app(PublicAnalystIdentity::class)->id($subject); }
    public function forPublicId(int $id):?array { return app(PublicAnalystIdentity::class)->resolve($id); }
}
