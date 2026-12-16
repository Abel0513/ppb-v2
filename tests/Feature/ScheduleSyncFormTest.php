<?php
namespace Tests\Feature;
use App\Services\Ppb\Schedule\{FixtureIdentity,OfficialScheduleSync,VerifiedFixtureFilter};
use App\Models\PpbGame;
use App\Services\Ppb\ScheduleVersion;
use Illuminate\Support\Facades\{DB,Http,Exceptions};
use Tests\Support\ScheduleSyncFixture;
use Tests\TestCase;
class ScheduleSyncFormTest extends TestCase
{
    use ScheduleSyncFixture;
    private function setupForm():void{$this->scheduleDatabase();$this->staff();$this->fixture();}
    private function approved(array $ids=[1]):void
    {
        $keys=[];foreach($ids as$id)$keys[]=FixtureIdentity::key(FixtureIdentity::row(DB::table('ppb_sport_fixtures')->where('id',$id)->first()));
        DB::table('ppb_schedule_sync_states')->insert(['name'=>OfficialScheduleSync::NAME,'udt'=>now()->getTimestampMs(),'row_count'=>count($keys),'fingerprint'=>str_repeat('a',64),'verified_keys'=>json_encode($keys),'applied_at'=>now()]);
    }
    private function payload(array $more=[]):array
    {
        $id=$more['fixture_id']??1;$f=DB::table('ppb_sport_fixtures')->where('id',$id)->first();return ['short'=>[1=>11,2=>12,3=>13,4=>14,5=>15],'bonus_id'=>16,'reviewer_analyst_id'=>21]+$more+['game_type'=>1,'match_date'=>'2026-12-10','match_time'=>'11:00','matchup_mode'=>'fixture','fixture_id'=>$id,'fixture_stamp'=>$f?FixtureIdentity::stamp($f):null,'play_type'=>5,'manual_play'=>'測試'];
    }
    public function test_no_state_is_unfiltered_then_only_verified_are_listed_with_stamps():void
    {
        $this->setupForm();$this->fixture(2,['home_team'=>'Other']);$this->fixture(3);$url='https://v2.csdatw.xyz/admin/games/form-options?date=2026-12-10';$before=$this->snapshot();$r=$this->getJson($url)->assertOk();self::assertCount(2,$r->json('fixtures'));self::assertSame(FixtureIdentity::stamp(DB::table('ppb_sport_fixtures')->where('id',1)->first()),$r->json('fixtures.0.stamp'));
        $this->approved();$r=$this->getJson($url)->assertOk();self::assertCount(1,$r->json('fixtures'));self::assertSame(1,$r->json('fixtures.0.id'));self::assertSame($before,$this->snapshot());$this->get('https://v2.csdatw.xyz/admin/games/create?match_date=2026-12-10')->assertOk()->assertSee('name="fixture_stamp"',false)->assertSee('data-stamp="',false)->assertDontSee('測試客@Other');Http::assertNothingSent();
    }
    public function test_corrupt_state_fails_closed_and_reports_only_sanitized_code_once():void
    {
        $this->setupForm();$this->approved();DB::table('ppb_schedule_sync_states')->update(['verified_keys'=>'broken']);Exceptions::fake();$filter=app(VerifiedFixtureFilter::class);self::assertSame([],$filter->verifiedKeys());self::assertSame([],$filter->verifiedKeys());Exceptions::assertReportedCount(1);$this->getJson('https://v2.csdatw.xyz/admin/games/form-options?date=2026-12-10')->assertOk()->assertJsonCount(0,'fixtures');Http::assertNothingSent();
    }
    public function test_new_selection_requires_current_stamp_even_without_accepted_state():void
    {
        $this->setupForm();$payload=$this->payload();$this->postJson('https://v2.csdatw.xyz/admin/games',$payload+[])->assertRedirect();self::assertSame(1,DB::table('ppb_games')->count());self::assertSame(DB::table('ppb_sport_fixtures')->where('id',1)->value('starts_at'),DB::table('ppb_games')->value('starts_at'));$payload['fixture_stamp']=str_repeat('0',40);$this->postJson('https://v2.csdatw.xyz/admin/games',$payload)->assertUnprocessable()->assertJsonValidationErrors('fixture_id')->assertJsonPath('errors.fixture_id.0','賽程已更新，請重新整理後選擇');self::assertSame(1,DB::table('ppb_games')->count());
    }
    public function test_fixture_changed_after_form_load_or_removed_from_verified_cannot_be_submitted():void
    {
        $this->setupForm();$this->approved();$payload=$this->payload();DB::table('ppb_sport_fixtures')->where('id',1)->update(['starts_at'=>'2026-12-10 05:00:00']);$this->postJson('https://v2.csdatw.xyz/admin/games',$payload)->assertUnprocessable()->assertJsonValidationErrors('fixture_id');$payload=$this->payload();$this->postJson('https://v2.csdatw.xyz/admin/games',$payload)->assertUnprocessable()->assertJsonValidationErrors('fixture_id');self::assertSame(0,DB::table('ppb_games')->count());Http::assertNothingSent();
    }
    public function test_existing_binding_still_visible_and_editable_outside_verified():void
    {
        $this->setupForm();$this->postJson('https://v2.csdatw.xyz/admin/games',$this->payload())->assertRedirect();$game=PpbGame::firstOrFail();$this->approved([]);$this->getJson('https://v2.csdatw.xyz/admin/games/form-options?date=2026-12-20&fixture_id=1')->assertOk()->assertJsonPath('fixtures.0.id',1)->assertJsonPath('fixtures.0.label','12/10 12:00｜美國職籃 測試客@測試主');
        $this->get('https://v2.csdatw.xyz/admin/games/'.$game->id.'/edit?match_date=2026-12-20')->assertOk()->assertSee('12/10 12:00｜美國職籃 測試客@測試主');
        $this->putJson('https://v2.csdatw.xyz/admin/games/'.$game->id,$this->payload(['revision_token'=>ScheduleVersion::game($game),'fixture_stamp'=>null,'notes'=>'原綁定沿用']))->assertRedirect();self::assertSame(1,(int)$game->fresh()->fixture_id);
        DB::table('ppb_sport_fixtures')->where('id',1)->update(['starts_at'=>null]);
        $this->getJson('https://v2.csdatw.xyz/admin/games/form-options?date=2026-12-20&fixture_id=1')->assertOk()->assertJsonPath('fixtures.0.label','時間未定｜美國職籃 測試客@測試主');
        $this->get('https://v2.csdatw.xyz/admin/games/'.$game->id.'/edit')->assertOk()->assertSee('時間未定｜美國職籃 測試客@測試主');Http::assertNothingSent();
    }
    public function test_status_page_and_jbot_form_never_expose_token_and_application_is_explicit():void
    {
        $this->setupForm();$secret=bin2hex(random_bytes(24));config(['ppb_schedule.jbot_enabled'=>true,'ppb_schedule.jbot_token'=>$secret]);$this->approved();DB::table('ppb_schedule_sync_states')->update(['review_digest'=>str_repeat('c',64),'review_reason'=>'row_count_drop']);
        // Owner 2026-12-16 removed the status page; the sync command and tables stay.
        $this->get('https://v2.csdatw.xyz/admin/schedule-sync')->assertNotFound();
        $html=$this->get('https://v2.csdatw.xyz/admin/games/create?match_date=2026-12-10')->assertOk()->assertDontSee('從 JBOT 帶入建議編號')->assertDontSee($secret,false)->getContent();
        foreach(['jbotSuggest','jbotApply','suggestionEpoch','jbot-suggestion','clearJbot'] as $removed)self::assertStringNotContainsString($removed,$html);
        self::assertStringNotContainsString('name="lottery_no"',$html); // M1: the old 新增賽事 dialog has no lottery field; the number is filled on edit.
        self::assertStringContainsString('refreshFixtureStamp',$html);
        config(['ppb_schedule.jbot_enabled'=>false]);$this->get('https://v2.csdatw.xyz/admin/games/create')->assertOk()->assertDontSee('id="jbotSuggest"',false);Http::assertNothingSent();
    }
    public function test_permission_is_required_for_both_readonly_admin_endpoints():void
    {
        $this->setupForm();$this->staff(false);$this->get('https://v2.csdatw.xyz/admin/schedule-sync')->assertNotFound();$this->getJson('https://v2.csdatw.xyz/admin/games/jbot-suggestion?fixture_id=1')->assertForbidden();Http::assertNothingSent();
    }
    public function test_malformed_stamp_has_the_same_refresh_error_without_business_writes():void
    {
        $this->setupForm();$this->postJson('https://v2.csdatw.xyz/admin/games',$this->payload(['fixture_stamp'=>['bad']]))->assertUnprocessable()->assertJsonPath('errors.fixture_id.0','賽程已更新，請重新整理後選擇');self::assertSame(0,DB::table('ppb_games')->count());
    }
    public function test_published_number_readonly_does_not_show_jbot_button():void
    {
        $this->setupForm();config(['ppb_schedule.jbot_enabled'=>true,'ppb_schedule.jbot_token'=>bin2hex(random_bytes(24))]);
        $this->postJson('https://v2.csdatw.xyz/admin/games',$this->payload(['lottery_no'=>'123']))->assertRedirect();$game=PpbGame::firstOrFail();DB::table('ppb_games')->where('id',$game->id)->update(['wp_locked_at'=>now()]);
        $html=$this->get('https://v2.csdatw.xyz/admin/games/'.$game->id.'/edit')->assertOk()->assertDontSee('id="jbotSuggest"',false)->getContent();$dom=new \DOMDocument;@$dom->loadHTML($html);$x=new \DOMXPath($dom);self::assertTrue($x->query('//input[@name="lottery_no"]')->item(0)->hasAttribute('readonly'));Http::assertNothingSent();
    }

    public function test_placeholder_number_fill_can_suggest_from_the_locked_bound_fixture():void
    {
        $this->setupForm();config(['ppb_schedule.jbot_enabled'=>true,'ppb_schedule.jbot_token'=>bin2hex(random_bytes(24))]);$this->postJson('https://v2.csdatw.xyz/admin/games',$this->payload())->assertRedirect();$game=PpbGame::firstOrFail();DB::table('ppb_games')->where('id',$game->id)->update(['wp_locked_at'=>now()]);
        $this->mock(\App\Services\Ppb\Line\LineOperations::class)->shouldReceive('canFillLotteryNumber')->andReturn(true);
        $html=$this->get('https://v2.csdatw.xyz/admin/games/'.$game->id.'/edit')->assertOk()->assertDontSee('id="jbotSuggest"',false)->assertSee('id="fixtureSelect"',false)->getContent();self::assertStringContainsString('refreshFixtureStamp',$html);$dom=new \DOMDocument;@$dom->loadHTML($html);$x=new \DOMXPath($dom);self::assertFalse($x->query('//input[@name="lottery_no"]')->item(0)->hasAttribute('readonly'));
        // ADM:1365-1485: the number-only guard does not freeze the rest of the form.
        self::assertFalse($x->query('//input[@name="match_date"]')->item(0)->hasAttribute('readonly'));self::assertFalse($x->query('//select[@id="fixtureSelect"]')->item(0)->hasAttribute('disabled'));Http::assertNothingSent();
    }

}
