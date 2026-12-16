<?php
namespace Tests\Feature;

use App\Models\PpbAccount;
use App\Services\Ppb\Evaluation\EvaluationService;
use App\Services\Ppb\Evaluation\EvaluationSubjects;
use App\Services\Ppb\Evaluation\LegacyReader;
use App\Services\Ppb\Evaluation\LegacyScheduleCalculator;
use App\Services\Ppb\Line\AnalystPortal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

/** Schedule parity round 3: legacy recent list after V2 toggles, CSRF/429 on toggle routes, submission id != assignment id. */
class ScheduleParityRound3Test extends TestCase
{
    use LineBusinessFixture;
    private const HOST='https://v2.csdatw.xyz';

    private function actor(array $permissions): void
    {
        $actor=Mockery::mock(PpbAccount::class)->makePartial();
        $actor->forceFill(['id'=>71,'name'=>'UI fixture','username'=>'fixture','is_active'=>true]);
        $actor->shouldReceive('hasPpbPermission')->andReturnUsing(fn($p)=>in_array($p,$permissions,true));
        $roles=Mockery::mock(BelongsToMany::class);$roles->shouldReceive('where')->andReturnSelf();$roles->shouldReceive('exists')->andReturn(false);
        $actor->shouldReceive('roles')->andReturn($roles);
        $this->actingAs($actor,'ppb');
    }

    private function archive(int $id,int $win,?int $analyst=4,string $kind='pick',int $sub=0): void
    {
        DB::table('ppb_legacy_pick_contents')->insert(['game_id'=>1000+$id,'source_pick_id'=>$id,'legacy_analyst_id'=>$analyst,'kind'=>$kind,
            'legacy_is_win'=>$win?:null,'legacy_is_substitute'=>$sub,'legacy_recommended_time'=>sprintf('2026-%02d-%02d 11:00:00',intdiv($id,100),$id%100)]);
    }

    /** 22 settled picks (ids 1101..1122, newest first) + one unsettled newest pick (1123) for legacy analyst 4. */
    private function legacyRecentFixture(): void
    {
        $this->businessDatabase();
        (require database_path('migrations/2026_12_16_000031_create_ppb_pick_results.php'))->up();
        Schema::create('ppb_evaluations',function(Blueprint $t){$t->increments('id');$t->string('subject_type',12);$t->unsignedBigInteger('subject_id');$t->char('month',7);$t->unsignedTinyInteger('next_rating_level')->nullable();$t->unsignedBigInteger('revision')->default(1);$t->char('source_sha256',64)->nullable();$t->unsignedBigInteger('actor_id')->nullable();$t->timestamps();});
        Schema::create('ppb_evaluation_ratings',function(Blueprint $t){$t->increments('id');$t->string('source_type',12);$t->unsignedBigInteger('source_id');$t->string('subject_type',12);$t->unsignedBigInteger('subject_id');$t->char('month',7);$t->tinyInteger('result_state')->nullable();$t->unsignedBigInteger('revision')->default(1);$t->unsignedBigInteger('actor_id')->nullable();$t->char('source_sha256',64)->nullable();$t->timestamps();});
        Schema::create('ppb_evaluation_videos',function(Blueprint $t){$t->increments('id');$t->dateTime('scheduled_at');$t->string('guest_1',32)->nullable();$t->string('guest_2',32)->nullable();$t->string('guest_3',32)->nullable();$t->boolean('cancelled')->default(false);$t->unsignedBigInteger('revision')->default(1);$t->unsignedBigInteger('actor_id')->nullable();$t->timestamps();});
        Schema::create('ppb_accounts',fn(Blueprint $t)=>$t->id());DB::table('ppb_accounts')->insert(['id'=>71]);
        Schema::create('ppb_evaluation_events',function(Blueprint $t){$t->increments('id');$t->unsignedBigInteger('evaluation_id');$t->string('operation');$t->string('request_id')->unique();$t->char('payload_sha256',64);$t->unsignedBigInteger('actor_id');$t->text('before_json');$t->text('after_json');$t->timestamps();});
        if(!Schema::hasTable('ppb_legacy_pick_contents'))Schema::create('ppb_legacy_pick_contents',function(Blueprint $t){$t->increments('id');$t->unsignedBigInteger('game_id')->nullable();$t->unsignedBigInteger('source_pick_id')->nullable();$t->unsignedBigInteger('legacy_analyst_id')->nullable();$t->string('kind')->nullable();$t->tinyInteger('legacy_is_win')->nullable();$t->integer('legacy_is_substitute')->nullable();});
        if(!Schema::hasColumn('ppb_legacy_pick_contents','legacy_recommended_time'))Schema::table('ppb_legacy_pick_contents',fn(Blueprint $t)=>$t->dateTime('legacy_recommended_time')->nullable());
        foreach(range(1,22) as $d)$this->archive(1100+$d,$d%2?1:2);
        $this->archive(1123,0);
        $reader=Mockery::mock(LegacyReader::class);
        $reader->shouldReceive('ratingHistory')->andReturn([])->byDefault();
        $reader->shouldReceive('profiles')->andReturn([['id'=>4,'sort_id'=>4,'user_type'=>0,'rating_level'=>1,'analyst_level'=>1]])->byDefault();
        $reader->shouldReceive('availableMonths')->andReturn(['2026-11'])->byDefault();
        foreach(['2026-11','2026-10'] as $m)$reader->shouldReceive('snapshot')->with(4,$m)->andReturn($this->snapshot($m))->byDefault();
        $this->app->instance(LegacyReader::class,$reader);
    }

    private function snapshot(string $month): array
    {
        $prior=CarbonImmutable::createFromFormat('!Y-m',$month)->subMonth()->format('Y-m');
        $columns=['id','gid','analyst_name','recommended_time','is_win','is_bonus','is_long','is_substitute'];
        // Same shape as evaluation-snapshot.php:69: settled only, newest first, LIMIT 20.
        $recent=[];foreach(range(22,3) as $d)$recent[]=['id'=>1100+$d,'is_win'=>$d%2?1:2,'recommended_time'=>sprintf('2026-11-%02d 11:00:00',$d)];
        return ['picks'=>[],'pick_columns'=>$columns,'schedules'=>[],'attendance'=>[],'evaluations'=>[],'ratings'=>[],
            'video_counts'=>[$prior=>0,$month=>0],'recent'=>$recent,'source_sha256'=>str_repeat('a',64),'profile'=>['id'=>4,'rating_level'=>1]];
    }

    private function recentIds(): array
    {
        $subject=app(EvaluationSubjects::class)->get('legacy',4);
        return array_map(fn($r)=>(int)$r['id'],app(EvaluationService::class)->load($subject,'2026-11')['recent']);
    }

    private function store(int $pick,int $state): void
    {
        DB::table('ppb_pick_results')->updateOrInsert(['source_type'=>'legacy','source_id'=>$pick],['game_id'=>1000+$pick,'result_state'=>$state,'revision'=>1]);
    }

    public function test_legacy_recent_adds_a_pick_toggled_from_unsettled_to_settled(): void
    {
        $this->legacyRecentFixture();
        self::assertSame(range(1122,1103),$this->recentIds());
        $this->store(1123,1);
        self::assertSame([1123,...range(1122,1104)],$this->recentIds());
        $this->store(1123,2);
        self::assertSame([1123,...range(1122,1104)],$this->recentIds());
        $this->store(1123,0);
        self::assertSame(range(1122,1103),$this->recentIds());
    }

    public function test_legacy_recent_refills_twenty_when_a_settled_pick_is_toggled_back_to_unsettled(): void
    {
        $this->legacyRecentFixture();
        $this->store(1122,0);
        $ids=$this->recentIds();
        self::assertCount(20,$ids);
        self::assertSame(range(1121,1102),$ids);
        $this->store(1122,2);
        self::assertSame(range(1122,1103),$this->recentIds());
    }

    public function test_toggle_routes_run_behind_csrf_middleware_and_the_120_per_minute_limit(): void
    {
        $this->businessDatabase();
        Schema::create('ppb_accounts',fn(Blueprint $t)=>$t->id());DB::table('ppb_accounts')->insert(['id'=>71]);
        (require database_path('migrations/2026_12_16_000031_create_ppb_pick_results.php'))->up();
        $this->actor(['schedules.view','schedules.manage']);
        $router=$this->app['router'];
        foreach(['ppb.games.pick-result','ppb.games.legacy-pick-result'] as $name){
            $route=$router->getRoutes()->getByName($name);
            self::assertNotNull($route,$name);
            self::assertContains('web',$route->gatherMiddleware(),$name.' must use the web group');
        }
        // CSRF itself only runs outside the testing env; a missing token must be rejected with 419 and write nothing.
        DB::table('ppb_analysts')->insert(['id'=>11,'name'=>'Fixture']);
        DB::table('ppb_games')->insert(['id'=>15,'month_key'=>'2026-11','recommended_at'=>'2026-11-05 08:00:00','game_type'=>1,'game_number'=>15,'status'=>'scheduled']);
        DB::table('ppb_legacy_pick_contents')->insert(['game_id'=>15,'source_pick_id'=>9001,'legacy_analyst_id'=>4,'kind'=>'pick','legacy_is_win'=>1]);
        $assignment=DB::table('ppb_assignments')->insertGetId(['game_id'=>15,'kind'=>'pick','slot_no'=>1,'original_analyst_id'=>11,'current_analyst_id'=>11,'status'=>'active']);
        $this->app->instance('env','local');
        $this->postJson(self::HOST.'/admin/games/15/assignments/'.$assignment.'/result')->assertStatus(419);
        $this->postJson(self::HOST.'/admin/games/15/legacy-picks/9001/result')->assertStatus(419);
        $this->app->instance('env','testing');
        self::assertSame(0,DB::table('ppb_pick_results')->count());
        $url=self::HOST.'/admin/games/15/assignments/'.$assignment.'/result';
        for($i=0;$i<120;$i++)$this->postJson($url)->assertOk();
        $this->postJson($url)->assertStatus(429);
    }

    public function test_line_stats_use_the_assignment_slot_when_submission_ids_differ_from_assignment_ids(): void
    {
        // Stored V2 toggles are keyed by assignment id; submission ids are deliberately different here.
        $this->businessDatabase();DB::table('ppb_submissions')->delete();DB::table('ppb_assignments')->delete();
        DB::statement('CREATE TABLE ppb_evaluation_ratings (source_id INTEGER PRIMARY KEY,source_type TEXT,result_state INTEGER)');
        if(!Schema::hasTable('ppb_accounts'))Schema::create('ppb_accounts',fn(Blueprint $t)=>$t->id());(require database_path('migrations/2026_12_16_000031_create_ppb_pick_results.php'))->up();
        foreach([2=>1,3=>1] as $id=>$rating){
            DB::table('ppb_games')->insert(['id'=>$id,'recommended_at'=>'2026-12-0'.$id.' 00:00:00','status'=>'scheduled']);
            DB::table('ppb_assignments')->insert(['id'=>$id,'game_id'=>$id,'current_analyst_id'=>7,'original_analyst_id'=>7,'kind'=>'pick','status'=>'active']);
            DB::table('ppb_submissions')->insert(['id'=>500+$id,'game_id'=>$id,'assignment_id'=>$id,'submitted_analyst_id'=>7,'kind'=>'pick','status'=>'submitted','submitted_at'=>'2026-12-01 00:00:00']);
            DB::table('ppb_evaluation_ratings')->insert(['source_id'=>500+$id,'source_type'=>'v2','result_state'=>$rating]);
        }
        self::assertSame(['wins'=>2,'losses'=>0,'rate'=>100],app(AnalystPortal::class)->stats(7,'2026-12')['month']);
        // Toggle keyed by the submission id must NOT be read as the slot result.
        DB::table('ppb_pick_results')->insert(['source_type'=>'assignment','source_id'=>502,'game_id'=>2,'result_state'=>2,'revision'=>1]);
        self::assertSame(['wins'=>2,'losses'=>0,'rate'=>100],app(AnalystPortal::class)->stats(7,'2026-12')['month']);
        DB::table('ppb_pick_results')->insert(['source_type'=>'assignment','source_id'=>2,'game_id'=>2,'result_state'=>2,'revision'=>1]);
        self::assertSame(['wins'=>1,'losses'=>1,'rate'=>50],app(AnalystPortal::class)->stats(7,'2026-12')['month']);
    }

    public function test_evaluation_records_use_the_assignment_slot_when_submission_ids_differ(): void
    {
        $this->businessDatabase();if(!Schema::hasTable('ppb_accounts'))Schema::create('ppb_accounts',fn(Blueprint $t)=>$t->id());(require database_path('migrations/2026_12_16_000031_create_ppb_pick_results.php'))->up();
        DB::table('ppb_pick_results')->insert([
            ['source_type'=>'assignment','source_id'=>502,'game_id'=>2,'result_state'=>2,'revision'=>1],
            ['source_type'=>'assignment','source_id'=>3,'game_id'=>3,'result_state'=>2,'revision'=>1],
        ]);
        $records=app(\App\Services\Ppb\PickResults::class)->applyToRecords([
            ['_source_type'=>'v2','_source_id'=>502,'_assignment_id'=>2,'is_win'=>1],
            ['_source_type'=>'v2','_source_id'=>503,'_assignment_id'=>3,'is_win'=>1],
        ]);
        self::assertSame([1,2],array_column($records,'is_win'));
    }

    public function test_overview_shows_8888_when_the_lottery_number_is_empty_like_old_schedule_overview_tpl(): void
    {
        // scheduleOverview.tpl:219: $lottery = empty($vo['lottery_no']) ? '8888' : $vo['lottery_no'];
        $this->businessDatabase();
        $this->actor(['schedules.view']);
        foreach([[21,null],[22,json_encode(['lottery_no'=>'0'])],[23,json_encode(['lottery_no'=>'  '])],[24,json_encode(['lottery_no'=>'306'])]] as [$id,$notes])
            DB::table('ppb_games')->insert(['id'=>$id,'month_key'=>'2026-12','recommended_at'=>'2026-12-31 08:00:00','game_type'=>1,'game_number'=>$id,'status'=>'scheduled','matchup_text'=>'A@H','play_type'=>1,'notes'=>$notes]);
        // The fixture seeds game 1 without a lottery number too.
        foreach([self::HOST.'/admin/schedule/overview',self::HOST.'/schedule-overview'] as $url){
            $html=$this->get($url)->assertOk()->getContent();
            self::assertSame(4,substr_count($html,'<span class="lottery" title="台彩賽事編號">8888</span>'),$url);
            self::assertSame(1,substr_count($html,'<span class="lottery" title="台彩賽事編號">306</span>'),$url);
            self::assertStringNotContainsString('<span class="lottery" title="台彩賽事編號">—</span>',$html);
        }
    }
}
