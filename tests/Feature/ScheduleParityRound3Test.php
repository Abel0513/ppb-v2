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

    /** Like PickResultToggle: every toggle raises revision. */
    private function toggleStored(int $pick,int $state): void
    {
        $revision=(int) DB::table('ppb_pick_results')->where('source_type','legacy')->where('source_id',$pick)->value('revision')+1;
        DB::table('ppb_pick_results')->updateOrInsert(['source_type'=>'legacy','source_id'=>$pick],['game_id'=>1000+$pick,'result_state'=>$state,'revision'=>$revision,'updated_at'=>now()]);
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

    private function overviewGame(int $id, string $utc, int $type, int $number, ?int $play, ?string $value, bool $long = false): void
    {
        DB::table('ppb_games')->insert(['id'=>$id,'month_key'=>substr($utc,0,7),'recommended_at'=>$utc,'game_type'=>$type,'game_number'=>$number,
            'status'=>'scheduled','matchup_text'=>'M'.$id,'play_type'=>$play,'play_value'=>$value]);
    }

    private function overviewRows(string $html): array
    {
        preg_match_all('/<(?:a|div) class="ss-row".*?<\/(?:a|div)>/s', $html, $m);
        return $m[0];
    }

    public function test_overview_play_text_follows_old_schedule_overview_template(): void
    {
        // scheduleOverview.tpl:112-121, ADM:812-820.
        $this->businessDatabase();
        $this->actor(['schedules.view']);
        DB::table('ppb_games')->delete();
        $this->overviewGame(31,'2026-12-31 03:00:00',1,31,1,'3.5');
        $this->overviewGame(32,'2026-12-31 03:00:00',1,32,1,'-2.5');
        $this->overviewGame(33,'2026-12-31 03:00:00',1,33,1,'+4.5');
        $this->overviewGame(34,'2026-12-31 03:00:00',1,34,4,'第一節 大');
        $this->overviewGame(35,'2026-12-31 03:00:00',1,35,5,'獨行俠勝');
        $this->overviewGame(36,'2026-12-31 03:00:00',1,36,2,null);
        $this->overviewGame(37,'2026-12-31 03:00:00',1,37,null,null);
        foreach ([self::HOST.'/admin/schedule/overview', self::HOST.'/schedule-overview'] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            foreach (['推 讓分 +3.5','推 讓分 -2.5','推 讓分 +4.5','推 第一節 大','獨行俠勝','推 不讓分'] as $text) {
                self::assertStringContainsString('>'.$text.'</span>', $html, $url.' '.$text);
            }
            self::assertStringNotContainsString('特殊玩法', $html);
            self::assertStringNotContainsString('手動玩法', $html);
            self::assertStringNotContainsString('玩法待補', $html);
            self::assertStringContainsString('>推 </span>', $html, 'unknown play type prints 推 like the old template');
        }
    }

    public function test_overview_long_badge_follows_long_picks_like_old_schedule_overview(): void
    {
        // ADM:801-807: has_long = the game has an is_long pick.
        $this->businessDatabase();
        $this->actor(['schedules.view']);
        DB::table('ppb_games')->delete();
        $this->overviewGame(41,'2026-12-31 03:00:00',1,41,1,'1.5',false);
        $this->overviewGame(42,'2026-12-31 03:00:00',1,42,1,'1.5',true);
        DB::table('ppb_legacy_pick_contents')->insert(['game_id'=>41,'source_pick_id'=>8041,'legacy_analyst_id'=>3,'kind'=>'long']);
        $rows = $this->overviewRows($this->get(self::HOST.'/schedule-overview')->assertOk()->getContent());
        self::assertCount(2, $rows);
        self::assertStringContainsString('分析文', $rows[0]);
        self::assertStringNotContainsString('分析文', $rows[1]);
    }

    public function test_overview_history_pages_cover_seven_dates_and_use_old_pager(): void
    {
        // ADM:742-757: pages after the first take 7 distinct history dates; ADM:711-718 pager « ‹ › ».
        $this->businessDatabase();
        $this->actor(['schedules.view']);
        DB::table('ppb_games')->delete();
        $this->overviewGame(50,'2026-12-31 03:00:00',1,50,1,'1.5');
        $n = 0;
        foreach (range(1, 9) as $day) { $n++; $this->overviewGame(100+$n, sprintf('2026-12-%02d 03:00:00', 30-$day), 1, 100+$n, 1, '1.5'); }
        $p1 = $this->get(self::HOST.'/schedule-overview')->assertOk()->getContent();
        self::assertCount(1, $this->overviewRows($p1));
        self::assertStringContainsString('class="pagination-wrap"', $p1);
        self::assertStringNotContainsString('上一頁', $p1);
        $p2 = $this->get(self::HOST.'/schedule-overview?p=2')->assertOk()->getContent();
        self::assertCount(7, $this->overviewRows($p2));
        self::assertStringContainsString('12/23（三）', $p2);
        self::assertStringNotContainsString('12/22（二）', $p2);
        $p3 = $this->get(self::HOST.'/schedule-overview?p=3')->assertOk()->getContent();
        self::assertCount(2, $this->overviewRows($p3));
        self::assertStringContainsString('12/22（二）', $p3);
    }

    public function test_overview_search_lists_every_match_on_page_one_and_ignores_unknown_prefix(): void
    {
        // ADM:680-684, 723-729: a search lists all matches ascending on page 1; ADM:654-663 only G/E prefixes filter.
        $this->businessDatabase();
        $this->actor(['schedules.view']);
        DB::table('ppb_games')->delete();
        foreach (range(1, 12) as $i) $this->overviewGame(200+$i, sprintf('2026-11-%02d 03:00:00', $i), 1, 200+$i, 1, '1.5');
        $all = $this->overviewRows($this->get(self::HOST.'/schedule-overview?match_date=2026-11-03')->assertOk()->getContent());
        self::assertCount(1, $all);
        $html = $this->get(self::HOST.'/admin/schedule/overview?match_no=abc')->assertOk()->getContent();
        self::assertStringNotContainsString('目前查詢條件下沒有賽事', $html);
        $none = $this->get(self::HOST.'/schedule-overview?match_no=G99999')->assertOk()->getContent();
        self::assertCount(0, $this->overviewRows($none));
        self::assertStringNotContainsString('目前查詢條件下沒有賽事', $none);
    }

    public function test_articles_page_shows_imported_long_analyst_and_old_months(): void
    {
        // ADM:382-398 long picks decide the rows; ADM:431-440 profile name and colours, defaults #e8f1ff/#1e4fa3.
        $this->businessDatabase();
        $this->actor(['schedules.view']);
        DB::table('ppb_games')->delete();
        $this->overviewGame(61,'2026-11-10 03:00:00',1,61,1,'1.5',false);
        $this->overviewGame(62,'2026-10-10 03:00:00',1,62,1,'1.5',false);
        DB::table('ppb_legacy_pick_contents')->insert(['game_id'=>61,'source_pick_id'=>8061,'legacy_analyst_id'=>3,'kind'=>'long']);
        DB::table('ppb_submissions')->insert(['game_id'=>61,'legacy_source_pick_id'=>8061,'kind'=>'long','status'=>'legacy_imported',
            'content_body'=>json_encode(['_ppb_legacy_pick_v1'=>true,'legacy_slot_no'=>1,'legacy_analyst_label'=>'Long Writer'], JSON_UNESCAPED_UNICODE)]);
        foreach ([self::HOST.'/admin/schedule/articles', self::HOST.'/analysis-schedule'] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            // Current month 2026-12 has no schedule, so page 1 is the newest month (2026-11).
            self::assertStringContainsString('Long Writer', $html, $url);
            self::assertStringNotContainsString('未指派', $html);
            self::assertStringContainsString('background:#b10202;color:#ffcfc9', $html, 'legacy profile colours of analyst 3');
            self::assertStringContainsString('共 2 個月 / 第 1 頁', $html);
            self::assertStringContainsString('class="pagination-wrap"', $html);
            $p3 = $this->get($url.'?p=3')->assertOk()->getContent();
        }
        // p beyond the list falls back to the current month (ADM:378), which has no rows and no empty text.
        $p3 = $this->get(self::HOST.'/analysis-schedule?p=3')->assertOk()->getContent();
        self::assertStringContainsString('<div class="month-title">2026 年 12 月</div>', $p3);
        self::assertStringNotContainsString('目前沒有分析文排班', $p3);
    }


    public function test_legacy_performance_summary_reflects_a_toggle_immediately_like_old_analyststats(): void
    {
        // Old analyststats (ADM:2388-2392) recomputes month/recent/streak on every request; no cache.
        $this->legacyRecentFixture();
        $this->actor(['schedules.view']);
        $url = self::HOST.'/admin/performance/summary/legacy/4?month=2026-11';
        $before = $this->getJson($url)->assertOk()->json('performance.streak');
        $this->toggleStored(1123, 1);
        $after = $this->getJson($url)->assertOk()->json('performance.streak');
        self::assertSame(['outcome' => 1, 'count' => 1], ['outcome' => (int) $after['outcome'], 'count' => (int) $after['count']]);
        self::assertNotSame($before, $after);
        $this->toggleStored(1123, 0);
        self::assertSame($before, $this->getJson($url)->assertOk()->json('performance.streak'));
    }


    public function test_admin_overview_rows_are_not_links_like_old_and_public_page(): void
    {
        // Owner decision 2026-12-16: admin 賽事排班總覽 rows are plain divs like scheduleOverview.tpl:135 and the public page.
        $this->businessDatabase();
        $this->actor(['schedules.view']);
        DB::table('ppb_games')->delete();
        $this->overviewGame(71, '2026-12-31 03:00:00', 1, 71, 1, '1.5');
        foreach ([self::HOST.'/admin/schedule/overview', self::HOST.'/schedule-overview'] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            self::assertStringContainsString('<div class="ss-row">', $html, $url);
            self::assertStringNotContainsString('<a class="ss-row"', $html, $url);
            self::assertDoesNotMatchRegularExpression('/<a[^>]*class="ss-row"/', $html, $url);
        }
    }

}
