<?php
namespace App\Services\Ppb\Line;

use App\Models\PpbGame;
use App\Services\Ppb\ScheduleVersion;
use Illuminate\Support\Facades\{DB,Http,Schema};
use Illuminate\Validation\ValidationException;

/** ADM:1460-1467,1754-1757 / WPF:1084-1092. Never deletes an Expert post. */
class LongPostDeletion
{
    /** D19/D20 / ADM:1462-1468,1754-1757: best effort; response cannot veto local removal. */
    public function attemptPosts(int $gameId, iterable $posts): void
    {
        if (!$this->enabled()) return;
        foreach ($posts as $row) {
            try{
                if($row->wp_site!=='https://csdatw.com')throw new \RuntimeException();
                $res=Http::withBasicAuth(config('ppb_line.wp_user'),config('ppb_line.wp_app_password'))->withoutRedirecting()->timeout(30)
                    ->post('https://csdatw.com/wp-json/yl/v1/delete-post',['post_id'=>(int)$row->wp_post_id,'force'=>true]);
                $ok=$res->successful()&&$res->json('ok')===true;
            }catch(\Throwable $e){$ok=false;}
            LineAudit::event($gameId,'line.long_delete_attempt',['code'=>$ok?'DELETE_OK':'DELETE_FAILED_IGNORED']);
        }
    }
    private function reject(string $message): never {throw ValidationException::withMessages(['schedule'=>$message]);}
    private function enabled(): bool
    {
        return config('ppb_line.enabled') && config('ppb_line.mode')==='production' && app(LinePolicy::class)->ready()
            && config('ppb_line.wp_delete_enabled') && config('ppb_line.wp_site')==='https://csdatw.com'
            && config('ppb_line.wp_user') && config('ppb_line.wp_app_password');
    }
    public static function revision(PpbGame $game, bool $lock = false): string
    {
        $long = $game->assignments()->where('kind', 'long')->orderBy('id')
            ->when($lock, fn ($q) => $q->lockForUpdate())->get();
        $ids = $long->pluck('id');
        $states = DB::table('ppb_line_manuscript_states')->whereIn('assignment_id', $ids)
            ->orderBy('assignment_id')->when($lock, fn ($q) => $q->lockForUpdate())
            ->get(['assignment_id', 'wp_site', 'wp_post_id', 'wp_request_id', 'content_sha256']);
        $posts = DB::table('ppb_submissions')->whereIn('assignment_id', $ids)
            ->orderBy('id')->when($lock, fn ($q) => $q->lockForUpdate())
            ->get(['id','assignment_id','submitted_analyst_id','status','recommend_pick','analysis_text','content_body']);
        return hash('sha256', json_encode([$game->id, $game->status, $game->has_long_article,
            $long->map(fn ($a) => ScheduleVersion::assignment($a, false)), $states, $posts], JSON_THROW_ON_ERROR));
    }

    public function remove(PpbGame $game,string $version,bool $wholeGame): bool
    {
        if(!$this->enabled())return false;
        $job=DB::transaction(function()use($game,$version){
            $g=PpbGame::whereKey($game->id)->lockForUpdate()->firstOrFail();
            ScheduleVersion::assert($version, self::revision($g, true));
            if($g->hasUnresolvedWp())$this->reject('WP 發布結果待查，不能刪除。');
            $rows=DB::table('ppb_line_manuscript_states as m')->join('ppb_assignments as a','a.id','=','m.assignment_id')
                ->where('a.game_id',$g->id)->where('a.kind','long')->whereNotNull('m.wp_post_id')->lockForUpdate()->get(['m.*']);
            if($rows->isEmpty())return null;
            $subjects=DB::table('ppb_submissions')->whereIn('assignment_id',$rows->pluck('assignment_id'))->pluck('id');
            if((DB::table('ppb_evaluation_attendance')->whereIn('waived_submission_id',$subjects)->exists()||\App\Services\Ppb\Evaluation\AttendanceWaivers::references($subjects)))$this->reject('長文仍有評鑑豁免關聯，請先核對後再刪除。');
            foreach($rows as $row){
                if($row->wp_site!=='https://csdatw.com'||!in_array($row->wp_status,['published','deleted'],true))$this->reject('長文發布狀態待核對，不能刪除。');
                DB::table('ppb_line_manuscript_states')->where('assignment_id',$row->assignment_id)->update(['wp_status'=>'processing','updated_at'=>now()]);
            }
            return ['game'=>$g,'rows'=>$rows,'revision'=>$version];
        });if(!$job)return false;
        try{
            foreach($job['rows'] as $row){
                if($row->wp_status!=='deleted'){
                    $res=Http::withBasicAuth(config('ppb_line.wp_user'),config('ppb_line.wp_app_password'))->withoutRedirecting()->timeout(30)
                        ->post('https://csdatw.com/wp-json/yl/v1/delete-post',['post_id'=>(int)$row->wp_post_id,'force'=>true]);
                    if(!$res->successful() || $res->json('ok')!==true)throw new \RuntimeException();
                }
                DB::table('ppb_line_manuscript_states')->where('assignment_id',$row->assignment_id)->update(['wp_status'=>'deleted','updated_at'=>now()]);
                if(!$wholeGame)DB::table('ppb_publications')->where('game_id',$game->id)->where('wp_site','https://csdatw.com')->where('wp_post_id',(string)$row->wp_post_id)->update(['status'=>'failed','verified_at'=>null,'updated_at'=>now()]);
                LineAudit::event($game->id,'line.long_deleted',['assignment_id'=>(int)$row->assignment_id,'post_id'=>(int)$row->wp_post_id]);
            }
            // Review B1: whole-game requests delete WP long posts only. The controller must
            // still invoke ScheduleManager, preserving every local history/numbering gate.
            if($wholeGame)return true;
            DB::transaction(function()use($job){
                $g=PpbGame::whereKey($job['game']->id)->lockForUpdate()->firstOrFail();
                ScheduleVersion::assert($job['revision'], self::revision($g, true));
                $ids=DB::table('ppb_assignments')->where('game_id',$g->id)->where('kind','long')->lockForUpdate()->pluck('id');
                $subIds=DB::table('ppb_submissions')->whereIn('assignment_id',$ids)->pluck('id');
                // Preserve evaluation history: a referenced waiver needs explicit reconciliation, never cascade it away.
                if((DB::table('ppb_evaluation_attendance')->whereIn('waived_submission_id',$subIds)->exists()||\App\Services\Ppb\Evaluation\AttendanceWaivers::references($subIds)))$this->reject('長文仍有評鑑豁免關聯，請先核對後再刪除。');
                foreach(['ppb_manuscript_drafts','ppb_line_manuscript_states','ppb_substitutions','ppb_expert_publications'] as $table)
                    if(Schema::hasTable($table))DB::table($table)->whereIn('assignment_id',$ids)->delete();
                DB::table('ppb_submissions')->whereIn('assignment_id',$ids)->delete();
                DB::table('ppb_assignments')->whereIn('id',$ids)->delete();

            });
            return true;
        }catch(\Throwable $e){
            DB::table('ppb_line_manuscript_states')->whereIn('assignment_id',$job['rows']->pluck('assignment_id'))->where('wp_status','processing')->update(['wp_status'=>'uncertain','updated_at'=>now()]);
            LineAudit::event($game->id,'line.long_delete_uncertain',[]);
            $this->reject('長文刪除未完成，請先核對 WordPress 狀態，不會自動重試。');
        }
    }
}
