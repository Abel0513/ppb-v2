<?php
namespace App\Services\Ppb\Line;
use App\Models\{PpbAssignment,PpbAnalyst};
use App\Services\Ppb\Evaluation\EvaluationSubjects;
use App\Services\Ppb\LegacyDisplayLabels;
use Illuminate\Support\Facades\{DB,Schema};

/** Local-only values shared by the workbench and ADM:1521-1546 prefill. */
final class AssignmentManuscripts
{
    public function row(PpbAssignment $a, bool $lock = false): ?object
    {
        $rows = $this->batch(collect([$a]), $lock)->get($a->id);
        abort_if($rows && $rows->count() > 1, 409, 'LINE_SUBMISSION_CONFLICT');
        return $rows?->first();
    }

    /** Linked rows take precedence. Never assign one historical manuscript to multiple seats. */
    public function batch($assignments, bool $lock = false): \Illuminate\Support\Collection
    {
        $games = $assignments->pluck('game_id')->unique();
        $authors = $assignments->pluck('current_analyst_id')->unique();
        $legacy = fn ($q) => $q->whereNull('assignment_id')->where('status', 'legacy_imported')
            ->whereIn('game_id', $games)->whereIn('submitted_analyst_id', $authors)
            ->whereIn('kind', $assignments->pluck('kind')->unique());
        $rows = DB::table('ppb_submissions')->whereIn('assignment_id', $assignments->pluck('id'))
            ->when(!$lock, fn ($q) => $q->orWhere($legacy))
            ->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())->get();
        $linked = $rows->whereNotNull('assignment_id')->groupBy('assignment_id');
        $missing = $assignments->reject(fn ($a) => $linked->has($a->id));
        if ($missing->isEmpty()) return $linked;

        // Keep the locking read scoped to the linked seat unless fallback is necessary.
        $unlinked = $lock ? $legacy(DB::table('ppb_submissions'))->lockForUpdate()->get() : $rows->whereNull('assignment_id');
        $key = fn ($row, $author) => $row->game_id.':'.$row->kind.':'.$author;
        $imports = $unlinked->groupBy(fn ($row) => $key($row, $row->submitted_analyst_id));
        if ($imports->isEmpty()) return $linked;

        $seatKey = fn ($a) => $key($a, $a->current_analyst_id);
        $counts = PpbAssignment::whereIn('game_id', $games)->whereIn('current_analyst_id', $authors)
            ->get(['game_id','kind','current_analyst_id'])->countBy($seatKey);
        foreach ($missing as $a) {
            $rows = $imports->get($seatKey($a));
            if (!$rows) continue;
            abort_if($rows->count() !== 1 || $counts->get($seatKey($a)) !== 1, 409, 'LINE_SUBMISSION_CONFLICT');
            $linked->put($a->id, $rows);
        }
        return $linked;
    }

    /** Caller holds the game and assignment locks. Resolve before changing authors or kinds. */
    public function bindImports($assignments): void
    {
        if ($assignments->isEmpty()) return;
        $cases = $ids = [];
        foreach ($this->batch($assignments, true) as $seat => $rows) {
            // Only the verified singleton fallback is eligible. Existing links stay intact.
            if ($rows->first()->assignment_id !== null) continue;
            $row = $rows->sole();
            $ids[] = (int) $row->id;
            $cases[] = sprintf('WHEN %d THEN %d', $row->id, $seat);
        }
        if ($ids) {
            $bound = DB::table('ppb_submissions')->whereIn('id', $ids)->whereNull('assignment_id')
                ->update(['assignment_id' => DB::raw('CASE id '.implode(' ', $cases).' END')]);
            abort_unless($bound === count($ids), 409, 'LINE_SUBMISSION_CONFLICT');
        }
    }

    public function forGame(int $game):array
    {
        $out=[];$map=null;
        foreach(PpbAssignment::where('game_id',$game)->orderBy('id')->get() as $a){
            if(!in_array($a->kind,['pick','bonus','long'],true))continue;
            $s=$this->row($a);
            $legacy=$s?->legacy_source_pick_id?DB::table('ppb_legacy_pick_contents')->where('source_pick_id',$s->legacy_source_pick_id)->where('game_id',$game)->where('kind',$a->kind)->first():null;
            $rec=$s?->status==='legacy_imported'&&$legacy?(string)$legacy->recommend_pick:(string)($s?->recommend_pick??'');
            $body=$s?->status==='legacy_imported'&&$legacy?(string)$legacy->short_analysis:(string)($s?->analysis_text??'');
            $analyst=PpbAnalyst::find($a->current_analyst_id);$sub=null;
            // C2 / ADM:626-633: an attendance delete cleared this pick's is_substitute; keep A as original for history only.
            $cleared=(($s&&isset(\App\Services\Ppb\Evaluation\AttendanceWaivers::clearedSubmissions([(int)$game])[(int)$s->id])||isset(\App\Services\Ppb\Evaluation\AttendanceWaivers::clearedAssignments([(int)$game])[(int)$a->id])));
            // ULF:363-367: display-only substitution suffix; never append it to editable values.
            if($cleared)$sub=null;
            elseif((int)$a->current_analyst_id!==(int)$a->original_analyst_id)$sub=PpbAnalyst::find($a->original_analyst_id)?->name;
            else {
                $old=(int)($legacy?->legacy_is_substitute??0);
                if(!$old&&Schema::hasTable('ppb_line_manuscript_states')&&DB::table('ppb_line_manuscript_states')->where('assignment_id',$a->id)->where('open_substitute',true)->exists())$old=1;
                if($old>0){
                    $map??=app(EvaluationSubjects::class)->mappings();
                    $sub=isset($map[$old])?PpbAnalyst::find($map[$old])?->name:LegacyDisplayLabels::unmappedAnalyst($old);
                }
            }
            $key=$a->kind.':'.($a->slot_no?:1);
            abort_if(isset($out[$key]),409,'LINE_ASSIGNMENT_CONFLICT');
            $out[$key]=['assignment_id'=>$a->id,'analyst_id'=>(int)$a->current_analyst_id,
                'name'=>$analyst?->display_name?:($analyst?->name??''),'recommend'=>$rec,'analysis'=>$body,'substitute_label'=>$sub];
        }
        return $out;
    }
}
