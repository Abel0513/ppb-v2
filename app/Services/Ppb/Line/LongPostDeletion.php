<?php
namespace App\Services\Ppb\Line;

use App\Models\PpbGame;
use App\Services\Ppb\ScheduleVersion;
use Illuminate\Support\Facades\{DB,Http,Schema};
use Illuminate\Validation\ValidationException;

/** ADM:1460-1467,1754-1757 / WPF:1084-1092. Never deletes an Expert post. */
class LongPostDeletion
{
    private function reject(string $message): never {throw ValidationException::withMessages(['schedule'=>$message]);}
    private function enabled(): bool
    {
        return config('ppb_line.enabled') && config('ppb_line.mode')==='production' && app(LinePolicy::class)->ready()
            && config('ppb_line.wp_delete_enabled') && config('ppb_line.wp_site')==='https://csdatw.com'
            && config('ppb_line.wp_user') && config('ppb_line.wp_app_password');
    }
    public function remove(PpbGame $game,string $version,bool $wholeGame): bool
    {
        if(!$this->enabled())return false;
        $job=DB::transaction(function()use($game,$version){
            $g=PpbGame::whereKey($game->id)->lockForUpdate()->firstOrFail();ScheduleVersion::assert($version,ScheduleVersion::game($g));
            if($g->hasUnresolvedWp())$this->reject('WP 發布結果待查，不能刪除。');
            $rows=DB::table('ppb_line_manuscript_states as m')->join('ppb_assignments as a','a.id','=','m.assignment_id')
                ->where('a.game_id',$g->id)->where('a.kind','long')->whereNotNull('m.wp_post_id')->lockForUpdate()->get(['m.*']);
            if($rows->isEmpty())return null;
            $subjects=DB::table('ppb_submissions')->whereIn('assignment_id',$rows->pluck('assignment_id'))->pluck('id');
            if(DB::table('ppb_evaluation_attendance')->whereIn('waived_submission_id',$subjects)->exists())$this->reject('長文仍有評鑑豁免關聯，請先核對後再刪除。');
            foreach($rows as $row){
                if($row->wp_site!=='https://csdatw.com'||!in_array($row->wp_status,['published','deleted'],true))$this->reject('長文發布狀態待核對，不能刪除。');
                DB::table('ppb_line_manuscript_states')->where('assignment_id',$row->assignment_id)->update(['wp_status'=>'processing','updated_at'=>now()]);
            }
            return ['game'=>$g,'rows'=>$rows];
        });if(!$job)return false;
        try{
            foreach($job['rows'] as $row){
                if($row->wp_status!=='deleted'){
                    $res=Http::withBasicAuth(config('ppb_line.wp_user'),config('ppb_line.wp_app_password'))->withoutRedirecting()->timeout(30)
                        ->post('https://csdatw.com/wp-json/yl/v1/delete-post',['post_id'=>(int)$row->wp_post_id,'force'=>true]);
                    if(!$res->successful() || $res->json('ok')!==true)throw new \RuntimeException();
                }
                DB::table('ppb_line_manuscript_states')->where('assignment_id',$row->assignment_id)->update(['wp_status'=>'deleted','updated_at'=>now()]);
                DB::table('ppb_publications')->where('game_id',$game->id)->where('wp_site','https://csdatw.com')->where('wp_post_id',(string)$row->wp_post_id)->update(['status'=>'failed','verified_at'=>null,'updated_at'=>now()]);
                LineAudit::event($game->id,'line.long_deleted',['assignment_id'=>(int)$row->assignment_id,'post_id'=>(int)$row->wp_post_id]);
            }
            DB::transaction(function()use($job,$wholeGame){
                $g=PpbGame::whereKey($job['game']->id)->lockForUpdate()->firstOrFail();
                ScheduleVersion::assert(ScheduleVersion::game($job['game']),ScheduleVersion::game($g));
                $ids=DB::table('ppb_assignments')->where('game_id',$g->id)->when(!$wholeGame,fn($q)=>$q->where('kind','long'))->lockForUpdate()->pluck('id');
                $subIds=DB::table('ppb_submissions')->whereIn('assignment_id',$ids)->pluck('id');
                // Preserve evaluation history: a referenced waiver needs explicit reconciliation, never cascade it away.
                if(DB::table('ppb_evaluation_attendance')->whereIn('waived_submission_id',$subIds)->exists())$this->reject('長文仍有評鑑豁免關聯，請先核對後再刪除。');
                foreach(['ppb_manuscript_drafts','ppb_line_manuscript_states','ppb_substitutions','ppb_expert_publications'] as $table)
                    if(Schema::hasTable($table))DB::table($table)->whereIn('assignment_id',$ids)->delete();
                DB::table('ppb_submissions')->whereIn('assignment_id',$ids)->delete();
                DB::table('ppb_assignments')->whereIn('id',$ids)->delete();
                if($wholeGame){
                    DB::table('ppb_evaluation_attendance')->where('game_id',$g->id)->delete();
                    DB::table('ppb_publications')->where('game_id',$g->id)->delete();
                    if(Schema::hasTable('ppb_game_expert_publications'))DB::table('ppb_game_expert_publications')->where('game_id',$g->id)->delete();
                    // WP Expert is deliberately untouched. Preserve manuscript versions and schedule audit events.
                    $g->delete();
                }
            });
            return true;
        }catch(\Throwable $e){
            DB::table('ppb_line_manuscript_states')->whereIn('assignment_id',$job['rows']->pluck('assignment_id'))->where('wp_status','processing')->update(['wp_status'=>'uncertain','updated_at'=>now()]);
            LineAudit::event($game->id,'line.long_delete_uncertain',[]);
            $this->reject('長文刪除未完成，請先核對 WordPress 狀態，不會自動重試。');
        }
    }
}
