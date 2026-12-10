<?php
namespace App\Services\Ppb\Schedule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{Cache,DB,Schema,Storage};
class OfficialScheduleSync
{
    public const NAME='official_betschedule_v1';
    public function __construct(private OfficialScheduleFeed $feed,private OfficialSchedulePlanner $planner){}
    private function state(bool $lock=false):?object
    {
        $q=DB::table('ppb_schedule_sync_states')->where('name',self::NAME);return ($lock?$q->lockForUpdate():$q)->first();
    }
    private function existing(bool $lock=false):array
    {
        $q=DB::table('ppb_sport_fixtures')->orderBy('id');$fixtures=($lock?$q->lockForUpdate():$q)->get();
        $q=DB::table('ppb_games')->whereNotNull('fixture_id');$ids=($lock?$q->lockForUpdate():$q)->pluck('fixture_id')->map(fn($id)=>(int)$id)->all();
        return $fixtures->map(fn($r)=>FixtureIdentity::row((array)$r+['protected'=>in_array((int)$r->id,$ids,true)]))->all();
    }
    private function previous(?object $s):?array
    {
        if(!$s?->applied_at)return null;
        $keys=json_decode((string)$s->verified_keys);
        if(!is_array($keys)||!array_is_list($keys)||array_filter($keys,fn($k)=>!is_string($k))||!preg_match('/^[a-f0-9]{64}$/D',(string)$s->fingerprint))throw new ScheduleSyncException('STATE_CORRUPT');
        return $keys;
    }
    public function build(array $snapshot,array $existing,?object $s):array
    {
        $previous=$this->previous($s);
        if($s?->applied_at){
            if($snapshot['udt']<(int)$s->udt)throw new ScheduleSyncException('OLDER_OFFICIAL_SNAPSHOT');
            if($snapshot['udt']===(int)$s->udt&&!hash_equals((string)$s->fingerprint,$snapshot['fingerprint']))throw new ScheduleSyncException('OFFICIAL_SNAPSHOT_CONFLICT');
        }
        usort($existing,fn($a,$b)=>$a['id']<=>$b['id']);
        $plan=$this->planner->plan($snapshot['rows'],$existing,CarbonImmutable::now('Asia/Taipei')->format('Y-m-d H:i:s'),$previous);
        $sorted=array_map(fn($r)=>[$r['id'],$r['sport'],$r['league'],$r['away'],$r['home'],$r['game_time']],$existing);
        $digest=hash('sha256',json_encode([$snapshot['udt'],$snapshot['fingerprint'],$sorted,$plan],JSON_THROW_ON_ERROR));
        $counts=$this->planner->counts($plan)+['rows'=>count($snapshot['rows']),'existing'=>count($existing)];
        $reason=$previous===null?'first_application':(count($snapshot['rows'])<(int)$s->row_count*0.5?'row_count_drop':($counts['previous_removed']>max(5,(int)$s->row_count*0.25)?'previous_removed_high':null));
        return compact('plan','digest','counts','reason')+['existing'=>$sorted,'unchanged'=>$s?->applied_at&&$snapshot['udt']===(int)$s->udt&&hash_equals((string)$s->fingerprint,$snapshot['fingerprint'])];
    }
    private function privateJson(string $path,array $data):void
    {
        try{$bytes=json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);$disk=Storage::disk('local');if(!$disk->put($path,$bytes,['visibility'=>'private'])||!hash_equals(hash('sha256',$bytes),hash('sha256',$disk->get($path))))throw new \RuntimeException();}
        catch(\Throwable $e){throw new ScheduleSyncException('PRIVATE_STORAGE_FAILED');}
    }
    public function verify(array $snapshot,array $before,array $plan):bool
    {
        $after=$this->existing();if(count($after)!==count($before)+count($plan['insert'])-count($plan['delete']))return false;
        $groups=[];foreach($after as$r)if($r['game_time']!==null)$groups[FixtureIdentity::key($r)][]=$r;
        foreach($snapshot['rows']as$r){$g=$groups[FixtureIdentity::key($r)]??[];if(!$g)return false;if(count($g)>1&&count(array_filter($g,fn($x)=>$x['protected']))!==count($g))return false;}
        return true;
    }
    public function run(bool $explicitPreview=false,?string $approve=null):array
    {
        $started=now();$mode=$explicitPreview?'preview':($approve!==null||config('ppb_schedule.sync_mode')==='apply'?'apply':'preview');
        $result=['result'=>'disabled','exit'=>0,'mode'=>$mode,'counts'=>[],'udt'=>null,'digest'=>null];$lock=null;$pendingBackup=null;$rollbackSnapshot=null;$mutationFailed=false;
        try{
            if(!$explicitPreview&&!config('ppb_schedule.sync_enabled')){if($approve!==null)$result['exit']=1;return $result;}
            if($approve!==null&&(!preg_match('/^[a-f0-9]{64}$/D',$approve)||$explicitPreview))throw new ScheduleSyncException('APPROVAL_INVALID');
            $lock=Cache::lock('ppb:official-schedule-sync',300);if(!$lock->get())return $result=array_replace($result,['result'=>'busy']);
            $snapshot=$this->feed->fetch();$result['udt']=$snapshot['udt'];
            if($mode==='preview'){
                $built=$this->build($snapshot,$this->existing(),$this->state());$result=array_replace($result,array_intersect_key($built,['digest'=>1,'counts'=>1]));
                $result['result']=$built['unchanged']?'unchanged':($built['reason']?'review_required':'preview');
                // Explicit --preview is stricter: history only, never creates/updates the state or writes files.
                if(!$explicitPreview&&$built['reason'])DB::transaction(function()use($snapshot,&$result){
                    DB::table('ppb_schedule_sync_states')->insertOrIgnore(['name'=>self::NAME,'row_count'=>0,'created_at'=>now(),'updated_at'=>now()]);
                    $s=$this->state(true);$b=$this->build($snapshot,$this->existing(true),$s);$this->review($snapshot,$b);$result['digest']=$b['digest'];$result['counts']=$b['counts'];
                });
                return $result;
            }
            $result=DB::transaction(function()use($snapshot,$approve,$result,&$pendingBackup,&$mutationFailed,&$rollbackSnapshot){
                $rollbackSnapshot=[$this->state(),DB::table('ppb_sport_fixtures')->orderBy('id')->get()->all()];
                DB::table('ppb_schedule_sync_states')->insertOrIgnore(['name'=>self::NAME,'row_count'=>0,'created_at'=>now(),'updated_at'=>now()]);
                $s=$this->state(true);$before=$this->existing(true);$b=$this->build($snapshot,$before,$s);$r=array_replace($result,['digest'=>$b['digest'],'counts'=>$b['counts']]);
                if($approve!==null&&!hash_equals($b['digest'],$approve))throw new ScheduleSyncException('APPROVAL_MISMATCH');
                if($b['unchanged'])return array_replace($r,['result'=>'unchanged']);
                if($b['reason']&&$approve===null){$this->review($snapshot,$b);return array_replace($r,['result'=>'review_required']);}
                $raw=DB::table('ppb_sport_fixtures')->orderBy('id')->get()->map(fn($r)=>(array)$r)->all();
                $pendingBackup='schedule-sync/backups/'.now()->format('Ymd-His-u').'-'.$snapshot['udt'].'.json';
                $this->privateJson($pendingBackup,$raw);
                try {
                foreach($b['plan']['delete']as$d)DB::table('ppb_sport_fixtures')->where('id',$d['id'])->delete();
                foreach($b['plan']['update']as$u)DB::table('ppb_sport_fixtures')->where('id',$u['id'])->update(FixtureIdentity::columns($u['row'])+['updated_at'=>now()]);
                foreach($b['plan']['insert']as$i)DB::table('ppb_sport_fixtures')->insert(FixtureIdentity::columns($i)+['source'=>self::NAME,'source_id'=>sha1(FixtureIdentity::key($i)),'created_at'=>now(),'updated_at'=>now()]);
                if(!$this->verify($snapshot,$before,$b['plan']))throw new ScheduleSyncException('verification_failed');
                DB::table('ppb_schedule_sync_states')->where('name',self::NAME)->update(['udt'=>$snapshot['udt'],'row_count'=>count($snapshot['rows']),'fingerprint'=>$snapshot['fingerprint'],'verified_keys'=>json_encode($b['plan']['verified_keys'],JSON_THROW_ON_ERROR),'applied_at'=>now(),'review_digest'=>null,'review_reason'=>null,'review_plan_path'=>null,'last_run_at'=>now(),'last_mode'=>'apply','last_result'=>'applied','last_counts'=>json_encode($b['counts']),'updated_at'=>now()]);
                return array_replace($r,['result'=>'applied']);
                } catch(\Throwable $e) { $mutationFailed=true; throw $e; }
            }); // No retries around transaction/commit uncertainty.
            if($result['result']==='applied'){try{$files=Storage::disk('local')->files('schedule-sync/backups');sort($files,SORT_STRING);foreach(array_slice($files,0,max(0,count($files)-30))as$f)if(!Storage::disk('local')->delete($f))throw new \RuntimeException();}catch(\Throwable $e){$result['counts']['backup_cleanup_failed']=1;}}
            return $result;
        }catch(ScheduleSyncException $e){$result['result']=$e->getMessage();$result['exit']=1;return $result;}
        catch(\Throwable $e){$result['result']=$mode==='apply'?'uncertain_commit':'error';$result['exit']=1;return $result;}
        finally{
            // Delete a failed attempt's file only after proving the SQL rollback restored both snapshots.
            // Commit uncertainty retains recovery material; no blind cleanup or transaction retry.
            if($mutationFailed&&$pendingBackup&&$rollbackSnapshot){try {
                $after=[$this->state(),DB::table('ppb_sport_fixtures')->orderBy('id')->get()->all()];
                if(DB::transactionLevel()===0&&json_encode($after,JSON_THROW_ON_ERROR)===json_encode($rollbackSnapshot,JSON_THROW_ON_ERROR))Storage::disk('local')->delete($pendingBackup);
            } catch(\Throwable $ignored) {}}
            if($lock)$lock->release();
            // History is bounded and contains only numbers/codes, never fixtures, input or exception messages.
            try{if(Schema::hasTable('ppb_schedule_sync_runs')){DB::table('ppb_schedule_sync_runs')->insert(['mode'=>$mode,'result'=>$result['result'],'udt'=>$result['udt'],'digest'=>$result['digest'],'counts'=>json_encode($result['counts']),'started_at'=>$started,'finished_at'=>now()]);$cut=DB::table('ppb_schedule_sync_runs')->orderByDesc('id')->skip(199)->value('id');if($cut)DB::table('ppb_schedule_sync_runs')->where('id','<',$cut)->delete();}}catch(\Throwable $e){/* Never expose the original query/exception. */}
        }
    }
    private function review(array $snapshot,array $built):void
    {
        $path='schedule-sync/review/'.$built['digest'].'.json';$this->privateJson($path,['udt'=>$snapshot['udt'],'fingerprint'=>$snapshot['fingerprint'],'digest'=>$built['digest'],'reason'=>$built['reason'],'existing'=>$built['existing'],'plan'=>$built['plan'],'counts'=>$built['counts']]);
        DB::table('ppb_schedule_sync_states')->where('name',self::NAME)->update(['review_digest'=>$built['digest'],'review_reason'=>$built['reason'],'review_plan_path'=>$path,'last_run_at'=>now(),'last_mode'=>config('ppb_schedule.sync_mode')==='apply'?'apply':'preview','last_result'=>'review_required','last_counts'=>json_encode($built['counts']),'updated_at'=>now()]);
    }
}
