<?php
namespace App\Services\Ppb\Schedule;
use Illuminate\Support\Facades\{DB,Schema};
class VerifiedFixtureFilter
{
    private bool $reported=false;
    public function verifiedKeys():?array
    {
        if(!Schema::hasTable('ppb_schedule_sync_states'))return null;
        $s=DB::table('ppb_schedule_sync_states')->where('name',OfficialScheduleSync::NAME)->first();if(!$s?->applied_at)return null;
        $keys=json_decode((string)$s->verified_keys);
        if(!is_array($keys)||!array_is_list($keys)||array_filter($keys,fn($v)=>!is_string($v))||!preg_match('/^[a-f0-9]{64}$/D',(string)$s->fingerprint)){
            if(!$this->reported){$this->reported=true;report(new ScheduleSyncException('VERIFIED_FIXTURES_STATE_CORRUPT'));}return [];
        }
        return array_fill_keys($keys,true);
    }
    public function accepts(object $r,?array $keys):bool{return $keys===null||isset($keys[FixtureIdentity::key(FixtureIdentity::row($r))]);}
}
