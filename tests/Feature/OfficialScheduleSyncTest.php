<?php
namespace Tests\Feature;
use App\Services\Ppb\Schedule\{OfficialScheduleSync,OfficialScheduleFeed,OfficialSchedulePlanner,FixtureIdentity};
use Illuminate\Support\Facades\{DB,Http,Cache,Storage,Artisan,Log};
use Tests\Support\ScheduleSyncFixture;
use Tests\TestCase;
class OfficialScheduleSyncTest extends TestCase
{
    use ScheduleSyncFixture;
    private function setupSync():array{$this->scheduleDatabase();config(['ppb_schedule.sync_enabled'=>true,'ppb_schedule.sync_mode'=>'apply']);$this->fixture();return $this->feed();}
    private function accepted(array $feed,int $count=1,?array $keys=null):void
    {
        $snapshot=app(OfficialScheduleFeed::class)->validate($feed);
        DB::table('ppb_schedule_sync_states')->insert(['name'=>OfficialScheduleSync::NAME,'udt'=>$feed['udt']-1000,'row_count'=>$count,'fingerprint'=>$snapshot['fingerprint'],'verified_keys'=>json_encode($keys??array_map(fn($r)=>FixtureIdentity::key($r),$snapshot['rows'])),'applied_at'=>now()]);
    }
    public function test_first_requires_review_and_exact_approval_applies_with_private_backup():void
    {
        $feed=$this->setupSync();$this->fixture(2,['starts_at'=>'2026-12-09 04:00:00']);Http::fake(['*'=>Http::response($feed)]);$before=$this->snapshot();$sync=app(OfficialScheduleSync::class);
        $preview=$sync->run(true);self::assertSame('review_required',$preview['result']);self::assertSame(0,DB::table('ppb_schedule_sync_states')->count());self::assertCount(0,Storage::disk('local')->allFiles());self::assertSame($before,$this->snapshot());
        $review=$sync->run();self::assertSame('review_required',$review['result']);self::assertSame($preview['digest'],$review['digest']);self::assertSame($before,$this->snapshot());$state=DB::table('ppb_schedule_sync_states')->sole();self::assertNull($state->applied_at);self::assertSame('private',Storage::disk('local')->getVisibility($state->review_plan_path));Storage::disk('public')->assertMissing($state->review_plan_path);
        $wrong=$sync->run(false,str_repeat('0',64));self::assertSame('APPROVAL_MISMATCH',$wrong['result']);self::assertSame(1,$wrong['exit']);self::assertSame($before,$this->snapshot());
        $approved=$sync->run(false,$review['digest']);self::assertSame('applied',$approved['result']);self::assertSame(1,DB::table('ppb_sport_fixtures')->count());$files=Storage::disk('local')->files('schedule-sync/backups');self::assertCount(1,$files);self::assertSame('private',Storage::disk('local')->getVisibility($files[0]));self::assertCount(2,json_decode(Storage::disk('local')->get($files[0]),true));Storage::disk('public')->assertMissing($files[0]);self::assertNotNull(DB::table('ppb_schedule_sync_states')->sole()->applied_at);self::assertNull(DB::table('ppb_schedule_sync_states')->sole()->review_digest);
        self::assertSame('unchanged',$sync->run()['result']);Http::assertSentCount(5);
    }
    public function test_explicit_preview_writes_only_numeric_history_and_never_state_or_files():void
    {
        $feed=$this->setupSync();$this->accepted($feed);$before=$this->snapshot();$state=DB::table('ppb_schedule_sync_states')->get()->toJson();Http::fake(['*'=>Http::response($feed)]);self::assertSame(0,Artisan::call('ppb:sync-official-schedule',['--preview'=>true]));$output=Artisan::output();self::assertStringNotContainsString('測試',$output);self::assertSame($before,$this->snapshot());self::assertSame($state,DB::table('ppb_schedule_sync_states')->get()->toJson());self::assertCount(0,Storage::disk('local')->allFiles());self::assertSame(1,DB::table('ppb_schedule_sync_runs')->count());foreach(json_decode(DB::table('ppb_schedule_sync_runs')->sole()->counts,true)as$n)self::assertIsInt($n);
    }
    public function test_digest_changes_when_existing_or_protection_changes():void
    {
        $feed=$this->setupSync();Http::fake(['*'=>Http::response($feed)]);$sync=app(OfficialScheduleSync::class);$a=$sync->run(true);DB::table('ppb_games')->insert(['id'=>1,'fixture_id'=>1,'status'=>'cancelled']);$b=$sync->run(true);self::assertNotSame($a['digest'],$b['digest']);self::assertSame('APPROVAL_MISMATCH',$sync->run(false,$a['digest'])['result']);self::assertSame(1,DB::table('ppb_sport_fixtures')->count());
    }
    public function test_protected_fixture_does_not_change_and_new_official_row_is_inserted():void
    {
        $feed=$this->setupSync();DB::table('ppb_sport_fixtures')->where('id',1)->update(['starts_at'=>'2026-12-10 00:00:00']);DB::table('ppb_games')->insert(['id'=>1,'fixture_id'=>1,'status'=>'cancelled']);Http::fake(['*'=>Http::response($feed)]);$sync=app(OfficialScheduleSync::class);$review=$sync->run();self::assertSame(1,$review['counts']['protected_kept']);self::assertSame('applied',$sync->run(false,$review['digest'])['result']);self::assertSame('2026-12-10 00:00:00',DB::table('ppb_sport_fixtures')->where('id',1)->value('starts_at'));self::assertSame(2,DB::table('ppb_sport_fixtures')->count());self::assertSame('official_betschedule_v1',DB::table('ppb_sport_fixtures')->where('id',2)->value('source'));
    }
    public function test_older_and_conflicting_snapshot_fail_without_business_changes():void
    {
        $feed=$this->setupSync();$this->accepted($feed);DB::table('ppb_schedule_sync_states')->update(['udt'=>$feed['udt']+1000]);Http::fake(['*'=>Http::response($feed)]);$before=$this->snapshot();$sync=app(OfficialScheduleSync::class);self::assertSame('OLDER_OFFICIAL_SNAPSHOT',$sync->run()['result']);DB::table('ppb_schedule_sync_states')->update(['udt'=>$feed['udt'],'fingerprint'=>str_repeat('0',64)]);self::assertSame('OFFICIAL_SNAPSHOT_CONFLICT',$sync->run()['result']);self::assertSame($before,$this->snapshot());self::assertCount(0,Storage::disk('local')->files('schedule-sync/backups'));
    }
    public function test_thresholds_require_review():void
    {
        $feed=$this->setupSync();$this->accepted($feed,10);Http::fake(['*'=>Http::response($feed)]);self::assertSame('review_required',app(OfficialScheduleSync::class)->run()['result']);self::assertSame('row_count_drop',DB::table('ppb_schedule_sync_states')->sole()->review_reason);
    }
    public function test_previous_removed_above_threshold_requires_review_even_without_row_count_drop():void
    {
        $feed=$this->setupSync();$previous=[];foreach(range(1,6)as$id){if($id>1)$this->fixture($id,['away_team'=>'Old'.$id]);else DB::table('ppb_sport_fixtures')->where('id',1)->update(['away_team'=>'Old1']);$previous[]=FixtureIdentity::key(FixtureIdentity::row(DB::table('ppb_sport_fixtures')->where('id',$id)->first()));}
        $official=[];foreach(range(1,10)as$id)$official[]=$this->row('2026-12-10 12:00:00',['away'=>'New'.$id]);$feed=$this->feed($official);$this->accepted($feed,12,$previous);Http::fake(['*'=>Http::response($feed)]);$before=$this->snapshot();$r=app(OfficialScheduleSync::class)->run();self::assertSame('review_required',$r['result']);self::assertSame('previous_removed_high',DB::table('ppb_schedule_sync_states')->sole()->review_reason);self::assertSame(6,$r['counts']['previous_removed']);self::assertSame($before,$this->snapshot());
    }
    public function test_verification_failure_rolls_back_state_and_fixture_mutations():void
    {
        $feed=$this->setupSync();$this->accepted($feed);$before=$this->snapshot();$states=DB::table('ppb_schedule_sync_states')->get()->toJson();Http::fake(['*'=>Http::response($feed)]);$sync=\Mockery::mock(OfficialScheduleSync::class,[app(OfficialScheduleFeed::class),app(OfficialSchedulePlanner::class)])->makePartial();$sync->shouldReceive('verify')->once()->andReturn(false);$r=$sync->run();self::assertSame('verification_failed',$r['result']);self::assertSame($before,$this->snapshot());self::assertSame($states,DB::table('ppb_schedule_sync_states')->get()->toJson());
    }
    public function test_backup_failure_blocks_application_and_exposes_no_private_input():void
    {
        $feed=$this->setupSync();$this->accepted($feed);$before=$this->snapshot();Http::fake(['*'=>Http::response($feed)]);$disk=\Mockery::mock(\Illuminate\Contracts\Filesystem\Filesystem::class);$disk->shouldReceive('put')->once()->andReturn(false);Storage::shouldReceive('disk')->with('local')->andReturn($disk);self::assertSame('PRIVATE_STORAGE_FAILED',app(OfficialScheduleSync::class)->run()['result']);self::assertSame($before,$this->snapshot());
    }
    public function test_disabled_busy_and_history_retention_never_send_http():void
    {
        $this->setupSync();config(['ppb_schedule.sync_enabled'=>false]);self::assertSame(0,Artisan::call('ppb:sync-official-schedule'));self::assertStringContainsString('disabled',Artisan::output());$lock=Cache::lock('ppb:official-schedule-sync',300);self::assertTrue($lock->get());config(['ppb_schedule.sync_enabled'=>true]);self::assertSame('busy',app(OfficialScheduleSync::class)->run()['result']);$lock->release();config(['ppb_schedule.sync_enabled'=>false]);for($i=0;$i<203;$i++)app(OfficialScheduleSync::class)->run();self::assertSame(200,DB::table('ppb_schedule_sync_runs')->count());Http::assertNothingSent();
    }
    public function test_backups_are_bounded_to_thirty_and_updates_keep_import_provenance():void
    {
        $feed=$this->setupSync();DB::table('ppb_sport_fixtures')->where('id',1)->update(['starts_at'=>'2026-12-10 15:00:00']);
        // No prior applied state: use a unique first-run offset and approve its concrete digest.
        $feed=$this->feed([$this->row('2026-12-11 04:00:00')]);Http::fake(['*'=>Http::response($feed)]);
        foreach(range(1,35)as$n)Storage::disk('local')->put('schedule-sync/backups/0000-'.sprintf('%02d',$n).'.json','[]',['visibility'=>'private']);
        $sync=app(OfficialScheduleSync::class);$review=$sync->run();self::assertSame('applied',$sync->run(false,$review['digest'])['result']);self::assertCount(30,Storage::disk('local')->files('schedule-sync/backups'));$row=DB::table('ppb_sport_fixtures')->where('id',1)->first();self::assertSame('pay_sport_schedule',$row->source);self::assertSame('1',$row->source_id);self::assertSame('2026-12-10 20:00:00',$row->starts_at);
    }

    public function test_uncertain_transaction_is_not_retried_and_next_run_replans_from_actual_state():void
    {
        $feed=$this->setupSync();$this->accepted($feed);Http::fake(['*'=>Http::response($feed)]);$manager=DB::getFacadeRoot();
        DB::partialMock()->shouldReceive('transaction')->once()->andThrow(new \RuntimeException('private transaction diagnostic'));
        $r=app(OfficialScheduleSync::class)->run();DB::swap($manager);self::assertSame('uncertain_commit',$r['result']);self::assertSame(1,$r['exit']);Http::assertSentCount(1);self::assertNotNull(DB::table('ppb_schedule_sync_states')->sole()->applied_at);self::assertSame('applied',app(OfficialScheduleSync::class)->run()['result']);self::assertSame($feed['udt'],(int)DB::table('ppb_schedule_sync_states')->sole()->udt);Http::assertSentCount(2);
    }
    public function test_scheduler_is_application_only_and_disabled_by_default():void
    {
        $this->scheduleDatabase();$config=require config_path('ppb_schedule.php');self::assertFalse($config['sync_enabled']);self::assertFalse($config['jbot_enabled']);self::assertSame('',$config['jbot_token']);
        $events=collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->filter(fn($e)=>str_contains($e->command??'','ppb:sync-official-schedule'));self::assertCount(1,$events);$e=$events->first();self::assertSame('*/10 * * * *',$e->expression);self::assertTrue($e->withoutOverlapping);config(['ppb_schedule.sync_enabled'=>false]);self::assertFalse($e->filtersPass($this->app));Http::assertNothingSent();
    }

}
