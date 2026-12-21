<?php
namespace Tests\Feature;

use Illuminate\Support\Facades\{DB,Http};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LineSqliteFixture;
use Tests\TestCase;

class LinePortalSessionTest extends TestCase
{
    use LineSqliteFixture;
    public static function deniedCases(): array
    {
        $cases=[];
        foreach(['missing'=>'LINE_SESSION_MISSING','expired'=>'LINE_SESSION_EXPIRED','hash'=>'LINE_SESSION_REVOKED',
            'context'=>'LINE_SESSION_CONTEXT','other'=>'LINE_SESSION_REVOKED','deleted'=>'LINE_SESSION_REVOKED','inactive'=>'LINE_SESSION_REVOKED'] as $state=>$reason)
            foreach(['upload','longtext','content'] as $endpoint)$cases[$state.'-'.$endpoint]=[$state,$endpoint,$reason];
        return $cases;
    }
    #[DataProvider('deniedCases')]
    public function test_invalid_session_never_reaches_business_mutations(string $state,string $endpoint,string $reason): void
    {
        $this->lineDatabase();$identity=$this->lineIdentity();
        match($state){
            'expired'=>$identity['expires']=time()-1,
            'hash'=>$identity['user_hash']='wrong-hash',
            'context'=>$identity['context']='wrong-context',
            'other'=>$identity['analyst_id']=8,
            'deleted'=>DB::table('ppb_line_bindings')->where('analyst_id',7)->delete(),
            'inactive'=>DB::table('ppb_analysts')->where('id',7)->update(['status'=>'inactive']),
            default=>null,
        };
        if($state!=='missing')$this->withSession(['ppb_line_identity'=>$identity]);
        $before=$this->businessSnapshot();$writes=[];
        DB::listen(function($q)use(&$writes){if(preg_match('/^\s*(insert|update|delete|replace)/i',$q->sql)&&preg_match('/ppb_submissions|ppb_schedule_events/',$q->sql))$writes[]=$q->sql;});
        $payload=['analyst_id'=>8,'line_id'=>'U'.str_repeat('b',32),'pick_id'=>3,'recommend_pick'=>'spoof target',
            'short_analysis'=>'spoof content','text'=>'spoof long','mode'=>'text','revision_token'=>str_repeat('a',64),'request_id'=>'773e4a58-27ad-45d7-a415-e7ea4d8c4414'];
        $response=$endpoint==='content'
            ?$this->getJson('https://v2.csdatw.xyz/liff/longtext/content/2?'.http_build_query(['analyst_id'=>8,'line_id'=>$payload['line_id']]))
            :$this->postJson('https://v2.csdatw.xyz/liff/'.$endpoint,$payload);
        $response->assertForbidden()->assertHeader('X-Ppb-Line-Reason',$reason);
        self::assertSame($before,$this->businessSnapshot());self::assertSame([],$writes);Http::assertNothingSent();
    }
    public function test_valid_session_cannot_choose_another_actor_with_request_fields(): void
    {
        $this->lineDatabase();$this->withSession(['ppb_line_identity'=>$this->lineIdentity()]);$before=$this->businessSnapshot();
        foreach(['upload','longtext'] as $page)$this->postJson('https://v2.csdatw.xyz/liff/'.$page,[
            'pick_id'=>$page==='longtext'?1:3,'analyst_id'=>8,'line_id'=>'U'.str_repeat('b',32),
            'request_id'=>'773e4a58-27ad-45d7-a415-e7ea4d8c4414','revision_token'=>str_repeat('a',64),
            'recommend_pick'=>'spoof','short_analysis'=>'spoof','text'=>'spoof','mode'=>'text',
        ])->assertUnprocessable()->assertJsonValidationErrors(['analyst_id','line_id']);
        $this->getJson('https://v2.csdatw.xyz/liff/longtext/content/1?analyst_id=8&line_id=spoof')->assertOk()->assertJsonPath('content','PRIVATE_7');
        $this->getJson('https://v2.csdatw.xyz/liff/longtext/content/2?analyst_id=8&line_id=spoof')->assertNotFound();
        self::assertSame($before,$this->businessSnapshot());Http::assertNothingSent();
    }

    public function test_stats_redirect_uses_verified_session_unified_id_and_ignores_query_impersonation():void {
        $this->lineDatabase();$this->withSession(['ppb_line_identity'=>$this->lineIdentity()]);
        $subjects=\Mockery::mock(\App\Services\Ppb\Evaluation\EvaluationSubjects::class);$subjects->shouldReceive('forNative')->with(7)->andReturn(['type'=>'legacy','id'=>4]);$this->app->instance(\App\Services\Ppb\Evaluation\EvaluationSubjects::class,$subjects);
        $this->get('https://v2.csdatw.xyz/liff/stats?id=999&month=2026-01')->assertRedirect('https://v2.csdatw.xyz/eveonline_AdminSchedule_analyststatsLiff.html?id=4&month=2026-01');
    }
    public function test_native_verified_liff_session_uses_allocated_public_id():void {
        $this->lineDatabase();$this->withSession(['ppb_line_identity'=>$this->lineIdentity()]);
        DB::statement('CREATE TABLE ppb_public_analyst_ids (public_id INTEGER PRIMARY KEY,subject_type TEXT,subject_id INTEGER)');DB::table('ppb_public_analyst_ids')->insert(['public_id'=>88,'subject_type'=>'v2','subject_id'=>7]);
        $subjects=\Mockery::mock(\App\Services\Ppb\Evaluation\EvaluationSubjects::class);$subjects->shouldReceive('forNative')->with(7)->andReturn(['type'=>'v2','id'=>7]);$this->app->instance(\App\Services\Ppb\Evaluation\EvaluationSubjects::class,$subjects);
        $this->get('https://v2.csdatw.xyz/liff/stats')->assertRedirect('https://v2.csdatw.xyz/eveonline_AdminSchedule_analyststatsLiff.html?id=88');
    }
}
