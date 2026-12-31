<?php

namespace Tests\Feature;

use App\Models\PpbAccount;
use App\Models\PpbAnalyst;
use App\Models\PpbGame;
use App\Services\Ppb\Evaluation\EvaluationService;
use App\Services\Ppb\Evaluation\EvaluationSubjects;
use App\Services\Ppb\Evaluation\LegacyReader;
use App\Services\Ppb\Evaluation\LegacyScheduleCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LegacyAdminUiTest extends TestCase
{
    private const HOST = 'https://v2.csdatw.xyz';

    private const ATTENDANCE = self::HOST.'/admin/schedule/attendance/page';
    private const ATTENDANCE_DELETE = self::HOST.'/admin/schedule/attendance/delete';

    private const PAGES = [
        '/admin/games/readonly' => '賽事排班（唯讀）',
        '/admin/schedule/overview' => '排班總覽',
        '/admin/schedule/articles' => '分析文排班',
        '/admin/schedule/videos' => '影音排班',
        '/admin/schedule/attendance' => '出缺勤紀錄表',
        '/admin/analyst-list' => '分析師列表',
        '/admin/performance' => '戰績排行榜',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        // This CI job points the default connection at an unavailable MySQL
        // port. Force an isolated sqlite memory database for these HTTP tests.
        config([
            'app.url' => self::HOST,
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null,
            'cache.default' => 'array',
        ]);
        DB::purge();
        DB::setDefaultConnection('sqlite');
        DB::connection()->getPdo()->sqliteCreateFunction('SHA2',static fn($text,$bits)=>hash('sha256',$text),2);
        // Midnight in Taipei, still the prior day and month in UTC.
        $this->travelTo(CarbonImmutable::parse('2026-10-31 16:00:00', 'UTC'));
        $this->installSchema();
        Schema::create('ppb_accounts',fn(Blueprint $t)=>$t->id());DB::table('ppb_accounts')->insert(['id'=>71]);
        (require database_path('migrations/2026_12_15_000027_create_ppb_attendance_waivers.php'))->up();
        $this->app->bind(LegacyReader::class, fn()=>throw new \RuntimeException('Reader retired'));

    }

    private function actor(array $permissions): void
    {
        $actor = Mockery::mock(PpbAccount::class)->makePartial();
        $actor->forceFill(['id' => 71, 'name' => 'UI fixture', 'username' => 'fixture', 'is_active' => true]);
        $actor->shouldReceive('hasPpbPermission')->andReturnUsing(fn ($permission) => in_array($permission, $permissions, true));
        $roles = Mockery::mock(BelongsToMany::class);
        $roles->shouldReceive('where')->andReturnSelf();
        $roles->shouldReceive('exists')->andReturn(false);
        $actor->shouldReceive('roles')->andReturn($roles);
        $this->actingAs($actor, 'ppb');
    }

    private function installSchema(): void
    {
        if (Schema::hasTable('ppb_games')) {
            return;
        }
        Schema::create('ppb_games', function (Blueprint $table) {
            $table->increments('id');
            $table->char('month_key', 7)->nullable();
            $table->integer('game_type')->nullable();
            $table->integer('game_number')->nullable();
            $table->integer('active_number')->nullable();
            $table->string('status')->default('scheduled');
            $table->string('matchup_text')->nullable();
            $table->string('away_team')->nullable();
            $table->string('home_team')->nullable();
            $table->dateTime('recommended_at')->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('reviewer_analyst_id')->nullable();
            $table->boolean('has_long_article')->default(false);
            $table->dateTime('wp_locked_at')->nullable();
            $table->integer('play_type')->nullable();
            $table->string('play_value')->nullable();
            $table->integer('market_type')->nullable();
            $table->timestamps();
        });
        Schema::create('ppb_assignments', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedBigInteger('game_id');
            $table->unsignedBigInteger('current_analyst_id')->nullable();
            $table->unsignedBigInteger('original_analyst_id')->nullable();
            $table->string('kind')->nullable();
            $table->integer('slot_no')->nullable();
            $table->string('status')->default('active');
        });
        Schema::create('ppb_analysts', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name')->nullable();
            $table->string('display_name')->nullable();
            $table->integer('user_type')->default(0);
            $table->string('status')->default('active');
            $table->string('color', 7)->nullable();
            $table->string('background', 7)->nullable();
            $table->string('line_name')->nullable();
            $table->string('line_id')->nullable();
            $table->unsignedTinyInteger('rating_level')->nullable();
            $table->unsignedTinyInteger('analyst_level')->nullable();
            $table->timestamps();
        });
        Schema::create('ppb_submissions', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedBigInteger('game_id')->nullable();
            $table->unsignedBigInteger('assignment_id')->nullable();
            $table->unsignedBigInteger('submitted_analyst_id')->nullable();
            $table->unsignedBigInteger('legacy_source_pick_id')->nullable();
            $table->string('kind')->nullable();
            $table->string('status')->nullable();
            $table->text('content_body')->nullable();
            $table->dateTime('submitted_at')->nullable();
            $table->text('recommend_pick')->nullable();
            $table->text('analysis_text')->nullable();
        });
        Schema::create('ppb_publications', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedBigInteger('game_id')->nullable();
            $table->string('status')->nullable();
            $table->dateTime('verified_at')->nullable();
        });
        Schema::create('ppb_legacy_pick_contents', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedBigInteger('game_id')->nullable();
            $table->unsignedBigInteger('source_pick_id')->nullable();
            $table->unsignedBigInteger('legacy_analyst_id')->nullable();
            $table->string('kind')->nullable();
            $table->text('recommend_pick')->nullable();
            $table->text('short_analysis')->nullable();
            $table->tinyInteger('legacy_is_win')->nullable();
            $table->char('source_sha256', 64)->nullable();
            $table->integer('legacy_is_substitute')->nullable();
        });
        Schema::create('ppb_evaluation_attendance', function (Blueprint $table) {
            $table->increments('id');
            $table->string('subject_type', 12);
            $table->unsignedBigInteger('subject_id');
            $table->unsignedBigInteger('game_id');
            $table->tinyInteger('attendance_status')->nullable();
            $table->unsignedBigInteger('waived_submission_id')->nullable();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->unsignedBigInteger('revision')->default(1);
            $table->unique(['subject_type', 'subject_id', 'game_id']);
            $table->timestamps();
        });
        Schema::create('ppb_evaluation_videos', function (Blueprint $table) {
            $table->increments('id');
            $table->dateTime('scheduled_at');
            $table->string('guest_1', 32)->nullable();
            $table->string('guest_2', 32)->nullable();
            $table->string('guest_3', 32)->nullable();
            $table->boolean('cancelled')->default(false);$table->unsignedBigInteger('revision')->default(1);$table->unsignedBigInteger('actor_id')->nullable();$table->timestamps();
            $table->unsignedTinyInteger('week_no')->nullable();
            $table->string('sport_label')->nullable();
            $table->string('host_name')->nullable();
            $table->string('editor_name')->nullable();
        });
        Schema::create('ppb_evaluations', function (Blueprint $table) {
            $table->increments('id');
            $table->string('subject_type', 12);
            $table->unsignedBigInteger('subject_id');
            $table->char('month', 7);
            $table->unsignedTinyInteger('next_rating_level')->nullable();
            $table->unsignedBigInteger('revision')->default(1);
            $table->char('source_sha256', 64)->nullable();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->unique(['subject_type', 'subject_id', 'month']);
            $table->timestamps();
        });
        Schema::create('ppb_evaluation_ratings', function (Blueprint $table) {
            $table->increments('id');
            $table->string('source_type', 12);
            $table->unsignedBigInteger('source_id');
            $table->string('subject_type', 12);
            $table->unsignedBigInteger('subject_id');
            $table->char('month', 7);
            foreach (LegacyScheduleCalculator::RATING_FIELDS as $field) $table->smallInteger($field);
            $table->tinyInteger('result_state')->nullable();
            $table->unsignedBigInteger('revision');
            $table->unsignedBigInteger('actor_id');
            $table->char('source_sha256', 64);
            $table->unique(['source_type', 'source_id']);
            $table->timestamps();
        });
        Schema::create('ppb_evaluation_events', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedBigInteger('evaluation_id');
            $table->string('operation');
            $table->string('request_id')->unique();
            $table->char('payload_sha256', 64);
            $table->unsignedBigInteger('actor_id');
            $table->text('before_json');
            $table->text('after_json');
            $table->timestamps();
        });
        Schema::create('ppb_legacy_wp_articles', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedBigInteger('game_id')->nullable();
            $table->unsignedBigInteger('source_pick_id')->nullable();
            $table->text('wp_link')->nullable();
        });
        Schema::create('ppb_schedule_events', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedBigInteger('game_id')->nullable();
            $table->string('event')->nullable();
            $table->text('detail_json')->nullable();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->timestamp('created_at')->nullable();
        });
        Schema::create('ppb_auth_audits', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedBigInteger('account_id')->nullable();
            $table->string('event', 48);
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('created_at');
        });
    }

    public static function pagerCases(): array
    {
        return [
            'history begins on page one' => [0, 25, 25, 3],
            'future uses its own page' => [3, 20, 30, 3],
            'all future fits on one page' => [15, 0, 15, 1],
        ];
    }

    #[DataProvider('pagerCases')]
    public function test_shift_pager(int $future, int $history, int $total, int $lastPage): void
    {
        $this->actor(['schedules.view']);
        foreach ([[1, $history, '2026-10-31 03:00:00'], [101, $future, '2026-10-31 16:00:00']] as [$first, $count, $time]) {
            for ($id = $first; $id < $first + $count; $id++) {
                PpbGame::unguarded(fn () => PpbGame::query()->create([
                    'id' => $id,
                    'month_key' => $id >= 101 ? '2026-11' : '2026-10',
                    'recommended_at' => $time,
                    'game_type' => 1,
                    'game_number' => $id,
                    'status' => 'scheduled',
                    'matchup_text' => 'Fixture game '.$id,
                ]));
            }
        }

        $first = $this->get(self::HOST.'/admin/games')->assertOk()
            ->assertSee('<h1 class="admin-page-title">賽事排班</h1>', false)
            ->assertSee('class="ppb-shift-pagination" role="navigation" aria-label="賽事分頁"', false)
            ->assertSee('共 '.$total.' 筆 / 第 1 頁')
            ->assertDontSee('目前查詢條件下沒有賽事');
        $first->assertViewHas('games', function ($pager) use ($future, $history, $total, $lastPage) {
            $expected = $future ? range(101, 100 + $future) : range($history - 9, $history);
            return $pager->total() === $total && $pager->lastPage() === $lastPage
                && $pager->getCollection()->pluck('id')->all() === $expected;
        });
        if ($history) {
            $first->assertSee('aria-disabled="true">上一頁</span>', false)->assertSee('rel="next">下一頁</a>', false);
            $end = $future ? $history : $history - 10;
            $this->get(self::HOST.'/admin/games?p=2')->assertOk()->assertViewHas('games',
                fn ($pager) => $pager->getCollection()->pluck('id')->all() === range($end - 9, $end)
            );
        } else {
            $first->assertDontSee('最後一頁');
        }
    }

    public function test_new_pages_use_schedule_permission_and_keep_pay_restricted(): void
    {
        foreach (array_keys(self::PAGES) as $path) {
            $this->get(self::HOST.$path)->assertStatus(302);
        }
        $this->actor([]);
        foreach (array_keys(self::PAGES) as $path) {
            $this->get(self::HOST.$path)->assertForbidden();
        }

        $roster = Mockery::mock(EvaluationSubjects::class);
        $roster->shouldReceive('all')->andReturn([
            ['type' => 'legacy', 'id' => 4, 'label' => '哆啦', 'native_id' => null, 'rating_level' => 2, 'analyst_level' => 1],
        ]);
        $roster->shouldReceive('mappings')->andReturn([]);
        $this->app->instance(EvaluationSubjects::class, $roster);
        PpbAnalyst::unguarded(fn () => PpbAnalyst::query()->create([
            'id' => 4, 'name' => '哆啦', 'display_name' => '哆啦', 'user_type' => 0, 'status' => 'active',
            'rating_level' => 2, 'analyst_level' => 1,
        ]));

        $this->actor(['schedules.view']);
        foreach (self::PAGES as $path => $label) {
            if(in_array($path,['/admin/schedule/videos','/admin/analyst-list'],true)){$this->get(self::HOST.$path)->assertOk()->assertSee('admin-sidebar')->assertSee('<iframe',false)->assertDontSee('<main><h1',false);continue;}
            if($path==='/admin/performance'){$this->get(self::HOST.$path)->assertOk()->assertSee('ppbRankingFrame');continue;}
            $response = $this->get(self::HOST.$path)->assertOk()
                ->assertSee('<h1 class="admin-page-title">'.$label.'</h1>', false);
            // Removed navigation entries retain their existing page and permission checks.
            if (!in_array($path, ['/admin/games/readonly'], true)) {
                $response->assertSee('active" href="'.self::HOST.$path.'"', false);
            }
        }
        $this->seedReport();
        $list = $this->get(self::HOST.'/admin/analyst-list/page')->assertOk()
            ->assertSee('本月勝率')->assertSee('資深分析師')->assertSee('Line名稱')
            ->assertSee('class="table-container"', false)
            ->assertSee('💎')->assertSee('placeholder="搜尋分析師名稱"', false)
            ->assertDontSee('分析師資料管理')->assertDontSee('>分析師資料<', false)
            ->assertDontSee('admin-sidebar');
        // 作業管理 now owns the single 分析師列表 entry (the old 報表 duplicate is gone).
        self::assertSame(0, substr_count($list->getContent(), '>分析師列表</a>'));
        $this->get(self::HOST.'/admin/performance')->assertOk()->assertSee('ppbRankingFrame')
            ->assertDontSee('>薪資與評級<', false)->assertSee('>系統設定<', false)->assertSee('>人員管理<', false)
            ->assertDontSee('>帳號管理<', false)->assertDontSee('>角色與權限<', false);
        $this->get(self::HOST.'/admin/rating/index/page')->assertForbidden();
        $this->get(self::HOST.'/admin/rating/summary/legacy/4')->assertForbidden();

        $this->actor(['schedules.view', 'schedules.manage', 'evaluations.view']);
        $this->get(self::HOST.'/admin/analyst-list/page')->assertOk()
            ->assertDontSee('分析師資料管理')->assertSee('class="analyst-link"', false);
        $this->get(self::HOST.'/admin/games/readonly')->assertOk()
            ->assertDontSee('新增賽事')->assertDontSee('編輯／補齊人員')
            ->assertDontSee('id="ppbCancelGameForm"', false);
        $this->get(self::HOST.'/admin/rating/index/page')->assertOk()->assertSee('更新當月評級')->assertDontSee('評鑑・薪酬・稿件');
        $this->get(self::HOST.'/admin/rating/salary/page')->assertOk()->assertSee('總計');
        $this->get(self::HOST.'/admin/rating/change/page')->assertOk()->assertSee('評級異動');
    }

    public function test_attendance_paginates_local_taipei_months(): void
    {
        $this->actor(['schedules.view', 'evaluations.view', 'evaluations.manage']);
        DB::table('ppb_analysts')->insert([
            'id' => 9, 'name' => 'Local analyst', 'display_name' => 'Mapped analyst',
            'color' => '#142536', 'background' => '#ABCDEF',
        ]);
        DB::table('ppb_legacy_pick_contents')->insert([
            'game_id' => 750, 'source_pick_id' => 20, 'legacy_analyst_id' => 42, 'kind' => 'pick',
        ]);
        DB::table('ppb_submissions')->insert([
            'game_id' => 750, 'legacy_source_pick_id' => 20, 'submitted_analyst_id' => 9,
            'kind' => 'pick', 'status' => 'legacy_imported',
        ]);
        DB::table('ppb_games')->insert([
            ['id' => 750, 'game_type' => 1, 'game_number' => 15, 'recommended_at' => '2026-10-31 16:00:00',
                'matchup_text' => 'Imported matchup', 'notes' => '{"_ppb_legacy_game_v1":true,"legacy_source_schedule_id":800}'],
            ['id' => 851, 'game_type' => 2, 'game_number' => 8, 'recommended_at' => '2026-11-03 05:00:00',
                'matchup_text' => 'Unrelated local matchup', 'notes' => null],
            ['id' => 900, 'game_type' => 1, 'game_number' => 40, 'recommended_at' => '2026-08-31 16:00:00',
                'matchup_text' => 'Native matchup', 'notes' => null],
        ]);
        DB::table('ppb_evaluation_attendance')->insert([
            ['game_id' => 750, 'subject_type' => 'legacy', 'subject_id' => 42, 'attendance_status' => 1],
            ['game_id' => 900, 'subject_type' => 'legacy', 'subject_id' => 42, 'attendance_status' => 2],
        ]);

        DB::table('ppb_games')->insert(['id'=>740,'game_type'=>1,'game_number'=>30,'recommended_at'=>'2026-10-31 15:59:59']);
        DB::table('ppb_evaluation_attendance')->insert([
            ['subject_type'=>'legacy','subject_id'=>77,'game_id'=>851,'attendance_status'=>2],
            ['subject_type'=>'legacy','subject_id'=>77,'game_id'=>740,'attendance_status'=>1],
        ]);

        $url = self::ATTENDANCE;
        $first = $this->get($url)->assertOk()
            ->assertSee('<div class="page-title"><span class="page-title-month">2026-11</span> 出缺勤紀錄</div>', false)->assertSee('共 3 個月 / 第 1 頁')
            ->assertSee('<span class="tag tag-g">G15</span>', false)->assertSee('<span class="tag tag-e">E8</span>', false)
            ->assertSee('<span class="analyst-tag" style="background:#ABCDEF;color:#142536">Mapped analyst</span>', false)->assertDontSee('background-color:#ABCDEF')
            ->assertSee('未知')->assertSee('Imported matchup')
            ->assertSee('class="status-badge status-absent">曠職', false)->assertSee('class="status-badge status-late">遲到', false)
            ->assertSee('Unrelated local matchup')->assertDontSee('<span class="tag tag-g">G30</span>', false);
        self::assertSame(0, substr_count($first->getContent(), '#evaluation-attendance'));
        self::assertSame(1, substr_count($first->getContent(), 'Mapped analyst'));
        $this->get($url.'?p=2')->assertOk()->assertSee('<div class="page-title"><span class="page-title-month">2026-10</span> 出缺勤紀錄</div>', false)
            ->assertSee('共 3 個月 / 第 2 頁')->assertSee('<span class="tag tag-g">G30</span>', false)
            ->assertDontSee('<span class="tag tag-e">E8</span>', false)->assertDontSee('#evaluation-attendance');
        $this->get($url.'?month=2026-09')->assertOk()->assertSee('<div class="page-title"><span class="page-title-month">2026-09</span> 出缺勤紀錄</div>', false)
            ->assertSee('共 3 個月 / 第 3 頁')->assertSee('Native matchup');
    }

    public function test_attendance_reader_failure_preserves_v2_rows_and_is_retried(): void
    {
        $this->actor(['schedules.view']);
        DB::table('ppb_analysts')->insert(['id' => 9, 'name' => 'Native analyst']);
        DB::table('ppb_games')->insert([
            'id' => 7, 'game_type' => 1, 'game_number' => 66, 'recommended_at' => '2026-11-01 00:00:00',
            'matchup_text' => 'Fallback matchup',
        ]);
        DB::table('ppb_evaluation_attendance')->insert([
            'game_id' => 7, 'subject_type' => 'v2', 'subject_id' => 9, 'attendance_status' => 2,
        ]);
        $this->app->bind(LegacyReader::class,fn()=>throw new \RuntimeException('offline'));

        $url = self::ATTENDANCE;
        $this->get($url)->assertOk()->assertDontSee('舊系統出缺勤暫時無法讀取')
            ->assertSee('Native analyst')->assertSee('Fallback matchup')->assertSee('曠職')->assertDontSee('#evaluation-attendance');
        $this->get($url)->assertOk()->assertDontSee('舊系統出缺勤暫時無法讀取')->assertSee('Fallback matchup');
    }

    private function migrateAttendanceDeletions(): void
    {
        (require database_path('migrations/2026_11_27_000019_create_ppb_attendance_deletions.php'))->up();
    }

    public function test_attendance_delete_requires_both_permissions_and_keeps_web_csrf(): void
    {
        DB::table('ppb_analysts')->insert(['id'=>44,'name'=>'哆啦']);
        DB::table('ppb_games')->insert(['id'=>740,'game_type'=>1,'game_number'=>30,'recommended_at'=>'2026-10-31 15:59:59']);
        DB::table('ppb_evaluation_attendance')->insert(['subject_type'=>'v2','subject_id'=>44,'game_id'=>740,'attendance_status'=>1]);
        $payload = ['source'=>'v2','subject_type'=>'v2','subject_id'=>44,'game_id'=>740,'request_id'=>(string)Str::uuid()];

        foreach ([['schedules.view'], ['schedules.view', 'evaluations.view'], ['schedules.view', 'evaluations.manage']] as $permissions) {
            $this->actor($permissions);
            $this->get(self::ATTENDANCE.'?p=2')->assertOk()->assertSee('哆啦')->assertDontSee('class="btn-delete"', false);
            $this->postJson(self::ATTENDANCE_DELETE, $payload)->assertForbidden();
        }

        $router = $this->app['router'];
        $route = $router->getRoutes()->getByName('ppb.schedule.attendance.delete');
        self::assertContains('web', $route->gatherMiddleware());
        $middleware = $router->gatherRouteMiddleware($route);
        self::assertNotEmpty(array_intersect($middleware, [
            \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class,
            \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
        ]));
    }

    public function test_obsolete_socket_delete_payload_is_rejected_without_any_writes():void
    {
        $this->actor(['schedules.view','evaluations.view','evaluations.manage']);$this->migrateAttendanceDeletions();
        $before=DB::table('ppb_attendance_deletions')->get()->toJson();$writes=[];DB::listen(function($q)use(&$writes){if(preg_match('/^(insert|update|delete)/i',$q->sql))$writes[]=$q->sql;});
        foreach([106,999] as $id)$this->postJson(self::ATTENDANCE_DELETE,['source'=>'legacy','legacy_record_id'=>$id,'request_id'=>(string)Str::uuid()])->assertUnprocessable()->assertJsonPath('status',0);
        self::assertSame([],$writes);self::assertSame($before,DB::table('ppb_attendance_deletions')->get()->toJson());
        $this->postJson(self::ATTENDANCE_DELETE,['source'=>'legacy','legacy_record_id'=>999,'request_id'=>'bad'])->assertUnprocessable();
    }

    public static function nativeAttendanceSources(): array
    {
        return ['derived substitution' => [false], 'V2 correction' => [true]];
    }

    #[DataProvider('nativeAttendanceSources')]
    public function test_v2_attendance_delete_writes_one_waiver_and_clears_the_salary_deduction(bool $corrected): void
    {
        $this->actor(['schedules.view', 'evaluations.view', 'evaluations.manage']);
        DB::table('ppb_analysts')->insert([['id' => 9, 'name' => 'Original analyst'], ['id' => 10, 'name' => 'Substitute']]);
        DB::table('ppb_games')->insert([
            'id' => 7, 'game_type' => 1, 'game_number' => 66, 'recommended_at' => '2026-11-01 00:00:00',
        ]);
        DB::table('ppb_assignments')->insert(['id' => 8, 'game_id' => 7, 'kind' => 'pick', 'original_analyst_id' => 9, 'current_analyst_id' => 10]);
        foreach ([11, 12] as $pick) {
            DB::table('ppb_submissions')->insert([
                'id' => $pick, 'game_id' => 7, 'assignment_id' => 8, 'kind' => 'pick', 'submitted_analyst_id' => 10,
                'submitted_at' => '2026-11-01 00:00:00', 'status' => 'submitted',
            ]);
        }
        if ($corrected) {
            DB::table('ppb_evaluation_attendance')->insert([
                'game_id' => 7, 'subject_type' => 'v2', 'subject_id' => 9, 'attendance_status' => 2, 'revision' => 3,
            ]);
        }
        $service = $this->app->make(EvaluationService::class);
        $subject = ['type' => 'v2', 'id' => 9, 'native_id' => 9];
        self::assertSame(-100, $service->loadLocal($subject, '2026-11')['current']['salary']['absent']);
        $this->get(self::ATTENDANCE)->assertOk()->assertSee('class="btn-delete"', false)->assertDontSee('#evaluation-attendance');
        $payload = ['source' => 'v2', 'subject_type' => 'v2', 'subject_id' => 9, 'game_id' => 7, 'request_id' => (string) Str::uuid()];
        $receipt = ['status'=>1,'msg'=>'刪除成功','request_id' => $payload['request_id']];
        $this->postJson(self::ATTENDANCE_DELETE, $payload)->assertOk()->assertExactJson($receipt);
        $this->postJson(self::ATTENDANCE_DELETE, $payload)->assertOk()->assertExactJson($receipt);
        $this->assertDatabaseCount('ppb_attendance_waivers',1);
        $this->assertDatabaseCount('ppb_evaluation_attendance',0);
        $this->assertDatabaseHas('ppb_attendance_waivers',['submission_id'=>11,'subject_type'=>'v2','subject_id'=>9,'game_id'=>7,'source_status'=>2]);
        $this->assertDatabaseCount('ppb_auth_audits', 1);
        $this->assertDatabaseHas('ppb_auth_audits', ['account_id' => 71, 'event' => 'attendance.deleted#v2:v2:9:7']);
        $this->get(self::ATTENDANCE)->assertOk()->assertSee('G66');
        self::assertCount(1,app(\App\Services\Ppb\Evaluation\LocalEvaluationData::class)->records(attendanceOnly:true)->filter(fn($p)=>$p['_absence_key']==='v2:9'));
        self::assertSame(-100, $service->loadLocal($subject, '2026-11')['current']['salary']['absent']);
    }

    public function test_analyst_list_shows_line_name_with_schedule_view_and_never_reads_line_id(): void
    {
        PpbAnalyst::unguarded(fn () => PpbAnalyst::query()->create([
            'id' => 7,
            'name' => 'Fixture name',
            'display_name' => 'Fixture name',
            'user_type' => 0,
            'status' => 'active',
            'line_name' => 'Fixture private name',
            'line_id' => 'synthetic-private-id',
            'rating_level' => 0,
            'analyst_level' => 0,
        ]));
        $roster = Mockery::mock(EvaluationSubjects::class);
        $roster->shouldReceive('all')->andReturn([
            ['type' => 'v2', 'id' => 7, 'label' => 'Fixture name', 'native_id' => 7, 'rating_level' => 0, 'analyst_level' => 0],
        ]);
        $roster->shouldReceive('mappings')->andReturn([]);
        $this->app->instance(EvaluationSubjects::class, $roster);

        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });

        $this->actor(['schedules.view', 'accounts.manage']);
        $this->get(self::HOST.'/admin/analyst-list/page')->assertOk()->assertSee('Line名稱')->assertSee('Fixture private name');
        self::assertTrue(collect($queries)->contains(fn ($sql) => str_contains($sql, 'line_name')));
        self::assertFalse(collect($queries)->contains(fn ($sql) => str_contains($sql, 'line_id')));

        $queries = [];
        $this->actor(['schedules.view', 'schedules.manage', 'accounts.manage']);
        $this->get(self::HOST.'/admin/analyst-list/page')->assertOk()->assertSee('Fixture private name');
        self::assertTrue(collect($queries)->contains(fn ($sql) => str_contains($sql, 'line_name')));
        self::assertFalse(collect($queries)->contains(fn ($sql) => str_contains($sql, 'line_id')));
    }

    public function test_reports_use_local_summaries_and_render_warm_rows_server_side(): void
    {
        $this->actor(['schedules.view', 'evaluations.view']);
        $this->seedReport();

        $this->get(self::HOST.'/admin/analyst-list/page')->assertOk()
            ->assertSeeInOrder(['哆啦', '資深分析師'])->assertDontSee('載入中...')
            ->assertDontSee('/admin/performance/summary/legacy/4?month=2026-11')
            ->assertSee('2026/11月')->assertSee('2026/9月')->assertDontSee('洛老師');

        $this->getJson(self::HOST.'/admin/performance/summary/legacy/4')
            ->assertOk()->assertJsonPath('rating', 'S')->assertJsonPath('score', 69)
            ->assertJsonPath('performance.month.rate', 50)
            ->assertJsonPath('performance.recent10.rate', 60)
            ->assertJsonPath('performance.bonus.rate', 100)
            ->assertJsonMissingPath('salary')->assertJsonMissingPath('line_name');
        $this->get(self::HOST.'/admin/analyst-list/page')->assertOk()
            ->assertSeeInOrder(['資深分析師', '50%', '>69<', '>B<'], false)->assertDontSee('載入中...');
        $this->get(self::HOST.'/admin/performance')->assertOk()
            ->assertSee('ppbRankingFrame')->assertSee('admin-sidebar');
        $this->getJson(self::HOST.'/admin/performance/data')->assertOk()->assertJsonPath('data.0.month_rate',50)->assertJsonPath('data.0.month_win',1)->assertJsonPath('data.0.recent10_rate',60)->assertJsonPath('data.0.bonus_rate',100);

        $this->getJson(self::HOST.'/admin/rating/summary/legacy/4')->assertOk()
            ->assertJsonPath('rating', 'A')->assertJsonPath('next_rating', 'S')->assertJsonPath('change', '升級')
            ->assertJsonPath('salary.short', 200)->assertJsonPath('salary.late', -50)
            ->assertJsonPath('salary.absent', -100)->assertJsonPath('salary.long', 400)
            ->assertJsonPath('salary.video', 400)->assertJsonPath('salary.total', 850)
            ->assertJsonPath('scores', [68, 67, 66]);
        $inner=$this->get(self::HOST.'/admin/rating/index/page')->assertOk()->assertSee('value="D"',false);
        $dom=new \DOMDocument;@$dom->loadHTML($inner->getContent());$x=new \DOMXPath($dom);$cells=array_map(fn($n)=>trim($n->textContent),iterator_to_array($x->query('//tbody[@id="tableBody"]/tr[1]/td')));
        self::assertSame(['200','-50','-100','400','400','850','S','A','升級','68','67','66'],array_slice($cells,1));
        $salary=$this->get(self::HOST.'/admin/rating/salary/page')->assertOk();self::assertStringContainsString('class="total-salary">850</td>',$salary->getContent());
        $inner=$this->get(self::HOST.'/admin/rating/change/page')->assertOk();$dom=new \DOMDocument;@$dom->loadHTML($inner->getContent());$x=new \DOMXPath($dom);self::assertSame(['S','A','升級','68','67','66'],array_slice(array_map(fn($n)=>trim($n->textContent),iterator_to_array($x->query('//tbody[@id="tableBody"]/tr[1]/td'))),1));

        // The second summary and the warm page requests perform no new snapshots.
        $this->getJson(self::HOST.'/admin/rating/summary/legacy/4')->assertOk()->assertJsonPath('salary.total', 850);
        $this->actor(['schedules.view']);
        $this->getJson(self::HOST.'/admin/rating/summary/legacy/4')->assertForbidden();
        $this->getJson(self::HOST.'/admin/performance/summary/legacy/4?month=2026-10')
            ->assertOk()->assertJsonMissingPath('salary')->assertJsonMissingPath('cells.total');
    }

    public function test_current_analyst_list_rating_falls_back_to_legacy_profile(): void
    {
        $this->actor(['schedules.view']);
        $this->seedReport();
        DB::table('ppb_evaluation_ratings')->delete();

        $this->getJson(self::HOST.'/admin/performance/summary/legacy/4')
            ->assertOk()->assertJsonPath('rating', 'B')->assertJsonPath('performance.month.rate', 50);
        $this->get(self::HOST.'/admin/analyst-list/page')->assertOk()
            ->assertSeeInOrder(['50%', '>69<', '>B<'], false)->assertDontSee('載入中...');
    }

    public function test_expired_rows_render_last_known_values_and_refresh_in_background(): void
    {
        $this->actor(['schedules.view']);
        $this->seedReport();

        $this->getJson(self::HOST.'/admin/performance/summary/legacy/4')->assertOk();
        $this->travel(10)->minutes();

        $page = $this->get(self::HOST.'/admin/analyst-list/page')->assertOk()
            ->assertSeeInOrder(['資深分析師', '50%', '>69<', '>B<'], false)->assertDontSee('載入中...');
        $html = $page->getContent();
        // The stale row is refreshed by the browser but is not shown as loading.
        self::assertStringNotContainsString('/admin/performance/summary/legacy/4?month=2026-11', $html);
        self::assertStringNotContainsString('aria-busy', $html);
        $this->get(self::HOST.'/admin/performance')->assertOk()->assertSee('ppbRankingFrame')->assertSee('admin-sidebar');
    }

    public function test_pay_month_tabs_start_at_previous_taipei_month(): void
    {
        $this->actor(['evaluations.view']);
        $headers = ['11月評級', '10月評級', '評級異動', '10月評分', '9月評分', '8月評分'];
        foreach (['index', 'salary', 'change'] as $page) {
            $response = $this->get(self::HOST.'/admin/rating/'.$page.'/page')->assertOk()->assertViewHas('currentMonth', '2026-10')
                ->assertSee('class="tabs"',false);
            self::assertMatchesRegularExpression('/class="tab active"[\s\S]*?data-month="2026-10"/u',$response->getContent());
            preg_match_all('/2026年[0-9]+月/u', $response->getContent(), $tabs);
            self::assertSame(['2026年10月', '2026年9月', '2026年8月', '2026年7月', '2026年6月'], $tabs[0]);

            if ($page !== 'salary') {
                preg_match('/<thead>.*?<\/thead>/s', $response->getContent(), $tableHeader);
                preg_match_all('/(?:[0-9]+月評級|評級異動|[0-9]+月評分)/u', $tableHeader[0], $labels);
                self::assertSame($headers, $labels[0]);
            }
        }
    }

    public function test_summary_works_when_reader_is_offline(): void
    {
        $this->actor(['evaluations.view']);
        $this->seedReport();

        $this->getJson(self::HOST.'/admin/rating/summary/legacy/4')->assertOk()->assertJsonPath('salary.total',850);
        $this->get(self::HOST.'/admin/rating/salary/page')->assertOk()->assertSee('class="total-salary">850</td>',false);

    }

    private function seedReport(): void
    {
        DB::table('ppb_analysts')->insert(['id'=>404,'name'=>'哆啦','rating_level'=>1,'analyst_level'=>1]);
        Schema::create('ppb_legacy_analyst_links',function(Blueprint $t){$t->integer('legacy_analyst_id');$t->integer('analyst_id');});
        DB::table('ppb_legacy_analyst_links')->insert(['legacy_analyst_id'=>4,'analyst_id'=>404]);
        Schema::table('ppb_evaluations',fn($t)=>$t->integer('score_extra_adjustment')->default(0));
        Schema::table('ppb_evaluation_ratings',fn($t)=>$t->integer('rating_level')->nullable());
        foreach (range(7,11) as $i) {
            $month=sprintf('2026-%02d',$i);
            $snapshot=$this->reportSnapshot($month);
            $subject=['subject_type'=>'legacy','subject_id'=>4,'month'=>$month];
            DB::table('ppb_evaluations')->insert($subject+['score_extra_adjustment'=>$i+2]);
            DB::table('ppb_evaluation_ratings')->insert($subject+array_fill_keys(LegacyScheduleCalculator::RATING_FIELDS,0)+['source_id'=>$i,'source_type'=>'monthly','rating_level'=>$i===11?3:2,'revision'=>1,'actor_id'=>71,'source_sha256'=>str_repeat('a',64)]);
            DB::table('ppb_evaluation_videos')->insert(['scheduled_at'=>$month.'-01 00:00:00','guest_1'=>'legacy:4']);
            foreach (range(1,6) as $day) {
                $id=10000+$i*10+$day;
                DB::table('ppb_games')->insert(['id'=>$id,'game_type'=>1,'game_number'=>$day,'market_type'=>1,'recommended_at'=>$month.'-0'.$day.' 00:00:00']);
                if ($day>4) {
                    DB::table('ppb_evaluation_attendance')->insert(['subject_type'=>'legacy','subject_id'=>4,'game_id'=>$id,'attendance_status'=>$day-4]);
                    continue;
                }
                $pick=array_combine($snapshot['pick_columns'],$snapshot['picks'][$day+3]);
                if ($i===7) $pick['is_win']=1;
                $kind=match($day){3=>'bonus',4=>'long',default=>'pick'};
                DB::table('ppb_legacy_pick_contents')->insert(['source_pick_id'=>$pick['id'],'legacy_analyst_id'=>4,'game_id'=>$id,'kind'=>$kind,'legacy_is_win'=>$i===7?1:$pick['is_win'],'legacy_is_substitute'=>0]);
                DB::table('ppb_submissions')->insert(['legacy_source_pick_id'=>$pick['id'],'game_id'=>$id,'kind'=>$kind,'status'=>'legacy_imported','content_body'=>json_encode(['_ppb_legacy_pick_v1'=>true]+$pick)]);
            }
        }

    }

    private function reportSnapshot(string $month): array
    {
        $prior = CarbonImmutable::createFromFormat('!Y-m', $month)->subMonth()->format('Y-m');
        $next = CarbonImmutable::createFromFormat('!Y-m', $month)->addMonth()->format('Y-m');
        $picks = $columns = $schedules = $attendance = $evaluations = $ratings = [];
        foreach ([$prior, $month] as $period) {
            $index = (int) substr($period, -2);
            foreach ([[1, 0, 0, 1], [2, 0, 0, 2], [3, 1, 0, 1], [4, 0, 1, 0]] as [$day, $bonus, $long, $result]) {
                $id = $index * 10 + $day;
                $pick = [
                    'id' => $id, 'gid' => $id, 'analyst_name' => 4, 'is_substitute' => 0,
                    'recommended_time' => $period.sprintf('-%02d 08:00:00', $day),
                    'is_bonus' => $bonus, 'is_long' => $long, 'is_win' => $result,
                    'score_delivery_time' => 60, 'score_word_count' => 60, 'score_format' => 60, 'score_typos' => 60,
                ] + array_fill_keys(LegacyScheduleCalculator::RATING_FIELDS, 0);
                $columns = array_keys($pick);
                $picks[] = array_values($pick);
                $schedules[] = ['id' => $id, 'game_type' => 1, 'game_id' => $day, 'market_type' => 1];
            }
            $attendance[] = ['id' => $index * 10 + 5, 'recommended_time' => $period.'-05 08:00:00', 'attendance_status' => 1];
            $attendance[] = ['id' => $index * 10 + 6, 'recommended_time' => $period.'-06 08:00:00', 'attendance_status' => 2];
            $evaluations[] = ['eval_month' => $period, 'score_extra_adjustment' => $index + 2];
        }
        foreach ([$prior, $month, $next] as $period) {
            $ratings[] = ['rating_month' => $period, 'rating_level' => $period >= '2026-11' ? 3 : 2];
        }
        return [
            'picks' => $picks, 'pick_columns' => $columns, 'schedules' => $schedules,
            'attendance' => $attendance, 'evaluations' => $evaluations, 'ratings' => $ratings,
            'video_counts' => [$prior => 1, $month => 1],
            'recent' => array_map(fn ($i) => ['id' => $i, 'recommended_time' => $month.sprintf('-%02d 08:00:00', $i),
                'is_win' => $i > 4 ? 1 : 2], range(1, 10)),
            'source_sha256' => str_repeat('a', 64), 'profile' => ['id' => 4, 'rating_level' => 1],
        ];
    }

    public function test_verified_legacy_label_does_not_create_a_mapping(): void
    {
        DB::table('ppb_analysts')->insert(['id'=>4,'name'=>'哆啦']);
        $subjects = new EvaluationSubjects;
        self::assertSame([], $subjects->mappings());
        self::assertSame('v2',$subjects->all()[0]['type']);
    }

    public function test_acceptance_fixes_on_shift_and_report_pages(): void
    {
        $this->actor(['schedules.view', 'schedules.manage', 'evaluations.view', 'evaluations.manage']);
        PpbAnalyst::unguarded(fn () => PpbAnalyst::query()->create([
            'id' => 11, 'name' => '阿圈', 'display_name' => '阿圈', 'user_type' => 0, 'status' => 'active',
            'rating_level' => 2, 'analyst_level' => 1,
        ]));
        $game = PpbGame::unguarded(fn () => PpbGame::query()->create([
            'id' => 15, 'month_key' => '2026-11', 'recommended_at' => '2026-11-05 08:00:00',
            'game_type' => 1, 'game_number' => 15, 'status' => 'scheduled', 'matchup_text' => '奧蘭多魔術@鳳凰城太陽',
            'notes' => json_encode(['_ppb_legacy_game_v1' => true, 'lottery_no' => '1234']),
            'wp_locked_at' => '2026-11-05 09:00:00', 'play_type' => 1, 'market_type' => 1,
        ]));
        $assignmentId = DB::table('ppb_assignments')->insertGetId([
            'game_id' => 15, 'current_analyst_id' => 11, 'kind' => 'pick', 'slot_no' => 1, 'status' => 'active',
        ]);
        DB::table('ppb_legacy_pick_contents')->insert([
            'game_id' => 15, 'source_pick_id' => 9001, 'legacy_analyst_id' => 6, 'kind' => 'pick',
            'recommend_pick' => '主隊讓分', 'short_analysis' => '看好前場籃板', 'legacy_is_win' => 1,
        ]);
        DB::table('ppb_submissions')->insert([
            'game_id' => 15, 'assignment_id' => $assignmentId, 'submitted_analyst_id' => 11,
            'legacy_source_pick_id' => 9001, 'kind' => 'pick', 'status' => 'legacy_imported',
        ]);
        DB::table('ppb_publications')->insert(['game_id' => 15, 'status' => 'published', 'verified_at' => '2026-11-05 10:00:00']);

        $shift = $this->get(self::HOST.'/admin/games?p=1')->assertOk()
            ->assertSee('主隊讓分')->assertSee('看好前場籃板')
            ->assertDontSee('尚未串接投稿')->assertDontSee('稿件內容尚未接入新版')
            ->assertSee('1234')->assertDontSee('彩券號 —')
            ->assertSee('編輯／補齊人員')->assertSee('id="delete-game-15"', false)->assertSee('此賽事及其全部稿件')
            ->assertSee('data-dialog-title="修改賽事"', false)
            ->assertSee('<button class="admin-unsettled-button" id="ppbUnsettledButton" type="button"', false)
            ->assertSee('aria-haspopup="dialog" aria-expanded="false" aria-controls="ppbUnsettledDropdown"', false)
            ->assertSee('id="ppbUnsettledDropdown" role="dialog" aria-labelledby="ppbUnsettledTitle" tabindex="-1" hidden', false)
            ->assertSee('! 未結算場次')
            ->assertSee('<strong id="ppbUnsettledTitle">未結算場次</strong><span>待處理</span>', false)
            ->assertDontSee('class="admin-sidebar-label"', false)->assertSee('安全登出')
            ->assertDontSee('首页')->assertDontSee('定時廣播')->assertDontSee('中華民國運動彩券發展協會')
            ->assertSee('data-open-rating', false)->assertSee('id="ratingMask"',false)->assertSee('📋 分析師評鑑');
        $shift->assertViewHas('games', fn ($pager) => $pager->getCollection()->pluck('id')->all() === [15]);

        $this->get(self::HOST.'/admin/games/create?modal=1')->assertOk()
            ->assertSee('盤口類型')->assertSee('手動填寫玩法')->assertSee('BONUS-分析師')->assertDontSee('BOUNS-分析師')
            ->assertDontSee('id="ppbUnsettledCount"', false)->assertDontSee('id="ppbUnsettledDropdown"', false);

        $this->get(self::HOST.'/admin/rating/index/page')->assertOk()
            ->assertSee('11月評級')->assertSee('10月評級')
            ->assertDontSee('12月評級');
        $this->get(self::HOST.'/admin/performance')->assertOk()->assertSee('ppbRankingFrame')->assertSee('admin-sidebar');
        $this->get(self::HOST.'/admin/schedule/videos/page')->assertOk()->assertSee('影音<span>班表</span>',false)->assertSee('＋ 新增班表')->assertSee('週次');
        // Owner 2026-12-16 deleted the hidden CSDA users page.
        $this->get(self::HOST.'/admin/csda/users')->assertNotFound();
    }

    private function seedArchive(array $scores = []): int
    {
        DB::table('ppb_analysts')->insert(['id' => 11, 'name' => '運彩ABC']);
        DB::table('ppb_games')->insert([
            'id' => 15, 'month_key' => '2026-11', 'recommended_at' => '2026-11-05 08:00:00',
            'game_type' => 1, 'game_number' => 15, 'status' => 'scheduled', 'matchup_text' => 'Fixture',
            'notes' => json_encode(['_ppb_legacy_game_v1' => true, 'lottery_no' => '0123']),
        ]);
        DB::table('ppb_legacy_pick_contents')->insert([
            'game_id' => 15, 'source_pick_id' => 9001, 'legacy_analyst_id' => 4, 'kind' => 'pick', 'legacy_is_win' => 1,
        ]);
        DB::table('ppb_submissions')->insert([
            'game_id' => 15, 'legacy_source_pick_id' => 9001, 'submitted_analyst_id' => 11,
            'kind' => 'pick', 'status' => 'legacy_imported', 'content_body' => json_encode(['_ppb_legacy_pick_v1' => true] + $scores),
        ]);

        return DB::table('ppb_assignments')->insertGetId([
            'game_id' => 15, 'kind' => 'pick', 'slot_no' => 1, 'original_analyst_id' => 11, 'current_analyst_id' => 11,
        ]);
    }

    public function test_archive_rating_saves_v2_override_with_revision_and_receipt(): void
    {
        $this->actor(['schedules.view', 'evaluations.view', 'evaluations.manage']);
        // Emulate MySQL session lock calls on this test's one SQLite connection.
        $held = false;
        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('CONNECTION_ID', fn () => 1, 0);
        $pdo->sqliteCreateFunction('IS_USED_LOCK', function () use (&$held) {
            return $held ? 1 : null;
        }, 1);
        $pdo->sqliteCreateFunction('GET_LOCK', function () use (&$held) {
            $held = true;

            return 1;
        }, 2);
        $pdo->sqliteCreateFunction('RELEASE_LOCK', function () use (&$held) {
            $held = false;

            return 1;
        }, 1);
        $scores = array_combine(LegacyScheduleCalculator::RATING_FIELDS, [60, 60, 60, 20, 20, 20, 20, 10, 0]);
        $assignment = $this->seedArchive($scores);
        $archive = DB::table('ppb_legacy_pick_contents')->get()->all();
        $submissions = DB::table('ppb_submissions')->get()->all();
        $url = self::HOST.'/admin/games/15/assignments/'.$assignment.'/rating';
        $rating = $this->getJson($url)->assertOk()->assertJsonPath('pick._source_type', 'legacy')
            ->assertJsonPath('pick._source_id', 9001)->assertJsonPath('sections.delivery', 60)
            ->assertJsonPath('sections.compliance', 60)->assertJsonPath('sections.professional', 90)
            ->assertJsonPath('average', 70)->assertJsonPath('revision', 0)->json();
        $request = array_replace($scores, [
            'score_word_count' => 40, 'schedule_scope' => 'rating', 'operation' => 'rate',
            'source_type' => 'legacy', 'source_id' => 9001, 'month' => '2026-11', 'revision' => 0,
            'source_sha256' => $rating['source_sha256'], 'request_id' => '99b1e56d-7db5-4524-b567-8f028610079a',
        ]);
        $save = self::HOST.$rating['save_url'];
        $this->postJson($save, $request)->assertOk()->assertJsonPath('revision', 1)
            ->assertJsonPath('replayed', false)->assertJsonPath('request_id', $request['request_id']);
        $this->postJson($save, $request)->assertOk()->assertJsonPath('replayed', true);
        $this->postJson($save, array_replace($request, ['request_id' => '99b1e56d-7db5-4524-b567-8f028610079b']))
            ->assertStatus(409);
        $this->assertDatabaseCount('ppb_evaluation_events', 1);
        $this->assertDatabaseHas('ppb_evaluation_events', ['operation' => 'rate', 'request_id' => $request['request_id']]);
        $this->assertDatabaseCount('ppb_evaluation_ratings', 1);
        $this->assertDatabaseHas('ppb_evaluation_ratings', [
            'source_type' => 'legacy', 'source_id' => 9001, 'subject_type' => 'legacy', 'subject_id' => 4,
            'score_word_count' => 40, 'result_state' => null,
        ]);
        self::assertEquals($archive, DB::table('ppb_legacy_pick_contents')->get()->all());
        self::assertEquals($submissions, DB::table('ppb_submissions')->get()->all());
        $this->getJson($url)->assertOk()->assertJsonPath('pick.score_word_count', 40)
            ->assertJsonPath('sections.compliance', 50)->assertJsonPath('revision', 1);

        $report = app(EvaluationService::class)
            ->load(['type' => 'legacy', 'id' => 4, 'native_id' => null], '2026-11');
        $pick = collect($report['current']['selected']['records'])->firstWhere('_source_id', 9001);
        self::assertSame(40, $pick['score_word_count']);
        self::assertSame(1, $pick['is_win']);
    }

    public function test_csda_users_page_is_deleted_and_its_data_is_kept(): void
    {
        // Owner 2026-12-16: route, controller and view deleted; the imported table stays.
        (require database_path('migrations/2026_11_26_000016_import_csda_users_line_names_and_reassign_picks.php'))->createTables();
        DB::table('ppb_csda_users')->insert(['legacy_id' => 1, 'name' => 'Synthetic 1', 'type' => 1, 'line_id' => 'Usyn1', 'is_active' => true]);
        $this->actor(['schedules.view', 'schedules.manage', 'accounts.manage']);
        $this->get(self::HOST.'/admin/csda/users')->assertNotFound();
        $this->assertDatabaseCount('ppb_csda_users', 1);
    }

    private function submitUnsettledSlot(int $assignment): void
    {
        $slot = DB::table('ppb_assignments')->find($assignment);
        DB::table('ppb_submissions')->insert([
            'assignment_id' => $assignment, 'game_id' => $slot->game_id, 'kind' => $slot->kind,
            'submitted_analyst_id' => $slot->current_analyst_id, 'status' => 'submitted',
            'recommend_pick' => '推 全場大分', 'analysis_text' => '分析內容', 'submitted_at' => now(),
        ]);
    }

    public function test_unsettled_badge_loads_asynchronously_and_counts_distinct_legacy_games(): void
    {
        $this->actor(['schedules.view']);
        $this->seedArchive();
        DB::table('ppb_games')->where('id', 15)->update([
            'month_key' => '2026-10', 'recommended_at' => '2026-10-27 03:00:00',
        ]);
        DB::table('ppb_games')->insert([
            ['id' => 116, 'month_key' => '2026-10', 'game_type' => 2, 'game_number' => 24, 'recommended_at' => '2026-10-22 08:00:00',
                'matchup_text' => '奧蘭多魔術@鳳凰城太陽', 'status' => 'completed',
                'notes' => '{"_ppb_legacy_game_v1":true,"legacy_source_schedule_id":16}'],
            ['id' => 19, 'month_key' => '2026-10', 'game_type' => 1, 'game_number' => 19, 'recommended_at' => '2026-10-24 03:00:00',
                'matchup_text' => 'Unrelated V2 game', 'status' => 'completed', 'notes' => null],
        ]);
        $url = self::HOST.'/admin/games/unsettled-count';

        $this->get(self::HOST.'/admin/games')->assertOk()
            ->assertSee('data-url="/admin/games/unsettled-count">—</span>', false);
        Cache::put('ppb:legacy-unsettled:v10:2026-11-01:last', 7);
        $this->get(self::HOST.'/admin/games')->assertOk()
            ->assertSee('class="admin-unsettled-count" id="ppbUnsettledCount" data-url="/admin/games/unsettled-count">7</span>', false);

        foreach ([116,19] as $id) {
            $this->submitUnsettledSlot(DB::table('ppb_assignments')->insertGetId(['game_id'=>$id,'kind'=>'pick','slot_no'=>1,'current_analyst_id'=>11,'original_analyst_id'=>11]));
        }
        DB::table('ppb_legacy_pick_contents')->where('source_pick_id',9001)->update(['legacy_is_win'=>0]);
        DB::table('ppb_submissions')->where('legacy_source_pick_id',9001)->update(['content_body'=>null]);

        $games = [
            ['code' => 'E24', 'at' => '—', 'matchup' => '奧蘭多魔術@鳳凰城太陽', 'url' => '/admin/games?game_id=116#ppb-game-116'],
            ['code' => 'G19', 'at' => '—', 'matchup' => 'Unrelated V2 game', 'url' => '/admin/games?game_id=19#ppb-game-19'],
            ['code' => 'G15', 'at' => '—', 'matchup' => 'Fixture', 'url' => '/admin/games?game_id=15#ppb-game-15'],
        ];
        $expected = ['count' => count($games), 'games' => $games];
        $this->getJson($url)->assertOk()->assertExactJson($expected);
        $this->getJson($url)->assertOk()->assertExactJson($expected);
        // The last known count renders immediately; the browser then refreshes it.
        $this->get(self::HOST.'/admin/games')->assertOk()
            ->assertSee('class="admin-unsettled-count" id="ppbUnsettledCount" data-url="/admin/games/unsettled-count">3</span>', false);

        $this->travel(5)->minutes();
        $this->getJson($url)->assertOk()->assertExactJson($expected);
        self::assertSame(3, \App\Services\Ppb\LegacyUnsettledCount::lastKnown());
        $this->travel(6)->minutes();

        Schema::drop('ppb_games');
        $this->getJson($url)->assertOk()->assertExactJson(['count' => null, 'games' => []]);
    }

    public function test_unsettled_list_and_badge_roll_over_at_taipei_midnight_for_picks_and_bonus(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-29 23:59:59', 'Asia/Taipei'));
        $this->actor(['schedules.view']);
        $this->pickResultsTable();
        DB::table('ppb_analysts')->insert(['id' => 12, 'name' => '羽羽']);
        foreach ([
            1 => ['pick', '2026-11-28 00:00:00'],
            2 => ['bonus', '2026-11-28 15:59:59'],
            3 => ['pick', '2026-11-28 16:00:00'], // Taipei 11/29 00:00, inclusive
            4 => ['bonus', '2026-11-29 08:00:00'],
            5 => ['bonus', '2026-12-28 15:59:59'],
            6 => ['pick', '2026-12-28 16:00:00'], // Taipei 12/29 00:00, exclusive
        ] as $id => [$kind, $utc]) {
            DB::table('ppb_games')->insert([
                'id' => $id, 'month_key' => substr($utc, 0, 7), 'game_type' => 1, 'game_number' => $id,
                'recommended_at' => $utc, 'status' => 'completed',
            ]);
            $this->submitUnsettledSlot(DB::table('ppb_assignments')->insertGetId([
                'game_id' => $id, 'kind' => $kind, 'slot_no' => 1, 'original_analyst_id' => 12, 'current_analyst_id' => 12,
            ]));
        }
        $url = self::HOST.'/admin/games/unsettled-count';
        $this->getJson($url)->assertOk()->assertJsonPath('count', 3)->assertJsonCount(3, 'games')
            ->assertJsonPath('games.0.code', 'G3')->assertJsonPath('games.1.code', 'G4')
            ->assertJsonPath('games.1.bonus_pending', true)->assertJsonPath('games.2.code', 'G5');
        $this->get(self::HOST.'/admin/games')->assertOk()->assertSee('data-url="/admin/games/unsettled-count">3</span>', false);

        $this->travel(1)->second();
        self::assertNull(\App\Services\Ppb\LegacyUnsettledCount::lastKnown());
        $this->getJson($url)->assertOk()->assertJsonPath('count', 2)->assertJsonCount(2, 'games')
            ->assertJsonPath('games.0.code', 'G5')->assertJsonPath('games.0.bonus_pending', true)
            ->assertJsonPath('games.1.code', 'G6');
        $this->get(self::HOST.'/admin/games')->assertOk()->assertSee('data-url="/admin/games/unsettled-count">2</span>', false);
    }

    public function test_unsettled_badge_excludes_only_the_three_game_ids_without_changing_records(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-23 12:00:00', 'Asia/Taipei'));
        $this->actor(['schedules.view']);
        $this->pickResultsTable();
        DB::table('ppb_analysts')->insert(['id' => 12, 'name' => '分析師']);
        foreach ([
            713 => [1, '2026-12-01', '測試 測試上傳A@測試上傳B'],
            636 => [11, '2026-11-04', '美國職籃 費城76人@底特律活塞'],
            639 => [14, '2026-11-05', '世界大賽(BO5) DK戰隊@BLG戰隊'],
            785 => [11, '2026-12-04', '美國職籃 金州勇士@洛杉磯快艇'],
        ] as $id => [$number, $date, $matchup]) {
            DB::table('ppb_games')->insert([
                'id' => $id, 'month_key' => substr($date, 0, 7), 'game_type' => 1, 'game_number' => $number,
                'recommended_at' => $date.' 08:00:00', 'status' => 'completed', 'matchup_text' => $matchup,
            ]);
            $assignment = DB::table('ppb_assignments')->insertGetId([
                'game_id' => $id, 'kind' => 'pick', 'slot_no' => 1, 'original_analyst_id' => 12, 'current_analyst_id' => 12,
            ]);
            DB::table('ppb_submissions')->insert([
                'game_id' => $id, 'assignment_id' => $assignment, 'kind' => 'pick', 'submitted_analyst_id' => 12,
                'status' => 'submitted', 'recommend_pick' => '推 全場大分', 'analysis_text' => '分析內容',
            ]);
        }
        $records = fn () => collect(['ppb_games', 'ppb_assignments', 'ppb_submissions', 'ppb_pick_results'])
            ->map(fn ($table) => DB::table($table)->get()->toJson())->all();
        $before = $records();
        Cache::put('ppb:legacy-unsettled:v5:2026-12-23', ['count' => 4, 'games' => []]);
        Cache::put('ppb:legacy-unsettled:last:v2', ['count' => 4, 'games' => []]);
        self::assertNull(\App\Services\Ppb\LegacyUnsettledCount::lastKnown());
        $this->getJson(self::HOST.'/admin/games/unsettled-count')->assertOk()->assertExactJson([
            'count' => 1, 'games' => [[
                'code' => 'G11', 'at' => '—', 'matchup' => '美國職籃 金州勇士@洛杉磯快艇',
                'url' => '/admin/games?game_id=785#ppb-game-785',
            ]],
        ]);
        $this->get(self::HOST.'/admin/games?game_id=636')->assertOk()
            ->assertSee('data-url="/admin/games/unsettled-count">1</span>', false)
            ->assertSee('id="ppb-game-636"', false);
        self::assertSame($before, $records());
    }

    public function test_unsettled_links_open_the_exact_historical_card_with_result_controls(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-23 12:00:00', 'Asia/Taipei'));
        $this->actor(['schedules.view', 'schedules.manage']);
        $this->pickResultsTable();
        DB::table('ppb_analysts')->insert(['id'=>12, 'name'=>'分析師']);
        $picks = [];
        foreach ([784=>[1,'2026-11-23'], 785=>[2,'2026-11-23'], 786=>[1,'2026-12-22']] as $id=>[$type,$date]) {
            DB::table('ppb_games')->insert([
                'id'=>$id, 'game_type'=>$type, 'game_number'=>68, 'month_key'=>substr($date, 0, 7),
                'recommended_at'=>$date.' 08:00:00', 'matchup_text'=>'多倫多暴龍@曼斐斯灰熊', 'status'=>'completed',
            ]);
            $picks[$id] = DB::table('ppb_assignments')->insertGetId([
                'game_id'=>$id, 'kind'=>'pick', 'slot_no'=>1, 'current_analyst_id'=>12, 'original_analyst_id'=>12,
            ]);
            DB::table('ppb_submissions')->insert([
                'game_id'=>$id, 'assignment_id'=>$picks[$id], 'kind'=>'pick', 'submitted_analyst_id'=>12,
                'status'=>'submitted', 'recommend_pick'=>'推 不讓分 多倫多暴龍', 'analysis_text'=>'短文內容',
            ]);
        }
        DB::table('ppb_games')->insert(['id'=>787, 'month_key'=>'2026-12', 'game_type'=>1, 'game_number'=>69,
            'recommended_at'=>'2026-12-23 08:00:00', 'status'=>'scheduled']);
        $games = $this->getJson(self::HOST.'/admin/games/unsettled-count')->assertOk()->assertJsonCount(3, 'games')->json('games');
        foreach ($games as $game) {
            $url = $game['url'];
            self::assertMatchesRegularExpression('~^/admin/games[?]game_id=([1-9][0-9]*)#ppb-game-\1$~', $url);
            [$path, $anchor] = explode('#', $url);
            $id = (int) substr($anchor, strlen('ppb-game-'));
            self::assertArrayHasKey($id, $picks);
            $this->get(self::HOST.$path)->assertOk()->assertViewIs('ppb.games-index')
                ->assertViewHas('games', fn ($page) => $page->pluck('id')->all() === [$id])
                ->assertSee('id="'.$anchor.'"', false)
                ->assertSee('data-result-url="/admin/games/'.$id.'/assignments/'.$picks[$id].'/result"', false)
                ->assertSee('推 不讓分 多倫多暴龍');
            unset($picks[$id]);
        }
    }

    public function test_unsettled_count_returns_an_empty_list_when_no_legacy_games_qualify(): void
    {
        $this->actor(['schedules.view']);
        $this->getJson(self::HOST.'/admin/games/unsettled-count')->assertOk()
            ->assertExactJson(['count' => 0, 'games' => []]);
        $this->get(self::HOST.'/admin/games')->assertOk()
            ->assertSee('data-url="/admin/games/unsettled-count">0</span>', false);
    }

    public function test_unsettled_count_requires_an_authenticated_schedule_viewer(): void
    {
        $url = self::HOST.'/admin/games/unsettled-count';
        $this->getJson($url)->assertUnauthorized();
        $this->actor([]);
        $this->getJson($url)->assertForbidden();
    }

    public function test_game_modals_show_current_taipei_absences_and_lottery_field(): void
    {
        $this->actor(['schedules.view', 'schedules.manage']);
        $this->seedArchive();
        DB::table('ppb_analysts')->where('id', 11)->update(['user_type' => 1]);
        DB::table('ppb_analysts')->insert(['id' => 12, 'name' => '零場分析師']);
        DB::table('ppb_games')->insert([
            'id' => 16, 'month_key' => '2026-11', 'recommended_at' => '2026-11-06 08:00:00',
            'game_type' => 1, 'game_number' => 16, 'status' => 'scheduled', 'matchup_text' => 'Native fixture',
        ]);
        DB::table('ppb_evaluation_attendance')->insert([
            ['game_id' => 15, 'subject_type' => 'legacy', 'subject_id' => 4, 'attendance_status' => 2],
            ['game_id' => 16, 'subject_type' => 'legacy', 'subject_id' => 4, 'attendance_status' => 2],
        ]);

        $this->get(self::HOST.'/admin/games/15/edit?modal=1')->assertOk()
            ->assertSeeInOrder(['台彩賽事編號', 'value="0123"'], false)
            ->assertSee('運彩ABC ( 當月曠職 2 場 )</option></select></label>', false)
            ->assertSee('零場分析師</option>', false);
        $this->get(self::HOST.'/admin/games/create?modal=1&match_date=2026-10-31')->assertOk()
            ->assertSee('運彩ABC ( 當月曠職2場 )');
        $options = self::HOST.'/admin/games/form-options?date=2026-12-01';
        $this->getJson($options)->assertOk()->assertJsonPath('absences.11', 2)->assertJsonMissingPath('absences.12');

        $this->travel(5)->minutes();
        DB::table('ppb_evaluation_attendance')->where('game_id',16)->delete();
        $this->getJson($options)->assertOk()->assertJsonPath('absences.11', 1);
    }

    public function test_edit_submits_lottery_number_as_notes_metadata_without_changing_display_number(): void
    {
        $this->actor(['schedules.view', 'schedules.manage']);
        $this->seedArchive();
        foreach ([31, 32, 33, 34, 35] as $id) { DB::table('ppb_analysts')->insert(['id' => $id, 'name' => 'Fixture analyst '.$id, 'status' => 'active', 'user_type' => 0]); }
        DB::table('ppb_analysts')->insert(['id' => 36, 'name' => 'Fixture reviewer', 'status' => 'active', 'user_type' => 1]);
        $game = PpbGame::findOrFail(15);
        $revision = \App\Services\Ppb\ScheduleVersion::game($game);
        $manager = Mockery::mock(\App\Services\Ppb\ScheduleManager::class);
        $manager->shouldReceive('update')->once()->withArgs(function ($target, $data, $slots, $token) use ($revision) {
            self::assertSame(15, $target->id);
            self::assertSame($revision, $token);
            self::assertArrayNotHasKey('game_number', $data);
            self::assertSame([
                '_ppb_legacy_game_v1' => true, 'lottery_no' => '0042', 'notes' => '賽事備註',
            ], json_decode($data['notes'], true));

            return true;
        })->andReturn($game);
        $this->app->instance(\App\Services\Ppb\ScheduleManager::class, $manager);

        $this->put(self::HOST.'/admin/games/15?modal=1', [
            'revision_token' => $revision, 'lottery_no' => '0042', 'notes' => '賽事備註',
            'game_type' => 1, 'match_date' => '2026-11-05', 'match_time' => '16:00',
            'matchup_mode' => 'manual', 'manual_matchup' => 'Away@Home', 'play_type' => 2, 'market_type' => 1,
            // Old edit modal requires analyst_name1-5, analyst_nameb and reviewer (edit 95-343).
            'short' => [1 => 11, 2 => 31, 3 => 32, 4 => 33, 5 => 34], 'bonus_id' => 35, 'reviewer_analyst_id' => 36,
        ])->assertRedirect(self::HOST.'/admin/games#ppb-game-15')->assertSessionHasNoErrors();

        $this->app->forgetInstance(\App\Services\Ppb\ScheduleManager::class);
        // The iframe follows the redirect first, then the parent reloads the schedule.
        $index = self::HOST.'/admin/games';
        $this->get($index)->assertOk()->assertSee('data-game-edit-success="1"', false);
        $this->get($index)->assertOk()->assertSee('賽事資訊與分析師指派已更新。')->assertSee('id="ppb-game-15"', false);
        $this->get($index)->assertOk()->assertDontSee('賽事資訊與分析師指派已更新。');
    }

    public function test_history_only_shift_starts_with_the_most_recent_past_games(): void
    {
        $this->actor(['schedules.view']);
        foreach (range(1, 15) as $id) {
            PpbGame::unguarded(fn () => PpbGame::query()->create([
                'id' => $id, 'month_key' => '2026-10', 'recommended_at' => sprintf('2026-10-%02d 03:00:00', $id),
                'game_type' => 1, 'game_number' => $id, 'status' => 'scheduled', 'matchup_text' => 'Past '.$id,
            ]));
        }
        $this->get(self::HOST.'/admin/games')->assertOk()->assertViewHas('games',
            fn ($pager) => $pager->getCollection()->pluck('id')->all() === range(6, 15)
        );
    }

    public function test_overview_renders_old_style_rows_grouped_by_taipei_date(): void
    {
        $this->actor(['schedules.view']);
        PpbGame::unguarded(fn () => PpbGame::query()->create([
            'id' => 31, 'month_key' => '2026-11', 'recommended_at' => '2026-11-01 03:00:00',
            'game_type' => 1, 'game_number' => 31, 'status' => 'scheduled', 'matchup_text' => 'Away@Home',
            'play_type' => 1, 'play_value' => '+10.5', 'has_long_article' => true,
            'notes' => json_encode(['lottery_no' => '306']),
        ]));
        // ADM:801-807: the 分析文 badge follows an is_long pick, not the game flag alone.
        DB::table('ppb_legacy_pick_contents')->insert(['game_id' => 31, 'source_pick_id' => 9031, 'legacy_analyst_id' => 4, 'kind' => 'long']);
        PpbGame::unguarded(fn () => PpbGame::query()->create([
            'id' => 32, 'month_key' => '2026-11', 'recommended_at' => '2026-11-01 08:00:00',
            'game_type' => 2, 'game_number' => 2, 'status' => 'scheduled', 'matchup_text' => 'East@West',
            'play_type' => 3, 'has_long_article' => false,
        ]));
        $response = $this->get(self::HOST.'/admin/schedule/overview')->assertOk()
            ->assertSee('<form class="search-card"', false)
            ->assertSee('<button type="submit" class="search-btn">搜尋</button>', false)
            ->assertSee('<span class="date-label">11/01（日）</span>', false)
            ->assertSee('<span class="tag tag-g">G31</span>', false)
            ->assertSee('<span class="time-tag time-11">11點</span>', false)
            ->assertSee('>推 讓分 +10.5</span>', false)
            ->assertSee('<span class="lottery" title="台彩賽事編號">306</span>', false)
            ->assertSee('Away@Home', false)
            ->assertSee('<span class="tag tag-e">E2</span>', false)
            ->assertSee('<span class="time-tag time-16">16點</span>', false)
            ->assertSee('>推 大小分</span>', false)
            ->assertSee('East@West', false);
        self::assertSame(1, substr_count($response->getContent(), '<span class="article-tag">分析文</span>'));
    }

    public function test_legacy_public_schedule_links_keep_filters_and_open_without_login(): void
    {
        $this->assertGuest('ppb');
        foreach ([
            'scheduleOverview' => ['/schedule-overview', '賽事排班總覽'],
            'analysisScheduleOverview' => ['/analysis-schedule', '分析文排班總覽'],
        ] as $action => [$target, $title]) {
            $filters = 'p=2&match_date=2026-11-01';
            foreach ([
                "/eveonline_AdminSchedule_{$action}.html?$filters",
                "/Admin/AdminSchedule/$action?$filters",
                "/index.php?s=/Admin/AdminSchedule/$action&$filters",
            ] as $entry) {
                $response = $this->get(self::HOST.$entry)->assertStatus(302)
                    ->assertHeader('Location', $target.'?'.$filters);
                $this->get(self::HOST.$response->headers->get('Location'))->assertOk()
                    ->assertSee("<title>$title</title>", false)->assertDontSee('admin-sidebar')->assertDontSee('_token');
            }
        }
        $this->assertGuest('ppb');
    }

    public function test_public_schedule_overview_is_read_only_for_guests(): void
    {
        PpbGame::unguarded(fn () => PpbGame::query()->create([
            'id' => 41, 'month_key' => '2026-11', 'recommended_at' => '2026-11-01 03:00:00',
            'game_type' => 1, 'game_number' => 41, 'status' => 'scheduled', 'matchup_text' => 'Guest@Host',
            'play_type' => 2, 'has_long_article' => true, 'notes' => json_encode(['lottery_no' => '777']),
        ]));
        DB::table('ppb_legacy_pick_contents')->insert(['game_id' => 41, 'source_pick_id' => 9041, 'legacy_analyst_id' => 4, 'kind' => 'long']);
        $response = $this->get(self::HOST.'/schedule-overview')->assertOk()
            ->assertSee('<title>賽事排班總覽</title>', false)
            ->assertSee('<span class="tag tag-g">G41</span>', false)
            ->assertSee('>推 不讓分</span>', false)
            ->assertSee('<span class="lottery" title="台彩賽事編號">777</span>', false)
            ->assertSee('<span class="article-tag">分析文</span>', false)
            ->assertSee('<div class="ss-row">', false);
        $html = $response->getContent();
        self::assertStringNotContainsString('/admin', $html);
        self::assertStringNotContainsString('_token', $html);
        self::assertStringNotContainsString('admin-sidebar', $html);
        self::assertStringNotContainsString('admin-topbar', $html);
        self::assertStringNotContainsString('method="post"', strtolower($html));
        self::assertStringContainsString('public', (string) $response->headers->get('Cache-Control'));
        self::assertSame([], $response->headers->getCookies());
        $this->get(self::HOST.'/schedule-overview?p=2')->assertOk();
        $this->get(self::HOST.'/schedule-overview?match_no=G41')->assertOk()->assertSee('G41');
    }

    public function test_admin_schedule_pages_still_require_login_after_public_overview(): void
    {
        foreach (['/admin/schedule/overview', '/admin/games', '/admin/games/41', '/admin/analyst-list', '/admin/games/unsettled-count'] as $path) {
            $status = $this->get(self::HOST.$path)->getStatusCode();
            self::assertContains($status, [302, 401], $path);
        }
    }

    private function seedArticleGames(): void
    {
        DB::table('ppb_analysts')->insert(['id' => 61, 'name' => 'Writer', 'color' => '#ffcfc9', 'background' => '#b10202', 'line_id' => 'Uprivate']);
        foreach ([[51, '2026-11-01 03:00:00', 1], [52, '2026-11-01 08:00:00', 2], [53, '2026-11-02 08:00:00', 3]] as [$id, $at, $number]) {
            PpbGame::unguarded(fn () => PpbGame::query()->create([
                'id' => $id, 'month_key' => '2026-11', 'recommended_at' => $at, 'game_type' => 1, 'game_number' => $number,
                'status' => 'scheduled', 'matchup_text' => 'Match '.$id, 'has_long_article' => true,
            ]));
            DB::table('ppb_assignments')->insert(['game_id' => $id, 'current_analyst_id' => 61, 'kind' => 'long', 'status' => 'active']);
        }
    }

    public function test_articles_page_uses_old_system_rows(): void
    {
        $this->actor(['schedules.view']);
        $this->seedArticleGames();
        $html = $this->get(self::HOST.'/admin/schedule/articles')->assertOk()
            ->assertSee('<div class="month-title">2026 年 11 月</div>', false)
            ->assertSee('<span class="date-label">11/01（日）</span>', false)
            ->assertSee('<span class="tag tag-g">G1</span>', false)
            ->assertSee('<span class="analyst-tag" style="background:#b10202;color:#ffcfc9">Writer</span>', false)
            ->assertSee('<div class="ss-row new-date">', false)
            ->assertSee('Match 53', false)
            ->getContent();
        self::assertSame(1, substr_count($html, '<span class="date-label"></span>'));
    }

    public function test_public_analysis_schedule_is_read_only_for_guests(): void
    {
        $this->seedArticleGames();
        $response = $this->get(self::HOST.'/analysis-schedule')->assertOk()
            ->assertSee('<title>分析文排班總覽</title>', false)
            ->assertSee('<meta name="robots" content="noindex, nofollow, noarchive">', false)
            ->assertSee('<span class="tag tag-g">G2</span>', false)
            ->assertSee('Writer', false);
        $html = $response->getContent();
        foreach (['/admin', '_token', 'admin-sidebar', 'admin-topbar', 'Uprivate'] as $needle) {
            self::assertStringNotContainsString($needle, $html);
        }
        self::assertStringNotContainsString('method="post"', strtolower($html));
        self::assertStringContainsString('public', (string) $response->headers->get('Cache-Control'));
        self::assertSame([], $response->headers->getCookies());
        $this->get(self::HOST.'/analysis-schedule?p=2')->assertOk();
        self::assertContains($this->get(self::HOST.'/admin/schedule/articles')->getStatusCode(), [302, 401]);
    }

    public function test_videos_page_uses_old_system_cards():void {
        $this->actor(['schedules.view','evaluations.view','evaluations.manage']);
        DB::table('ppb_analysts')->insert(['id'=>62,'name'=>'Synthetic guest','user_type'=>0,'color'=>'#f3f9fd','background'=>'#0642b1']);
        DB::table('ppb_evaluation_videos')->insert(['scheduled_at'=>'2026-11-08 04:00:00','guest_1'=>'v2:62','week_no'=>1,'sport_label'=>'NBA','host_name'=>'Synthetic host','editor_name'=>'Synthetic editor','cancelled'=>true]);
        $this->get(self::HOST.'/admin/schedule/videos')->assertOk()->assertSee('admin-sidebar')->assertSee('/admin/schedule/videos/page');
        $html=$this->get(self::HOST.'/admin/schedule/videos/page')->assertOk()->assertDontSee('admin-sidebar')->assertSee('sport-tag nba')->assertSee('11/8（第一周）')->assertSee('/Public/ui/images/Synthetic guest.png')->assertSee('background:#0642b1; color:#f3f9fd;',false)->assertDontSee('來賓 3</span>',false)->assertSee('Synthetic editor')->assertSee('＋ 新增班表')->assertDontSee('已取消')->assertDontSee('assets/ppb/people')->getContent();
        self::assertStringContainsString('id="addModal"',$html);self::assertStringContainsString('確定要刪除這筆班表嗎？',$html);
    }

    public function test_attendance_deletions_migration_recovers_partial_first_attempt(): void
    {
        Schema::create('ppb_attendance_deletions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('legacy_record_id')->unique();
            $table->unsignedBigInteger('legacy_gid');
            $table->string('subject_type', 12);
            $table->unsignedBigInteger('subject_id');
            $table->tinyInteger('attendance_status');
            $table->dateTime('recommended_time');
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->uuid('request_id')->unique();
            $table->timestamp('deleted_at')->nullable();
            $table->timestamp('restored_at')->nullable();
            $table->timestamps();
        });
        $migration = require database_path('migrations/2026_11_27_000019_create_ppb_attendance_deletions.php');
        $migration->up();
        $migration->up();
        self::assertTrue(Schema::hasIndex('ppb_attendance_deletions', 'ppb_att_del_subject_restored_idx'));
        self::assertTrue(Schema::hasIndex('ppb_attendance_deletions', 'ppb_attendance_deletions_request_id_unique'));
        foreach (Schema::getIndexes('ppb_attendance_deletions') as $index) {
            self::assertLessThanOrEqual(64, strlen($index['name']));
        }
    }

    public function test_attendance_deletions_migration_adds_all_indexes_to_primary_only_table(): void
    {
        // Live state after the failed first attempt: all columns, PRIMARY only.
        Schema::create('ppb_attendance_deletions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('legacy_record_id');
            $table->unsignedBigInteger('legacy_gid');
            $table->string('subject_type', 12);
            $table->unsignedBigInteger('subject_id');
            $table->tinyInteger('attendance_status');
            $table->dateTime('recommended_time');
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->uuid('request_id');
            $table->timestamp('deleted_at');
            $table->timestamp('restored_at')->nullable();
            $table->timestamps();
        });
        (require database_path('migrations/2026_11_27_000019_create_ppb_attendance_deletions.php'))->up();
        foreach (['ppb_attendance_deletions_legacy_record_id_unique', 'ppb_attendance_deletions_request_id_unique',
            'ppb_att_del_subject_restored_idx'] as $name) {
            self::assertTrue(Schema::hasIndex('ppb_attendance_deletions', $name), $name);
        }
        self::assertCount(13, Schema::getColumnListing('ppb_attendance_deletions'));
    }
    public function test_edit_page_and_dialog_group_each_analyst_with_their_own_fields(): void
    {
        $this->actor(['schedules.view', 'schedules.manage']);
        $this->seedArchive();
        foreach (['', '?modal=1'] as $query) {
            $page = $this->get(self::HOST.'/admin/games/15/edit'.$query)->assertOk()->assertDontSee('BOUNS-分析師');
            $dom = new \DOMDocument();
            @$dom->loadHTML('<?xml encoding="UTF-8">'.$page->getContent());
            $xpath = new \DOMXPath($dom);
            $slots = $xpath->query('//form[@id="ppbScheduleForm"]//div[@class="ppb-analyst-slot"]');
            self::assertCount(6, $slots);
            foreach ($slots as $index => $slot) {
                $key = $index === 5 ? 'b' : $index + 1;
                $names = [];
                foreach ($xpath->query('.//*[@name]', $slot) as $field) {
                    $names[] = $field->getAttribute('name');
                }
                self::assertSame([$key === 'b' ? 'bonus_id' : "short[$key]", "recommend_pick$key", "short_analysis$key"], $names);
                self::assertStringContainsString($key === 'b' ? 'BONUS-分析師' : "短文-分析師$key", $slot->textContent);
                self::assertStringContainsString('推薦內容', $slot->textContent);
                self::assertStringContainsString('分析內容', $slot->textContent);
            }
        }
    }

    public function test_d19_edit_modal_prefills_raw_recommendation_and_analysis_without_substitute_suffix():void
    {
        $this->actor(['schedules.view','schedules.manage']);$assignment=$this->seedArchive();
        DB::table('ppb_legacy_pick_contents')->where('source_pick_id',9001)->update(['recommend_pick'=>' 推薦 <&> ','short_analysis'=>" \r\n第一段\n\n第二段 "]);
        $page=$this->get(self::HOST.'/admin/games/15/edit?modal=1')->assertOk();
        $page->assertSee('name="recommend_pick1"',false)->assertSee('value=" 推薦 &lt;&amp;&gt; "',false);
        $page->assertSee('name="short_analysis1"',false)->assertSee(" \r\n第一段\n\n第二段 ",false);
        $page->assertDontSee('name="short_analysis_long"',false);
    }

    private function cancellationReadFixtureSchema(): void
    {
        Schema::create('ppb_schedule_scopes',function(Blueprint $t){$t->string('month_key');$t->integer('game_type');$t->unique(['month_key','game_type']);});
        Schema::create('ppb_substitutions',function(Blueprint $t){$t->id();$t->unsignedBigInteger('assignment_id');});
        Schema::table('ppb_games',function(Blueprint $t){$t->string('cancel_reason')->nullable();$t->dateTime('cancelled_at')->nullable();});
    }

    public function test_game_management_has_delete_but_no_cancel_button_form_or_route_for_staff(): void
    {
        $this->cancellationReadFixtureSchema();
        $this->actor(['schedules.view','schedules.manage']);
        PpbGame::unguarded(fn()=>PpbGame::create(['id'=>700,'month_key'=>'2026-11','game_type'=>1,'game_number'=>1,'active_number'=>1,'status'=>'scheduled','recommended_at'=>'2026-11-01 03:00:00','matchup_text'=>'Synthetic Away@Home']));
        foreach(['/admin/games','/admin/games/700'] as $path){
            $page=$this->get(self::HOST.$path)->assertOk();
            foreach(['取消賽事','ppbCancelGame','ppb-shift-cancel-open','data-cancel-url','/games/700/cancel'] as $gone)$page->assertDontSee($gone,false);
            if ($path === '/admin/games') {
                $page->assertSee('delete-game-700', false)->assertSee('data-game-edit-conflict', false);
            } else {
                $page->assertDontSee('delete-game', false);
            }
        }
        self::assertFalse(\Illuminate\Support\Facades\Route::has('ppb.games.cancel'));
        $before=DB::table('ppb_games')->get()->toJson();$events=DB::table('ppb_schedule_events')->get()->toJson();
        $this->postJson(self::HOST.'/admin/games/700/cancel',['reason'=>'removed entry','revision_token'=>\App\Services\Ppb\ScheduleVersion::game(PpbGame::find(700))])->assertNotFound();
        self::assertSame($before,DB::table('ppb_games')->get()->toJson());self::assertSame($events,DB::table('ppb_schedule_events')->get()->toJson());
        self::assertFalse(method_exists(\App\Http\Controllers\Ppb\GameController::class,'cancel'));
        self::assertFalse(method_exists(\App\Services\Ppb\ScheduleManager::class,'cancel'));
    }

    public function test_historical_cancelled_game_still_renders_compatibility_fields_without_actions(): void
    {
        $this->cancellationReadFixtureSchema();
        $this->actor(['schedules.view','schedules.manage']);
        PpbGame::unguarded(fn()=>PpbGame::create(['id'=>701,'month_key'=>'2026-11','game_type'=>1,'game_number'=>2,'active_number'=>2,'status'=>'cancelled','recommended_at'=>'2026-11-01 03:00:00','matchup_text'=>'Historical Away@Home','cancel_reason'=>'Historical fixture reason']));
        $this->get(self::HOST.'/admin/games/701')->assertOk()->assertSee('已取消')->assertSee('Historical fixture reason')->assertDontSee('刪除賽事')->assertDontSee('取消賽事')->assertDontSee('action="'.self::HOST.'/admin/games/701/cancel"',false);
        self::assertSame('cancelled',PpbGame::find(701)->status);
        $this->get(self::HOST.'/admin/games?status=cancelled')->assertOk()->assertDontSee('id="delete-game-701"',false);
    }

    public static function deletablePublicationStates():array{return [['submitted'],['published']];}
    public function test_score_event_labels_distinguish_ai_from_defaults_without_exposing_hashes(): void
    {
        $this->cancellationReadFixtureSchema();
        $this->actor(['schedules.view','schedules.manage']);
        PpbGame::unguarded(fn()=>PpbGame::create(['id'=>700,'month_key'=>'2026-11','game_type'=>1,'game_number'=>1,'active_number'=>1,'status'=>'scheduled','recommended_at'=>'2026-11-01 03:00:00','matchup_text'=>'Synthetic Away@Home']));
        foreach (['ai','fallback'] as $source) {
            \App\Services\Ppb\Line\LineAudit::event(700, 'line.gpt_score', ['assignment_id'=>8,'source'=>$source,'hash'=>'synthetic-hash']);
        }
        $this->get(self::HOST.'/admin/games/700')->assertOk()->assertSee('指派 #8')
            ->assertSee('AI 評分成功')->assertSee('評分失敗，已採用預設分數，可補評')->assertDontSee('synthetic-hash');
    }

    #[DataProvider('deletablePublicationStates')]
    public function test_d20_submitted_and_published_games_allow_deletion_from_list_only(string $status):void
    {
        $this->cancellationReadFixtureSchema();$this->actor(['schedules.view','schedules.manage']);
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        PpbGame::unguarded(fn()=>PpbGame::create(['id'=>700,'month_key'=>'2026-11','game_type'=>1,'game_number'=>1,'active_number'=>1,'status'=>'scheduled','recommended_at'=>'2026-11-01 03:00:00','matchup_text'=>'Synthetic Away@Home']));
        DB::table('ppb_submissions')->insert(['id'=>700,'game_id'=>700,'kind'=>'pick','status'=>$status,'analysis_text'=>'Synthetic manuscript']);
        if($status==='published')DB::table('ppb_publications')->insert(['game_id'=>700,'status'=>'published','verified_at'=>now()]);
        $this->get(self::HOST.'/admin/games')->assertOk()
            ->assertSee('action="'.self::HOST.'/admin/games/700"',false)->assertSee('刪除賽事')
            ->assertSee('此賽事及其全部稿件')->assertSee('同月同類型規則補位')->assertSee('不刪除官網 Expert 文章');
        DB::enableQueryLog();
        $this->get(self::HOST.'/admin/games/700')->assertOk()
            ->assertSee('返回列表')->assertSee(route('ppb.games.index', ['month'=>'2026-11', 'type'=>1]))
            ->assertSee('編號與 WP 上傳狀態')->assertSee('分析師指派')->assertSee('異動紀錄')
            ->assertDontSee('賽事管理')->assertDontSee('編輯／補齊分析師')->assertDontSee('/admin/games/700/edit')
            ->assertDontSee('刪除賽事')->assertDontSee('action="'.self::HOST.'/admin/games/700"',false)
            ->assertDontSee('舊版稿件與 WordPress 對帳')->assertDontSee('WP 系統尚未接入本階段');
        $sql = implode("\n", array_column(DB::getQueryLog(), 'query'));
        DB::disableQueryLog();
        self::assertStringNotContainsString('ppb_legacy_pick_contents', $sql);
        self::assertStringNotContainsString('ppb_legacy_wp_articles', $sql);
        $this->deleteJson(self::HOST.'/admin/games/700',['revision_token'=>\App\Services\Ppb\ScheduleVersion::game(PpbGame::findOrFail(700))])->assertRedirect();
        self::assertFalse(DB::table('ppb_games')->where('id',700)->exists());self::assertFalse(DB::table('ppb_submissions')->where('game_id',700)->exists());self::assertFalse(DB::table('ppb_publications')->where('game_id',700)->exists());
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_d20_foreign_waiver_hides_delete_in_both_views_without_writing_on_get():void
    {
        $this->cancellationReadFixtureSchema();$this->actor(['schedules.view','schedules.manage']);
        PpbGame::unguarded(fn()=>PpbGame::create(['id'=>700,'month_key'=>'2026-11','game_type'=>1,'game_number'=>1,'active_number'=>1,'status'=>'scheduled','recommended_at'=>'2026-11-01 03:00:00','matchup_text'=>'Synthetic Away@Home']));
        DB::table('ppb_submissions')->insert(['id'=>700,'game_id'=>700,'kind'=>'pick','status'=>'submitted']);
        DB::table('ppb_evaluation_attendance')->insert(['game_id'=>701,'subject_type'=>'v2','subject_id'=>1,'waived_submission_id'=>700]);
        $before=DB::table('ppb_schedule_events')->count();
        $this->get(self::HOST.'/admin/games')->assertOk()->assertDontSee('action="'.self::HOST.'/admin/games/700"',false)->assertSee('稿件有評鑑豁免參照');
        $this->get(self::HOST.'/admin/games/700')->assertOk()->assertDontSee('刪除賽事')->assertDontSee('稿件有評鑑豁免參照');
        self::assertSame($before,DB::table('ppb_schedule_events')->count());self::assertSame(0,DB::table('ppb_schedule_scopes')->count());
        $this->deleteJson(self::HOST.'/admin/games/700',['revision_token'=>\App\Services\Ppb\ScheduleVersion::game(PpbGame::findOrFail(700))])->assertUnprocessable();
        self::assertTrue(DB::table('ppb_submissions')->where('id',700)->exists());
    }

    public function test_legacy_public_analyst_entries_keep_query_and_only_list_public_names(): void
    {
        foreach (['Analyst' => '/analysts/list', 'AnalystPerformance' => '/analysts/performance'] as $controller => $target) {
            foreach (["/eveonline_{$controller}_index.html?", "/Admin/$controller/index?", "/Admin/$controller/index.html?",
                      "/index.php?s=/Admin/$controller/index&", "/index.php?s=/$controller/index&"] as $entry) {
                $this->get(self::HOST.$entry.'month=2026-11&p=2')->assertStatus(302)
                    ->assertRedirect(self::HOST.$target.'?month=2026-11&p=2');
            }
        }
        Schema::table('ppb_analysts', fn ($table) => $table->integer('sort_id')->nullable());
        DB::table('ppb_analysts')->insert(['name'=>'Internal', 'display_name'=>'Public Name', 'line_name'=>'Secret LINE']);
        DB::table('ppb_analysts')->insert(['name'=>'Disabled', 'status'=>'inactive']);
        $this->get(self::HOST.'/analysts/list')->assertOk()->assertSee('Public Name')
            ->assertDontSee('Internal')->assertDontSee('Secret LINE')->assertDontSee('Disabled');
        $this->mock(\App\Services\Ppb\PublicPages\AnalystResults::class)->shouldReceive('page')
            ->with('2026-11')->twice()->andReturn(['selected'=>'2026-11']);
        $this->get(self::HOST.'/analysts/performance?month=2026-11')->assertOk()->assertSee('data-selected-month="2026-11"', false);
        $this->actor(['schedules.view']);
        $this->get(self::HOST.'/admin/performance/page?month=2026-11')->assertOk()->assertSee('data-selected-month="2026-11"', false);
    }

    public function test_ranking_bookmark_and_frame_use_schedule_permission_and_only_valid_months(): void
    {
        $this->actor(['evaluations.view']);
        $this->get(self::HOST.'/Admin/AnalystPerformance/index')->assertForbidden();
        $this->get(self::HOST.'/admin/performance')->assertForbidden();
        $this->actor(['schedules.view']);
        $this->get(self::HOST.'/Admin/AnalystPerformance/index?month=2026-11')->assertRedirect(self::HOST.'/admin/performance?month=2026-11');
        foreach (['2026-11', '2026-13', '2026-00', '2026-1', 'bad'] as $month) {
            $suffix = $month === '2026-11' ? '?month='.$month : '';
            $this->get(self::HOST.'/admin/performance?month='.$month.'&extra=1')->assertOk()
                ->assertSee('src="'.self::HOST.'/admin/performance/page'.$suffix.'"', false);
        }
    }

    public function test_ranking_admin_highlights_only_the_schedule_link_and_retains_the_ranking_iframe():void
    {
        $this->actor(['schedules.view']);$before=DB::table('ppb_schedule_events')->count();
        $page=$this->get(self::HOST.'/admin/performance')->assertOk()->assertSee('admin-sidebar')->assertSee('favicon.ico')->assertDontSee('analyst-performance.js');
        $dom=new \DOMDocument;@$dom->loadHTML($page->getContent());$x=new \DOMXPath($dom);
        foreach (['operations' => '/admin/performance', 'analyst-pages' => '/analysts/performance'] as $group => $path) {
            $links = $x->query('//aside//*[@data-admin-menu-group="'.$group.'"]//a[normalize-space(.)="戰績排行榜"]');
            self::assertSame(1, $links->length);
            $link = $links->item(0);
            self::assertSame(self::HOST.$path, $link->getAttribute('href'));
            self::assertSame($group === 'operations', in_array('active', explode(' ', $link->getAttribute('class')), true));
            self::assertNotSame('_blank', $link->getAttribute('target'));
        }
        self::assertSame(0,$x->query('//main//h1')->length,'No extra content heading; keep the existing topbar unchanged.');
        self::assertSame(1,$x->query('//div[contains(@class,"ppb-ranking-shell") and contains(@class,"admin-card")]/iframe[@id="ppbRankingFrame"]')->length);
        $page->assertDontSee('min-height:600px',false)->assertDontSee('100vh - 140px',false)->assertSee('overflow:hidden',false)->assertSee('height:100dvh',false);
        $frame=$x->query('//iframe[@id="ppbRankingFrame"]');self::assertSame(1,$frame->length);self::assertSame(self::HOST.'/admin/performance/page',$frame->item(0)->getAttribute('src'));
        self::assertSame($before,DB::table('ppb_schedule_events')->count());
        $this->actor([]);$this->get(self::HOST.'/admin/performance')->assertForbidden();
    }

    public function test_admin_iframe_and_guest_public_page_use_identical_table_html_and_json_data():void
    {
        $stats=['rate'=>50,'wins'=>1,'losses'=>1];$empty=['rate'=>null,'wins'=>null,'losses'=>null];
        $payload=['months'=>collect(['2026-11']),'selected'=>'2026-11','analysts'=>[['id'=>'5','name'=>'Synthetic','sort'=>1,'month'=>$stats,'recent'=>$empty,'bonus'=>$empty]]];
        $service=\Mockery::mock(\App\Services\Ppb\PublicPages\AnalystResults::class);$service->shouldReceive('page')->with(null)->andReturn($payload);$service->shouldReceive('page')->with('2026-11')->andReturn($payload);$this->app->instance(\App\Services\Ppb\PublicPages\AnalystResults::class,$service);
        $this->actor(['schedules.view']);$wrapper=$this->get(self::HOST.'/admin/performance')->assertOk();
        $dom=new \DOMDocument;@$dom->loadHTML($wrapper->getContent());$x=new \DOMXPath($dom);$src=$x->query('//iframe')->item(0)->getAttribute('src');
        $inside=$this->get($src)->assertOk()->assertDontSee('admin-sidebar')->assertSee('data-analysts-url="'.self::HOST.'/analysts/performance/data"',false);
        $insideData=$this->getJson(self::HOST.'/analysts/performance/data?month=2026-11')->assertOk()->json();
        $this->app['auth']->forgetGuards();$this->assertGuest('ppb');
        $public=$this->get(self::HOST.'/analysts/performance')->assertOk()->assertDontSee('admin-sidebar');self::assertSame($inside->getContent(),$public->getContent());
        $publicData=$this->getJson(self::HOST.'/analysts/performance/data?month=2026-11')->assertOk()->json();self::assertSame($insideData,$publicData);
        self::assertSame(50,$publicData['data'][0]['month_rate']);self::assertNull($publicData['data'][0]['recent10_rate']);
    }

    public function test_three_rating_shells_keep_sidebar_and_embed_authenticated_inner_pages_with_month():void
    {
        $this->actor(['evaluations.view']);
        foreach(['index','salary','change'] as $page){
            $outer=$this->get(self::HOST.'/admin/rating/'.$page.'?month=2025-06')->assertOk()->assertSee('admin-sidebar');
            $dom=new \DOMDocument;@$dom->loadHTML($outer->getContent());$x=new \DOMXPath($dom);self::assertSame(0,$x->query('//main//h1')->length);
            self::assertSame(self::HOST.'/admin/rating/'.$page.'/page?month=2025-06',$x->query('//iframe')->item(0)->getAttribute('src'));
            $inner=$this->get(self::HOST.'/admin/rating/'.$page.'/page?month=2025-06')->assertOk()->assertDontSee('admin-sidebar')->assertDontSee('rebuildMonthlyRating');
            $this->actor([]);$this->get(self::HOST.'/admin/rating/'.$page.'/page')->assertForbidden();$this->actor(['evaluations.view']);
        }
        $this->app['auth']->forgetGuards();foreach(['index','salary','change'] as $page)$this->get(self::HOST.'/admin/rating/'.$page.'/page')->assertRedirect();
    }
    public function test_rating_details_read_same_single_subject_report_and_equal_summary_cells():void
    {
        $this->actor(['evaluations.view']);$this->seedReport();

        $summary=$this->getJson(self::HOST.'/admin/rating/summary/legacy/4?month=2026-11')->assertOk()->json('salary');
        $subject=$this->app->make(\App\Services\Ppb\Evaluation\EvaluationSubjects::class)->get('legacy',4);
        $raw=$this->app->make(\App\Services\Ppb\Evaluation\EvaluationService::class)->load($subject,'2026-11',true);self::assertSame($summary,$raw['current']['salary']);
        foreach(['short','long','video','absence'] as $kind){
            $this->app->make(\App\Services\Ppb\RatingPayDetails::class)->build($raw,$kind,'2026-11',$subject['label']);
            $before=DB::table('ppb_evaluation_events')->count();$r=$this->getJson(self::HOST.'/admin/rating/details/'.$kind.'?analyst_id=legacy:4&month=2026-11')->assertOk()->assertJsonPath('code',1);$payload=$r->json();
            $expected=$kind==='absence'?$summary['late']+$summary['absent']:$summary[$kind];self::assertSame($expected,$payload['totalPay']);
            self::assertSame($expected,array_sum(array_column($payload['rows'],$kind==='absence'?'deductAmount':'pay')));self::assertStringContainsString('no-store',$r->headers->get('Cache-Control'));self::assertSame($before,DB::table('ppb_evaluation_events')->count());
        }
        $subject=$this->app->make(\App\Services\Ppb\Evaluation\EvaluationSubjects::class)->get('legacy',4);$service=$this->app->make(\App\Services\Ppb\Evaluation\EvaluationService::class);$plain=$service->load($subject,'2026-11');$detailed=$service->load($subject,'2026-11',true);unset($detailed['_pay_details']);self::assertSame($plain,$detailed,'Default evaluation output and hashes cannot change.');
    }
    public function test_rating_detail_errors_and_original_permission_are_exact_and_readonly():void
    {
        $this->actor(['evaluations.view']);
        foreach(['short','long','video','absence'] as $kind){
            $url=self::HOST.'/admin/rating/details/'.$kind;
            $this->getJson($url)->assertExactJson(['code'=>0,'msg'=>'缺少分析師 ID']);
            $this->getJson($url.'?analyst_id=v2:999&month=no')->assertExactJson(['code'=>0,'msg'=>'月份格式錯誤']);
            $this->getJson($url.'?analyst_id=v2:999&month=2026-11')->assertExactJson(['code'=>0,'msg'=>'找不到分析師']);
            $this->actor([]);$this->getJson($url)->assertForbidden();$this->actor(['evaluations.view']);
        }
    }
    public function test_short_detail_exact_old_pay_matrix_bonus_and_missing_grade_default_a():void
    {
        $builder=$this->app->make(\App\Services\Ppb\RatingPayDetails::class);
        foreach([[0,1,20,15],[1,1,25,25],[2,1,50,50],[3,1,60,60],[0,2,25,10],[1,2,30,20],[2,2,70,30],[3,2,70,50],[null,2,70,30]] as [$grade,$market,$base,$bonus])foreach([0,1] as $isBonus)foreach([1,2] as $result){
            $expected=($isBonus?0:$base)+($result===1?$bonus:0);$pick=['_schedule_key'=>'v2:987','_game_code'=>'G31','recommended_time'=>'2026-11-01 11:00:00','is_bonus'=>$isBonus,'is_win'=>$result];
            $report=['month'=>'2026-11','current'=>['level'=>$grade,'selected'=>['salary_short'=>[$pick]],'salary'=>['short'=>$expected]],'_pay_details'=>['schedules'=>['v2:987'=>['market_type'=>$market]]]];
            $out=$builder->build($report,'short','2026-11','Synthetic');self::assertSame($expected,$out['totalPay']);self::assertSame($isBonus?0:$base,$out['rows'][0]['basePay']);self::assertSame($result===1?$bonus:0,$out['rows'][0]['targetPay']);self::assertSame('G31'.($isBonus?' BONUS':''),$out['rows'][0]['gameNo']);
        }
    }
    public function test_absence_first_then_later_deductions_and_video_cancelled_rows_and_unknown_fields():void
    {
        $builder=$this->app->make(\App\Services\Ppb\RatingPayDetails::class);$records=[];
        foreach([1,2,0] as $i=>$status)$records[]=['gid'=>987,'source'=>'v2_correction','_detail_schedule_key'=>'v2:987','attendance_status'=>$status,'recommended_time'=>'2026-11-0'.($i+1).' 11:00:00'];
        $report=['month'=>'2026-11','current'=>['salary'=>['late'=>-50,'absent'=>-300,'video'=>800]],'_pay_details'=>['attendance'=>$records,'schedules'=>[],'videos'=>[['scheduled_at'=>'2026-11-01 03:00:00','week_no'=>1,'cancelled'=>false],['scheduled_at'=>'2026-11-02 03:00:00','week_no'=>2,'cancelled'=>true]]]];
        $out=$builder->build($report,'absence','2026-11','Synthetic');self::assertSame([-50,-100,-200],array_column($out['rows'],'deductAmount'));self::assertSame(-350,$out['totalPay']);
        $video=$builder->build($report,'video','2026-11','Synthetic');self::assertCount(2,$video['rows']);self::assertSame(['date'=>'11/01','week'=>'第一周','pay'=>400],$video['rows'][0]);
        $report['_pay_details']['videos']=[];$report['current']['salary']['video']=400;$unknown=$builder->build($report,'video','2026-11','Synthetic');self::assertSame(['date'=>'—','week'=>'—','pay'=>400],$unknown['rows'][0]);
    }

    public function test_v2_video_same_guest_in_multiple_slots_counts_once_and_cancelled_video_is_counted_by_owner_decision():void
    {
        PpbAnalyst::unguarded(fn()=>PpbAnalyst::create(['id'=>7,'name'=>'Synthetic','user_type'=>0,'status'=>'active']));$this->actor(['evaluations.view']);
        DB::table('ppb_evaluation_videos')->insert([['scheduled_at'=>'2026-11-03 03:00:00','guest_1'=>'v2:7','guest_2'=>'v2:7','cancelled'=>false,'week_no'=>1],['scheduled_at'=>'2026-11-04 03:00:00','guest_1'=>'v2:7','guest_2'=>null,'cancelled'=>true,'week_no'=>2]]);
        $summary=$this->getJson(self::HOST.'/admin/rating/summary/v2/7?month=2026-11')->assertOk()->assertJsonPath('salary.video',800);
        $this->getJson(self::HOST.'/admin/rating/details/video?analyst_id=v2:7&month=2026-11')->assertOk()->assertJsonPath('code',1)->assertJsonPath('totalPay',800)->assertJsonCount(2,'rows')->assertJsonPath('rows.0.date','11/03')->assertJsonPath('rows.0.week','第一周');
        $subject=$this->app->make(\App\Services\Ppb\Evaluation\EvaluationSubjects::class)->get('v2',7);$service=$this->app->make(\App\Services\Ppb\Evaluation\EvaluationService::class);$plain=$service->loadLocal($subject,'2026-11');$extra=$service->loadLocal($subject,'2026-11',null,true);unset($extra['_pay_details']);self::assertSame($plain,$extra);
    }

    public function test_rating_detail_rate_limit_is_enforced():void
    {
        $this->actor(['evaluations.view']);
        $url=self::HOST.'/admin/rating/details/short';
        for($i=0;$i<30;$i++)$this->getJson($url)->assertOk();
        $this->getJson($url)->assertStatus(429);
    }

    public function test_legacy_stored_game_code_beats_current_schedule_and_absence_stays_numeric_without_writes():void
    {
        (require database_path('migrations/2026_12_14_000026_add_legacy_pick_game_code.php'))->up();
        DB::table('ppb_games')->insert([['id'=>111,'game_type'=>1,'game_number'=>2,'matchup_text'=>'Wrong game','notes'=>'{"legacy_source_schedule_id":999}'],['id'=>999,'game_type'=>1,'game_number'=>3,'matchup_text'=>'Correct game','notes'=>'{"legacy_source_schedule_id":111}']]);
        DB::table('ppb_legacy_pick_contents')->insert(['source_pick_id'=>77,'legacy_analyst_id'=>4,'legacy_pick_game_code'=>'G123','recommend_pick'=>'Synthetic original']);
        $p=array_fill_keys(LegacyScheduleCalculator::RATING_FIELDS,0)+['_source_type'=>'legacy','_source_id'=>77,'_schedule_key'=>'legacy:111','_game_code'=>'G3','_is_substitution'=>false,'recommended_time'=>'2026-11-01 11:00:00','is_long'=>0,'is_bonus'=>0,'is_win'=>1];
        $report=['month'=>'2026-11','current'=>['selected'=>['records'=>[$p],'absences'=>[],'salary_short'=>[$p]],'level'=>2,'salary'=>['short'=>100,'late'=>-50,'absent'=>0]],'_pay_details'=>['schedules'=>['legacy:111'=>['market_type'=>1,'game_id'=>3,'_display_code'=>'G3']],'attendance'=>[['attendance_status'=>1,'recommended_time'=>'2026-11-01 11:00:00','_detail_schedule_key'=>'legacy:111']]]];
        $writes=0;DB::listen(function($query)use(&$writes){if(preg_match('/^(insert|update|delete|replace) /i',$query->sql))$writes++;});
        $records=app(\App\Services\Ppb\Evaluation\LegacyEvaluationPage::class)->records($report);self::assertSame('G123',$records[0]['game_id']);self::assertSame('Correct game',$records[0]['matchup']);self::assertSame('Synthetic original',$records[0]['recommend_pick']);self::assertSame('11/01(日)',$records[0]['date']);self::assertFalse($records[0]['game_code_unverified']);
        $details=app(\App\Services\Ppb\RatingPayDetails::class);self::assertSame('G123',$details->build($report,'short','2026-11','Synthetic')['rows'][0]['gameNo']);self::assertSame('3',$details->build($report,'absence','2026-11','Synthetic')['rows'][0]['gameNo']);self::assertSame(0,$writes);
        DB::table('ppb_legacy_pick_contents')->where('source_pick_id',77)->update(['legacy_pick_game_code'=>null]);$fallback=app(\App\Services\Ppb\Evaluation\LegacyEvaluationPage::class)->records($report);self::assertSame('G3',$fallback[0]['game_id']);self::assertTrue($fallback[0]['game_code_unverified']);
    }

    public function test_pay_details_batch_schedule_lookup_is_bounded_and_resets_between_builds():void
    {
        DB::table('ppb_games')->insert([['id'=>9,'game_type'=>2,'game_number'=>7,'matchup_text'=>'Legacy mapped game','notes'=>'{"legacy_source_schedule_id":101}'],['id'=>20,'game_type'=>1,'game_number'=>3,'matchup_text'=>'Native game','notes'=>'not JSON']]);
        $legacy=['_schedule_key'=>'legacy:101','recommended_time'=>'2026-11-01 11:00:00'];$native=['_schedule_key'=>'v2:20','recommended_time'=>'2026-11-02 11:00:00'];
        $report=['month'=>'2026-11','current'=>['selected'=>['salary_long'=>[$legacy,$legacy,$native,$native]],'salary'=>['long'=>1600]],'_pay_details'=>[]];$queries=[];
        DB::listen(function($q)use(&$queries){if(str_contains($q->sql,'from "ppb_games"'))$queries[]=$q->sql;});
        $builder=app(\App\Services\Ppb\RatingPayDetails::class);$result=$builder->build($report,'long','2026-11','Synthetic');
        self::assertCount(2,$queries,'One native batch and one legacy batch, regardless of repeated rows.');self::assertSame(['E7','E7','G3','G3'],array_column($result['rows'],'gameNo'));self::assertSame(['Legacy mapped game','Legacy mapped game','Native game','Native game'],array_column($result['rows'],'matchup'));
        $queries=[];$report['current']['selected']['salary_long']=[['_schedule_key'=>'legacy:999','recommended_time'=>'2026-11-01 11:00:00']];$report['current']['salary']['long']=400;
        $next=$builder->build($report,'long','2026-11','Synthetic');self::assertCount(1,$queries);self::assertSame('—',$next['rows'][0]['matchup']);self::assertSame('—',$next['rows'][0]['gameNo']);
    }
    public function test_long_records_span_selected_month_to_today_with_legacy_and_native_and_old_merge_order():void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-12 10:00:00','Asia/Taipei'));
        Schema::create('ppb_legacy_analyst_links',function(Blueprint $t){$t->integer('legacy_analyst_id');$t->integer('analyst_id');});
        DB::table('ppb_legacy_analyst_links')->insert(['legacy_analyst_id'=>4,'analyst_id'=>7]);
        $times=[1=>'2026-11-05 11:00:00',2=>'2026-12-10 11:00:00',3=>'2026-12-12 23:59:59',4=>'2026-12-13 00:00:00',5=>'2026-12-13 00:00:00',6=>'2026-12-11 11:00:00'];
        foreach($times as $id=>$time)DB::table('ppb_games')->insert(['id'=>$id,'recommended_at'=>CarbonImmutable::parse($time,'Asia/Taipei')->utc()->toDateTimeString(),'game_type'=>1,'game_number'=>$id,'matchup_text'=>'Synthetic '.$id,'notes'=>json_encode(['legacy_source_schedule_id'=>$id===1?'001001':1000+$id])]);
        foreach([101=>1,102=>3,103=>4] as $id=>$game)DB::table('ppb_legacy_pick_contents')->insert(['source_pick_id'=>$id,'game_id'=>$game,'legacy_analyst_id'=>4,'kind'=>'long','recommend_pick'=>'/synthetic/'.$id,'legacy_is_win'=>null,'legacy_is_substitute'=>0]);
        foreach([201=>[2,7],202=>[5,7],203=>[6,8]] as $id=>[$game,$analyst]){
            DB::table('ppb_assignments')->insert(['id'=>$id,'game_id'=>$game,'kind'=>'long','current_analyst_id'=>$analyst,'original_analyst_id'=>$analyst]);
            DB::table('ppb_submissions')->insert(['id'=>$id,'game_id'=>$game,'assignment_id'=>$id,'kind'=>'long','submitted_analyst_id'=>$analyst,'status'=>'submitted','submitted_at'=>'2026-11-01 00:00:00','recommend_pick'=>'/synthetic/'.$id]);
        }
        $base=array_fill_keys(LegacyScheduleCalculator::RATING_FIELDS,0)+['_source_type'=>'legacy','_source_id'=>1,'_schedule_key'=>'legacy:1001','_game_code'=>'G1','_is_substitution'=>false,'recommended_time'=>$times[1],'is_long'=>0,'is_bonus'=>0,'is_win'=>1];
        $long=array_replace($base,['_source_id'=>101,'is_long'=>1,'score_delivery_time'=>60]);$absent=array_replace($base,['_source_id'=>2]);
        $report=['month'=>'2026-11','subject'=>['type'=>'legacy','id'=>4,'native_id'=>7],'current'=>['selected'=>['records'=>[$long,$base],'absences'=>[$absent]]]];
        $writes=0;DB::listen(function($q)use(&$writes){if(preg_match('/^(insert|update|delete|replace) /i',$q->sql))$writes++;});
        $extra=app(\App\Services\Ppb\Evaluation\LegacyEvaluationLongRows::class)->read($report);
        self::assertSame([101,102,201],collect($extra)->pluck('_source_id')->sort()->values()->all());
        $queries=[];DB::listen(function($q)use(&$queries){if(str_starts_with($q->sql,'select'))$queries[]=$q->sql;});
        $rows=app(\App\Services\Ppb\Evaluation\LegacyEvaluationPage::class)->records($report,$extra);
        self::assertSame(['legacy:1','legacy:101','legacy:2','v2:201','legacy:102'],array_column($rows,'id'));
        self::assertSame(60.0,$rows[1]['total_score']);self::assertSame('Synthetic 1',$rows[0]['matchup'],'Numeric-cast legacy mapping must match a leading-zero string ID.');
        self::assertCount(4,$queries,'Two schedule batches plus two content batches, not one query per row.');
        self::assertSame('/synthetic/201',$rows[3]['recommend_pick']);self::assertSame('/synthetic/102',$rows[4]['recommend_pick']);self::assertSame(0,$writes);
    }
    public function test_unknown_attendance_number_is_old_empty_string():void
    {
        $report=['current'=>['salary'=>['late'=>-50,'absent'=>0]],'_pay_details'=>['attendance'=>[['recommended_time'=>'2026-11-01 11:00:00','attendance_status'=>1]],'schedules'=>[]]];
        self::assertSame('',app(\App\Services\Ppb\RatingPayDetails::class)->build($report,'absence','2026-11','Synthetic')['rows'][0]['gameNo']);
    }

    public function test_private_stats_require_owner_or_evaluation_permission(): void
    {
        $this->seedReport();
        $page = self::HOST.'/eveonline_AdminSchedule_analyststatsLiff.html?id=';
        $months = self::HOST.'/eveonline_AdminSchedule_getAnalystAvailableMonths.html?analyst_id=';
        foreach ([false, true] as $staff) {
            if ($staff) $this->actor(['schedules.view']);
            $this->get($page.'4')->assertForbidden()->assertDontSee('評鑑總分');
            $this->get($months.'4')->assertForbidden()->assertJsonStructure(['message'])->assertDontSee('2026-11');
        }
        auth('ppb')->forgetUser();
        config(['ppb_line'=>['enabled'=>true,'mode'=>'test','provider_id'=>'100','channel_id'=>'101','channel_secret'=>'synthetic',
            'production_provider_id'=>'200','production_channel_id'=>'201','test_analyst_ids'=>[404]]]);
        DB::statement('CREATE TABLE ppb_line_bindings (provider_id TEXT, channel_id TEXT, user_hash TEXT, analyst_id INTEGER)');
        DB::table('ppb_line_bindings')->insert(['provider_id'=>'100','channel_id'=>'101','user_hash'=>'synthetic','analyst_id'=>404]);
        $this->withSession(['ppb_line_identity'=>['analyst_id'=>404,'user_hash'=>'synthetic','expires'=>time()+300,
            'context'=>app(\App\Services\Ppb\Line\LinePolicy::class)->context()]]);
        $this->get($page.'4')->assertOk()->assertSee('評鑑總分');
        $this->getJson($months.'4')->assertOk()->assertJsonPath('code',1);
        $this->get($page.'404')->assertForbidden();
        $this->get($page.'4&analyst_id=7')->assertForbidden();
        $this->getJson($months.'7')->assertForbidden()->assertJsonStructure(['message']);
        DB::table('ppb_line_bindings')->delete();
        $this->get($page.'4')->assertForbidden();
        $this->getJson($months.'4')->assertForbidden()->assertJsonStructure(['message']);
    }

    public function test_batch3a_public_legacy_mobile_document_months_and_get_never_write():void {
        $this->actor(['evaluations.view']);
        $this->seedReport();$writes=[];DB::listen(function($q)use(&$writes){if(preg_match('/^(insert|update|delete)/i',$q->sql))$writes[]=$q->sql;});
        $url=self::HOST.'/eveonline_AdminSchedule_analyststatsLiff.html';
        $this->get($url.'?id=4')->assertOk()->assertSee('個人戰績')->assertSee('評鑑總分')->assertSee('賽事成績紀錄')->assertDontSee('admin-sidebar')->assertDontSee('favicon.ico')->assertHeader('X-Robots-Tag','noindex');
        $this->get($url)->assertStatus(400)->assertSee('缺少分析師ID');$this->get($url.'?id=999')->assertNotFound()->assertSee('找不到該分析師');
        $this->getJson(self::HOST.'/eveonline_AdminSchedule_getAnalystAvailableMonths.html?analyst_id=4')->assertOk()->assertJsonPath('code',1)->assertJsonPath('data.0.value','2026-11');self::assertSame([],$writes);
    }
    public function test_batch3a_public_ids_reserve_all_legacy_ids_allocate_once_and_fail_closed_on_collision():void {
        $this->actor(['evaluations.view']);
        $this->seedReport();(require database_path('migrations/2026_12_15_000028_create_ppb_public_analyst_ids.php'))->up();
        DB::table('ppb_analysts')->insert(['id'=>9,'name'=>'Native','status'=>'active','user_type'=>0]);
        $ids=app(\App\Services\Ppb\Evaluation\PublicAnalystIdentity::class);
        $this->artisan('ppb:allocate-public-analyst-ids')->assertSuccessful();self::assertSame(0,DB::table('ppb_public_analyst_ids')->count());
        $profiles=[['id'=>4],['id'=>7]];self::assertSame(1,$ids->allocate($profiles)['allocated']);self::assertSame(0,$ids->allocate($profiles)['allocated']);
        $id=$ids->id(['type'=>'v2','id'=>9]);self::assertGreaterThan(7,$id);self::assertSame(9,$ids->resolve($id)['id']);self::assertSame('v2',$ids->resolve($id)['type']);
        $this->get(self::HOST.'/eveonline_AdminSchedule_analyststatsLiff.html?id='.$id)->assertOk()->assertSee('Native')->assertSee('個人戰績');
        DB::table('ppb_public_analyst_ids')->where('public_id',4)->delete();DB::table('ppb_public_analyst_ids')->where('subject_type','v2')->update(['public_id'=>4]);self::assertNull($ids->resolve(4));self::assertTrue($ids->hasConflict());
        $this->get(self::HOST.'/eveonline_AdminSchedule_analyststatsLiff.html?id=4')->assertNotFound()->assertSee('找不到分析師')->assertDontSee('找不到該分析師');
    }
    public function test_batch3a_current_rating_v2_wins_equal_month_and_future_rows_do_not_apply():void {
        $current=app(\App\Services\Ppb\Evaluation\CurrentRating::class);$s=['type'=>'legacy','id'=>4,'rating_level'=>1];
        $old=[['rating_month'=>'2026-10','rating_level'=>2],['rating_month'=>'2026-11','rating_level'=>3]];
        self::assertSame(3,$current->resolve($s,$old));
        DB::table('ppb_evaluations')->insert(['subject_type'=>'legacy','subject_id'=>4,'month'=>'2026-10','next_rating_level'=>0]);
        self::assertSame(0,$current->resolve($s,$old));
        DB::table('ppb_evaluations')->insert(['subject_type'=>'legacy','subject_id'=>4,'month'=>'2026-11','next_rating_level'=>2]);self::assertSame(0,$current->resolve($s,$old));
    }
    public function test_batch3a_attendance_shell_and_empty_month_and_requested_out_of_range_page():void {
        $this->actor(['schedules.view']);$this->get(self::HOST.'/admin/schedule/attendance')->assertOk()->assertSee('admin-sidebar')->assertSee('/admin/schedule/attendance/page')->assertDontSee('本月無出缺勤紀錄');
        $this->get(self::ATTENDANCE.'?p=99')->assertOk()->assertSee('2026-11')->assertSee('第 99 頁')->assertSee('共 0 個月')->assertSee('本月無出缺勤紀錄')->assertDontSee('admin-sidebar')->assertDontSee('notice');
    }
    public function test_batch3a_late_delete_physically_removes_row_without_new_waiver():void {
        $this->actor(['evaluations.view','evaluations.manage']);DB::table('ppb_analysts')->insert(['id'=>9,'name'=>'Native']);DB::table('ppb_games')->insert(['id'=>7,'game_type'=>1,'game_number'=>1,'recommended_at'=>'2026-11-01 03:00:00']);
        DB::table('ppb_evaluation_attendance')->insert(['subject_type'=>'v2','subject_id'=>9,'game_id'=>7,'attendance_status'=>1]);
        $this->postJson(self::ATTENDANCE_DELETE,['source'=>'v2','subject_type'=>'v2','subject_id'=>9,'game_id'=>7,'request_id'=>(string)Str::uuid()])->assertOk()->assertJsonPath('status',1);
        $this->assertDatabaseCount('ppb_evaluation_attendance',0);$this->assertDatabaseCount('ppb_attendance_waivers',0);
    }

    public function test_batch3a_public_ranking_session_links_use_server_typed_identity_not_colliding_numeric_ids():void {
        $this->seedReport();
        Schema::create('ppb_substitutions',fn(Blueprint $t)=>$t->integer('assignment_id'));Schema::create('ppb_line_manuscript_states',function(Blueprint $t){$t->integer('assignment_id');$t->integer('source_analyst_id')->nullable();$t->integer('legacy_source_pick_id')->nullable();$t->boolean('open_substitute');});Schema::table('ppb_legacy_pick_contents',fn(Blueprint $t)=>$t->dateTime('legacy_recommended_time')->nullable());
        app(\App\Services\Ppb\PublicPages\AnalystResults::class)->page(null);
        $url=self::HOST.'/analysts/performance/data';
        $guest=$this->getJson($url)->assertOk();self::assertArrayNotHasKey('stats_url',$guest->json('data.0'));
        $this->actor(['schedules.view','evaluations.view']);
        // Exercise session retrieval on the iframe/public route, not only an actingAs cached guard.
        $guard=auth('ppb');$account=$guard->user();$provider=Mockery::mock(\Illuminate\Contracts\Auth\UserProvider::class);$provider->shouldReceive('retrieveById')->once()->with(71)->andReturn($account);$guard->setProvider($provider);$guard->forgetUser();$this->withSession([$guard->getName()=>71]);
        $this->get(self::HOST.'/admin/performance/page')->assertOk()->assertSee('data-stats-links="1"',false)->assertDontSee('admin-sidebar');
        $this->getJson($url)->assertOk()->assertJsonPath('data.0.stats_url',self::HOST.'/admin/evaluations/legacy/4');
        $this->actor(['schedules.view']);self::assertArrayNotHasKey('stats_url',$this->getJson($url)->assertOk()->json('data.0'));
    }
    public function test_batch3a_monthly_rebuild_uses_rating_scores_existing_writer_and_owner_month_boundary():void {
        $this->seedReport();$this->actor(['evaluations.view','evaluations.manage']);
        (require database_path('migrations/2026_12_29_000045_create_ppb_rating_month_completions.php'))->up();
        $writer=Mockery::mock(\App\Services\Ppb\Evaluation\EvaluationWriter::class);$writer->shouldReceive('save')->twice()->withArgs(fn($s,$m,$op,$payload,$uuid,$revision,$hash,$actor)=>$s['type']==='legacy'&&$s['id']===4&&$m==='2026-10'&&$op==='rebuild'&&$payload===[]&&Str::isUuid($uuid)&&$actor===71)->andReturn(['revision'=>1]);$this->app->instance(\App\Services\Ppb\Evaluation\EvaluationWriter::class,$writer);
        foreach([1,2] as $_)$this->postJson(self::HOST.'/admin/rating/rebuild-monthly')->assertOk()->assertJsonPath('code',1)->assertJsonPath('data.rating_month','2026-11')->assertJsonPath('data.success',1)->assertJsonPath('data.fail',0);
        $this->assertDatabaseCount('ppb_rating_month_completions',1);
        $this->assertDatabaseHas('ppb_rating_month_completions',['rating_month'=>'2026-11','actor_id'=>71]);
        $this->postJson(self::HOST.'/admin/rating/rebuild-monthly',['month'=>'bad'])->assertOk()->assertJsonPath('msg','月份格式錯誤，格式必須是 YYYY-MM');
        $this->actor(['evaluations.view']);$this->postJson(self::HOST.'/admin/rating/rebuild-monthly')->assertForbidden();$this->get(self::HOST.'/admin/rating/rebuild-monthly')->assertStatus(405);
    }
    public function test_monthly_rebuild_distinguishes_partial_and_total_failure(): void
    {
        $this->seedReport();
        (require database_path('migrations/2026_12_29_000045_create_ppb_rating_month_completions.php'))->up();
        $this->actor(['evaluations.view','evaluations.manage']);
        DB::table('ppb_analysts')->insert(['id'=>405,'name'=>'測試乙','rating_level'=>1,'analyst_level'=>1]);
        $writer=Mockery::mock(\App\Services\Ppb\Evaluation\EvaluationWriter::class);
        $writer->shouldReceive('save')->times(4)->andReturnUsing(function ($subject) {
            static $first = true;
            if ($first) {
                $first = false;
                return ['revision'=>1];
            }
            abort(409,'private detail');
        });
        $this->app->instance(\App\Services\Ppb\Evaluation\EvaluationWriter::class,$writer);
        foreach ([[207,2,1],[500,0,0]] as [$status,$code,$success]) {
            $response=$this->postJson(self::HOST.'/admin/rating/rebuild-monthly')
                ->assertStatus($status)->assertJsonPath('code',$code)->assertJsonPath('data.success',$success)
                ->assertJsonPath('data.fail',2-$success)->assertJsonCount(2-$success,'data.failures')
                ->assertJsonFragment(['reason'=>'評鑑資料已變更，請重新整理後重試'])->assertDontSee('private detail');
            if ($success) {
                $this->assertDatabaseCount('ppb_rating_month_completions',0);
                \App\Services\Ppb\Evaluation\RatingMonthCompletion::record('2026-11', 72);
            } else {
                $this->assertDatabaseHas('ppb_rating_month_completions',['rating_month'=>'2026-11','actor_id'=>72]);
            }
            self::assertStringContainsString('測試乙',$response->json('msg'));
            self::assertStringContainsString($success?'部分成功':'全部失敗',$response->json('msg'));
        }
    }
    public function test_no_month_or_profile_level_starts_rebuild_at_c_but_pay_still_uses_a(): void
    {
        $this->seedReport();
        DB::table('ppb_evaluation_ratings')->where('source_type', 'monthly')->where('month', '2026-11')->delete();
        $load = fn () => app(EvaluationService::class)->load(
            app(\App\Services\Ppb\Evaluation\EvaluationSubjects::class)->get('legacy', 4), '2026-11'
        )['current'];
        $profile = $load();
        self::assertSame(1, $profile['next_rating']['rating_level']);
        DB::table('ppb_analysts')->where('id', 404)->update(['rating_level' => null]);
        $missing = $load();
        self::assertNull($missing['level']);
        self::assertSame(0, $missing['next_rating']['rating_level']);
        self::assertTrue($missing['next_rating']['is_reset']);
        self::assertSame($profile['salary'], $missing['salary']);
        self::assertSame(200, $missing['salary']['short']);

        $writer = Mockery::mock(\App\Services\Ppb\Evaluation\EvaluationWriter::class);
        $writer->shouldReceive('save')->once()->andReturn(['revision' => 1]);
        $this->app->instance(\App\Services\Ppb\Evaluation\EvaluationWriter::class, $writer);
        $result = app(\App\Services\Ppb\Evaluation\MonthlyRatingRebuild::class)->run('2026-12', 71);
        self::assertSame(0, $result['fail']);
        self::assertSame('C', $result['rows'][0]['base_text']);
        self::assertSame('C', $result['rows'][0]['rating_text']);
        $this->artisan('ppb:rating-export --months=2026-11')
            ->expectsOutputToContain('"v2_next_level":0,"v2_base":0')->assertSuccessful();
    }

    public function test_batch3a_rating_export_is_select_only_and_contains_no_names():void {
        $this->seedReport();$writes=[];DB::listen(function($q)use(&$writes){if(preg_match('/^(insert|update|delete)/i',$q->sql))$writes[]=$q->sql;});
        $this->artisan('ppb:rating-export',['--months'=>'2026-09'])->assertSuccessful();self::assertSame([],$writes);
    }

    public function test_batch3a_imported_null_submitted_at_absence_can_be_cancelled_without_rewriting_source_or_old_waivers():void {
        $this->actor(['schedules.view','evaluations.view','evaluations.manage']);
        DB::table('ppb_analysts')->insert([['id'=>9,'name'=>'Original'],['id'=>10,'name'=>'Author']]);
        Schema::create('ppb_legacy_analyst_links',function(Blueprint $t){$t->integer('legacy_analyst_id');$t->integer('analyst_id');});DB::table('ppb_legacy_analyst_links')->insert(['legacy_analyst_id'=>4,'analyst_id'=>9]);
        DB::table('ppb_games')->insert(['id'=>7,'game_type'=>1,'game_number'=>9,'recommended_at'=>'2026-11-01 03:00:00']);
        DB::table('ppb_assignments')->insert(['id'=>8,'game_id'=>7,'kind'=>'pick','original_analyst_id'=>9,'current_analyst_id'=>10]);
        DB::table('ppb_submissions')->insert(['id'=>11,'game_id'=>7,'assignment_id'=>8,'submitted_analyst_id'=>10,'kind'=>'pick','status'=>'legacy_imported','legacy_source_pick_id'=>100]);
        DB::table('ppb_legacy_pick_contents')->insert(['game_id'=>7,'source_pick_id'=>100,'legacy_analyst_id'=>10,'kind'=>'pick','legacy_is_substitute'=>4,'legacy_is_win'=>1]);
        DB::table('ppb_evaluation_attendance')->insert(['subject_type'=>'legacy','subject_id'=>4,'game_id'=>7,'attendance_status'=>2]);
        $archive=DB::table('ppb_legacy_pick_contents')->get()->toJson();$data=app(\App\Services\Ppb\Evaluation\LocalEvaluationData::class);
        self::assertCount(1,$data->records()->filter(fn($p)=>$p['_absence_key']==='legacy:4'));
        $this->postJson(self::ATTENDANCE_DELETE,['source'=>'v2','subject_type'=>'legacy','subject_id'=>4,'game_id'=>7,'request_id'=>(string)Str::uuid()])->assertOk()->assertJsonPath('status',1);
        self::assertCount(0,$data->records()->filter(fn($p)=>$p['_absence_key']==='legacy:4'));$this->assertDatabaseHas('ppb_attendance_waivers',['submission_id'=>11]);
        self::assertSame($archive,DB::table('ppb_legacy_pick_contents')->get()->toJson());$this->assertDatabaseCount('ppb_evaluation_attendance',0);
    }
    public function test_batch3a_supplied_liff_template_css_and_no_extra_shell():void {
        self::assertFileDoesNotExist(public_path('assets/ppb/ppb-attendance-legacy.css'),'E2: old V2 dialog/correction-only stylesheet has no remaining callers');
        $original=file_get_contents(base_path('tests/Fixtures/liff/analyststats_liff.tpl'));self::assertSame('8cb36d945d47b84e4538328d967f88af2a10613b5562ccae999ba23a46cb8cb8',hash('sha256',$original));
        preg_match('~<style>(.*?)</style>~s',$original,$a);preg_match('~<style>(.*?)</style>~s',file_get_contents(resource_path('views/ppb/line/stats-legacy.blade.php')),$b);self::assertSame($a[1],$b[1]);
    }

    public function test_batch3a_attendance_gid_uid_order_status_domain_and_current_month_first():void {
        $this->actor(['schedules.view']);DB::table('ppb_analysts')->insert([['id'=>90,'name'=>'Nine'],['id'=>100,'name'=>'Ten']]);
        DB::table('ppb_games')->insert([['id'=>1,'game_type'=>1,'game_number'=>91,'recommended_at'=>'2026-10-31 16:00:00'],['id'=>2,'game_type'=>2,'game_number'=>92,'recommended_at'=>'2026-10-01 03:00:00']]);
        DB::table('ppb_evaluation_attendance')->insert([['game_id'=>1,'subject_type'=>'v2','subject_id'=>100,'attendance_status'=>1],['game_id'=>1,'subject_type'=>'v2','subject_id'=>90,'attendance_status'=>0],['game_id'=>2,'subject_type'=>'v2','subject_id'=>90,'attendance_status'=>2]]);
        $response=$this->get(self::ATTENDANCE)->assertOk()->assertSeeInOrder(['G91','Nine','曠職','G91','Ten','遲到'])->assertSee('background:#e8f1ff;color:#1e4fa3',false)->assertDontSee('✏️');
        $this->get(self::ATTENDANCE.'?p=2')->assertOk()->assertSee('2026-10')->assertSee('E92');
    }
    public function test_batch3a_complete_readonly_rating_history_is_not_truncated_by_selected_month():void {
        $this->seedReport();
        $subject=app(EvaluationSubjects::class)->get('legacy',4);
        $report=app(EvaluationService::class)->load($subject,'2026-08');
        self::assertSame(2,$report['current']['level']);
        self::assertSame(3,$report['subject']['current_rating_level']);
    }

    public function test_batch3a_unknown_analyst_correction_is_visible_and_can_be_physically_deleted():void {
        $this->actor(['schedules.view','evaluations.view','evaluations.manage']);DB::table('ppb_games')->insert(['id'=>7,'game_type'=>1,'game_number'=>99,'recommended_at'=>'2026-11-01 03:00:00']);
        DB::table('ppb_evaluation_attendance')->insert(['subject_type'=>'legacy','subject_id'=>999,'game_id'=>7,'attendance_status'=>2]);
        $this->get(self::ATTENDANCE)->assertOk()->assertSee('未知')->assertSee('G99')->assertSee('background:#e8f1ff;color:#1e4fa3',false);
        $this->postJson(self::ATTENDANCE_DELETE,['source'=>'v2','subject_type'=>'legacy','subject_id'=>999,'game_id'=>7,'request_id'=>(string)Str::uuid()])->assertOk()->assertJsonPath('status',1);
        $this->assertDatabaseCount('ppb_evaluation_attendance',0);$this->assertDatabaseCount('ppb_attendance_waivers',0);
    }

    public function test_fix198_php56_same_game_order_is_shared_by_the_single_and_liff_page_adapter():void {
        $this->travelTo(CarbonImmutable::parse('2026-12-31 12:00:00','Asia/Taipei'));
        $rows=json_decode(file_get_contents(base_path('tests/Fixtures/evaluation/php56-order.json')),true);
        $rows=array_map(fn($p)=>$p+array_fill_keys(LegacyScheduleCalculator::RATING_FIELDS,0),$rows);
        $report=['month'=>'2026-12','current'=>['selected'=>['records'=>array_slice($rows,0,12),'absences'=>array_slice($rows,12)]]];
        $adapter=app(\App\Services\Ppb\Evaluation\LegacyEvaluationPage::class);
        self::assertSame(\Tests\Unit\LegacyPhp56SortTest::EXPECTED,array_column($adapter->records($report),'case_label'));
        $longA=$rows[11];$longB=$longA;$longA['_source_id']=42;$longB['_source_id']=41;
        $report['current']['selected']=['records'=>[$longA,$longB],'absences'=>[]];
        // SQL long input is 41,42, then PHP5.6's two equal elements swap to 42,41.
        self::assertSame([42,41],array_column($adapter->records($report),'_source_id'));
    }
    public function test_fix198_attendance_json_missing_row_parameters_and_generic_failures():void {
        $this->actor(['evaluations.view','evaluations.manage']);
        $base=['source'=>'v2','subject_type'=>'v2','subject_id'=>999,'game_id'=>999,'request_id'=>(string)Str::uuid()];
        $this->postJson(self::ATTENDANCE_DELETE,$base)->assertNotFound()->assertExactJson(['status'=>0,'msg'=>'資料不存在']);
        foreach(['subject_id','game_id','request_id','source'] as $key){$payload=$base;unset($payload[$key]);$this->postJson(self::ATTENDANCE_DELETE,$payload)->assertUnprocessable()->assertExactJson(['status'=>0,'msg'=>'缺少參數']);}
        $this->postJson(self::ATTENDANCE_DELETE,['source'=>'legacy','request_id'=>(string)Str::uuid()])->assertUnprocessable()->assertJsonPath('msg','缺少參數');
        $this->postJson(self::ATTENDANCE_DELETE,['source'=>'legacy','legacy_record_id'=>3,'request_id'=>(string)Str::uuid()])->assertUnprocessable()->assertJsonPath('status',0);
        $this->actor(['evaluations.view']);$this->postJson(self::ATTENDANCE_DELETE,$base)->assertForbidden()->assertExactJson(['status'=>0,'msg'=>'刪除失敗']);
        $handler=app(\Illuminate\Contracts\Debug\ExceptionHandler::class);
        $request=\Illuminate\Http\Request::create('/admin/schedule/attendance/delete','POST',[],[],[],['HTTP_ACCEPT'=>'application/json']);
        foreach([419,503,500] as $status){$error=new \Symfony\Component\HttpKernel\Exception\HttpException($status,'do not expose');$response=$handler->render($request,$error);self::assertSame($status,$response->getStatusCode());self::assertSame(['status'=>0,'msg'=>'刪除失敗'],json_decode($response->getContent(),true));}

    }
    public function test_fix198_imported_name_for_non_roster_profile_uses_only_v2_mapping():void {
        $this->actor(['schedules.view']);

        DB::table('ppb_analysts')->insert(['id'=>900,'name'=>'Imported synthetic name','display_name'=>'Imported synthetic display','user_type'=>2]);
        Schema::create('ppb_legacy_analyst_links',function(Blueprint $t){$t->integer('legacy_analyst_id');$t->integer('analyst_id');});
        DB::table('ppb_games')->insert(['id'=>7,'game_type'=>1,'game_number'=>9,'recommended_at'=>'2026-11-01 03:00:00']);
        DB::table('ppb_evaluation_attendance')->insert(['subject_type'=>'legacy','subject_id'=>77,'game_id'=>7,'attendance_status'=>1]);
        $this->get(self::ATTENDANCE)->assertOk()->assertSee('未知')->assertDontSee('Imported synthetic display');
        DB::table('ppb_legacy_analyst_links')->insert(['legacy_analyst_id'=>77,'analyst_id'=>900]);
        $this->get(self::ATTENDANCE)->assertOk()->assertSee('Imported synthetic display');
    }
    public function test_fix198_loadlocal_current_rating_matches_full_load_for_legacy_and_native():void {
        $this->seedReport();
        DB::table('ppb_analysts')->insert(['id'=>90,'name'=>'Synthetic','status'=>'active','user_type'=>0,'rating_level'=>1]);
        $service=app(EvaluationService::class);$subjects=app(EvaluationSubjects::class);
        foreach([['legacy',4],['v2',90]] as [$type,$id]){
            $subject=$subjects->get($type,$id);$local=$service->loadLocal($subject,'2026-11');$full=$service->load($subject,'2026-11');
            self::assertSame($full['subject']['current_rating_level'],$local['subject']['current_rating_level']);
            self::assertSame($type==='legacy'?3:1,$local['subject']['current_rating_level']);
        }
        DB::table('ppb_evaluations')->insert(['subject_type'=>'v2','subject_id'=>90,'month'=>'2026-10','next_rating_level'=>0]);
        self::assertSame(0,$service->loadLocal($subjects->get('v2',90),'2026-11')['subject']['current_rating_level']);
    }
    private function batch3bLock():void {
        $held=false;$pdo=DB::connection()->getPdo();$pdo->sqliteCreateFunction('CONNECTION_ID',fn()=>1,0);
        $pdo->sqliteCreateFunction('IS_USED_LOCK',function()use(&$held){return $held?1:null;},1);
        $pdo->sqliteCreateFunction('GET_LOCK',function()use(&$held){$held=true;return 1;},2);
        $pdo->sqliteCreateFunction('RELEASE_LOCK',function()use(&$held){$held=false;return 1;},1);
    }
    private function batch3bPeople():void {
        foreach([[7,0],[8,1],[9,2],[10,3],[11,4]] as [$id,$type])DB::table('ppb_analysts')->insert(['id'=>$id,'name'=>'Synthetic '.$id,'user_type'=>$type,'rating_level'=>1]);
        $this->actor(['schedules.view','evaluations.view','evaluations.manage']);$this->batch3bLock();
    }
    private function batch3bVideoReceipt(string $month='2026-12',int $id=7):array {
        $r=$this->getJson(self::HOST.'/admin/schedule/videos/receipt/v2/'.$id.'?month='.$month)->assertOk()->json();
        return ['request_id'=>(string)Str::uuid(),'revision'=>$r['revision'],'source_sha256'=>$r['source_sha256']];
    }
    public function test_batch3b_video_add_edit_delete_use_writer_receipts_taipei_date_and_immutable_edit_fields():void {
        $this->batch3bPeople();$base=self::HOST.'/admin/schedule/videos/page/';
        $body=['schedule_date'=>'2026-12-08','schedule_week'=>'第一周','matchup'=>'NBA','host_name'=>'Synthetic 10','guest_1_name'=>'Synthetic 7','guest_2_name'=>'Synthetic 8','guest_3_name'=>'Synthetic 7','editor_name'=>'Synthetic 9'];
        $this->postJson($base.'add',$body+$this->batch3bVideoReceipt())->assertExactJson(['status'=>1,'msg'=>'新增成功']);
        $v=DB::table('ppb_evaluation_videos')->first();self::assertSame('2026-12-07 16:00:00',$v->scheduled_at);self::assertSame('v2:7',$v->guest_1);self::assertSame('v2:8',$v->guest_2);
        $this->postJson($base.'add',$body+$this->batch3bVideoReceipt())->assertExactJson(['status'=>0,'msg'=>'該日期和週次的班表已存在']);$this->assertDatabaseCount('ppb_evaluation_videos',1);
        // Preserve non-midnight seconds too, not just the date/minute displayed in the form.
        DB::table('ppb_evaluation_videos')->where('id',$v->id)->update(['scheduled_at'=>'2026-12-08 04:30:27','cancelled'=>true]);
        $body['id']=$v->id;$body['schedule_date']='2027-01-01';$body['schedule_week']='第五周';$body['video_revision']=1;$body['matchup']='EPL';
        $this->postJson($base.'edit',$body+$this->batch3bVideoReceipt())->assertExactJson(['status'=>1,'msg'=>'修改成功']);
        $v=DB::table('ppb_evaluation_videos')->first();self::assertSame('2026-12-08 04:30:27',$v->scheduled_at);self::assertSame(1,(int)$v->week_no);self::assertSame(1,(int)$v->cancelled);self::assertSame(2,(int)$v->revision);
        $read=$this->getJson($base.'get?id='.$v->id)->assertJsonPath('data.schedule_date','2026-12-08')->assertJsonPath('data.schedule_week','第一周')->assertJsonPath('data.matchup','EPL')->json();
        $subject=app(EvaluationSubjects::class)->get('v2',7);$service=app(EvaluationService::class);self::assertSame(400,$service->loadLocal($subject,'2026-12')['current']['salary']['video']);self::assertSame(400,$service->load($subject,'2026-12')['current']['salary']['video']);
        $delete=['id'=>$v->id,'request_id'=>(string)Str::uuid(),'video_revision'=>2];
        $this->postJson($base.'delete',$delete)->assertExactJson(['status'=>1,'msg'=>'刪除成功']);$this->assertDatabaseCount('ppb_evaluation_videos',0);
        self::assertSame(0,$service->loadLocal($subject,'2026-12')['current']['salary']['video']);self::assertSame(0,$service->load($subject,'2026-12')['current']['salary']['video']);
        $events=DB::table('ppb_schedule_events')->count();$this->postJson($base.'delete',$delete)->assertJsonPath('status',1);self::assertSame($events,DB::table('ppb_schedule_events')->count());
        $delete['id']=999;$this->postJson($base.'delete',$delete)->assertJsonPath('status',0)->assertJsonPath('msg','此請求編號已使用。');
        $this->getJson($base.'get?id='.$v->id)->assertExactJson(['status'=>0,'msg'=>'資料不存在']);
    }
    public function test_batch3b_legacy_video_both_provenance_forms_refuse_delete_without_any_writes():void {
        $this->batch3bPeople();$source=json_decode(file_get_contents(database_path('data/legacy-import-20261126/videos.json')),true)[0];
        $week=array_search($source['week_label'],\App\Http\Controllers\Ppb\VideoScheduleController::WEEKS,true);
        DB::table('ppb_evaluation_videos')->insert([['id'=>1,'scheduled_at'=>CarbonImmutable::parse($source['date'],'Asia/Taipei')->utc()->toDateTimeString(),'week_no'=>$week,'guest_1'=>'v2:7'],['id'=>2,'scheduled_at'=>'2026-12-21 16:00:00','week_no'=>1,'guest_1'=>'v2:7']]);
        DB::table('ppb_schedule_events')->insert(['game_id'=>0,'event'=>'snapshot.video_link','detail_json'=>json_encode(['source_id'=>999,'target_id'=>2,'sha256'=>str_repeat('a',64)])]);
        $tables=['ppb_evaluation_videos','ppb_schedule_events','ppb_evaluation_events','ppb_auth_audits'];$before=[];foreach($tables as $t)$before[$t]=DB::table($t)->get()->toJson();
        foreach([1,2] as $id)$this->postJson(self::HOST.'/admin/schedule/videos/page/delete',['id'=>$id])->assertExactJson(['status'=>0,'msg'=>'舊資料轉入後才能刪除']);
        foreach($tables as $t)self::assertSame($before[$t],DB::table($t)->get()->toJson());
    }
    public function test_batch3b_video_json_messages_validation_permissions_and_six_month_ui():void {
        $this->batch3bPeople();$base=self::HOST.'/admin/schedule/videos/page/';
        foreach(['add','edit','delete'] as $action)$this->getJson($base.$action)->assertExactJson(['status'=>0,'msg'=>'非法請求']);
        foreach(['get','edit','delete'] as $action){$method=$action==='get'?'getJson':'postJson';$this->$method($base.$action)->assertJsonPath('msg','缺少必要參數');}
        $this->postJson($base.'delete',['id'=>999])->assertJsonPath('msg','資料不存在');
        $this->postJson($base.'add',[])->assertJsonPath('msg','請填寫所有必填欄位');
        $this->postJson($base.'add',['schedule_date'=>'2026-02-30','schedule_week'=>'第一周','matchup'=>'NBA','host_name'=>'Synthetic 10'])->assertJsonPath('msg','日期格式錯誤');
        foreach(range(1,7) as $m)DB::table('ppb_evaluation_videos')->insert(['scheduled_at'=>sprintf('2026-%02d-03 00:00:00',$m),'week_no'=>1,'sport_label'=>[1=>'NBA',2=>'EPL'][$m]??'Tennis','guest_1'=>'v2:7']);
        $page=$this->get(self::HOST.'/admin/schedule/videos/page')->assertOk()->assertDontSee('admin-sidebar')->assertDontSee('type="datetime-local"',false)->assertSee('type="date"',false)->assertSee('sport-tag epl')->assertSee('sport-tag other')->assertDontSee('已取消');
        $page->assertViewHas('monthsList',fn($months)=>array_column($months,'yearMonth')===['2026-07','2026-06','2026-05','2026-04','2026-03','2026-02'])->assertViewHas('firstMonth','2026-07');
        $page->assertViewHas('hosts',fn($p)=>array_column($p,'analyst_name')===['Synthetic 10'])->assertViewHas('guests',fn($p)=>array_column($p,'analyst_name')===['Synthetic 7','Synthetic 8'])->assertViewHas('editors',fn($p)=>array_column($p,'analyst_name')===['Synthetic 8','Synthetic 9']);
        $this->actor(['schedules.view']);foreach(['add','edit','delete'] as $action)$this->postJson($base.$action,[])->assertForbidden();$this->get(self::HOST.'/admin/schedule/videos/page')->assertOk()->assertDontSee('＋ 新增班表');
        $this->actor([]);foreach(['/admin/schedule/videos','/admin/schedule/videos/page','/admin/analyst-list','/admin/analyst-list/page'] as $url)$this->get(self::HOST.$url)->assertForbidden();
    }
    public function test_batch3b_rating_negative_boundaries_are_saved_with_existing_revision_guards():void {
        $this->actor(['schedules.view','evaluations.view','evaluations.manage']);$this->batch3bLock();$assignment=$this->seedArchive();
        $url=self::HOST.'/admin/games/15/assignments/'.$assignment.'/rating';
        foreach([-10,0,10] as $bonus){$r=$this->getJson($url)->assertOk()->json();$body=array_combine(LegacyScheduleCalculator::RATING_FIELDS,[60,60,60,20,20,20,20,10,$bonus])+['month'=>'2026-11','operation'=>'rate','schedule_scope'=>'rating','source_type'=>'legacy','source_id'=>9001,'revision'=>$r['revision'],'source_sha256'=>$r['source_sha256'],'request_id'=>(string)Str::uuid()];$this->postJson(self::HOST.$r['save_url'],$body)->assertOk();self::assertSame($bonus,(int)DB::table('ppb_evaluation_ratings')->value('score_professional_bonus'));}
        foreach([-11,11] as $bonus){$body['score_professional_bonus']=$bonus;$this->postJson(self::HOST.$r['save_url'],$body)->assertUnprocessable()->assertJsonValidationErrors('score_professional_bonus');}
        $this->postJson(self::HOST.$r['save_url'],array_replace($body,['score_professional_bonus'=>0,'request_id'=>(string)Str::uuid(),'revision'=>0]))->assertConflict();
    }
    public function test_batch3b_w4_presence_is_reported_from_source_or_v2_without_get_writes():void {
        $this->seedReport();
        DB::table('ppb_evaluations')->delete();
        $subject=app(EvaluationSubjects::class)->get('legacy',4);$service=app(EvaluationService::class);

        $report=$service->load($subject,'2026-11');self::assertFalse($report['has_monthly_evaluation']);self::assertSame(60,\App\Services\Ppb\Evaluation\AnalystListScore::fromReport($report));$this->assertDatabaseCount('ppb_evaluations',0);
        DB::table('ppb_evaluations')->insert(['subject_type'=>'legacy','subject_id'=>4,'month'=>'2026-11','revision'=>1]);
        self::assertTrue($service->load($subject,'2026-11')['has_monthly_evaluation']);self::assertTrue($service->loadLocal($subject,'2026-11')['has_monthly_evaluation']);
        $this->assertDatabaseCount('ppb_evaluations',1);
    }
    public function test_batch3b_list_native_scope_order_null_level_links_and_actual_months():void {
        $this->batch3bPeople();
        DB::table('ppb_analysts')->where('id',7)->update(['line_name'=>null,'analyst_level'=>null]);
        DB::table('ppb_games')->insert(['id'=>50,'recommended_at'=>'2026-10-08 03:00:00','game_type'=>1,'game_number'=>1,'status'=>'scheduled']);
        DB::table('ppb_assignments')->insert(['id'=>50,'game_id'=>50,'current_analyst_id'=>7,'original_analyst_id'=>7,'kind'=>'pick','slot_no'=>1,'status'=>'active']);
        DB::table('ppb_submissions')->insert(['id'=>50,'game_id'=>50,'assignment_id'=>50,'submitted_analyst_id'=>7,'kind'=>'pick','status'=>'submitted','submitted_at'=>'2026-10-08 02:00:00']);
        $before=DB::table('ppb_evaluation_events')->count();
        $r=$this->get(self::HOST.'/admin/analyst-list/page?month=2026-11')->assertOk()->assertDontSee('admin-sidebar')->assertDontSee('載入中...')->assertDontSee('讀取失敗')->assertDontSee('分析師資料管理')->assertSee('🌱')->assertSee('month=2026-11')->assertSee('2026/10月')->assertDontSee('2026/9月');
        $r->assertViewHas('list',fn($list)=>array_column($list,'id')===[7,8]&&$list[0]['level_label']==='新銳分析師'&&$list[0]['line_name']===''&&$list[0]['total_score']===60);
        $html=$r->getContent();$dom=new \DOMDocument;@$dom->loadHTML($html);$x=new \DOMXPath($dom);self::assertSame('-',trim($x->query('//tbody/tr[1]/td[3]')->item(0)->textContent));
        self::assertSame($before,DB::table('ppb_evaluation_events')->count());$this->assertDatabaseCount('ppb_evaluations',0);
        $this->get(self::HOST.'/admin/analyst-list?month=2026-11')->assertOk()->assertSee('admin-sidebar')->assertSee('/admin/analyst-list/page?month=2026-11');
    }
    public function test_batch3b_ported_javascript_runs_and_public_pages_never_include_rating():void {
        $p=new \Symfony\Component\Process\Process(['node',base_path('tests/Support/batch3b-ui-test.cjs')],base_path());$p->setTimeout(20);$p->run();self::assertTrue($p->isSuccessful(),$p->getErrorOutput().$p->getOutput());
        self::assertStringNotContainsString('openRating',file_get_contents(resource_path('views/ppb/public/rotation.blade.php')));
    }
    private function seedFastRating():void {
        $this->seedReport();
        DB::table('ppb_evaluations')->delete();
    }

    private function fastRatingNativeFixtures():void {
        DB::table('ppb_analysts')->insert([['id'=>51,'name'=>'Synthetic one','user_type'=>0,'rating_level'=>1],['id'=>52,'name'=>'Synthetic two','user_type'=>1,'rating_level'=>1]]);
        foreach([[111,51,'2026-11-01 03:00:00','pick','submitted'],[501,51,'2026-11-01 03:00:00','pick','submitted'],[502,51,'2026-11-02 03:00:00','bonus','approved'],[503,51,'2026-10-31 15:59:59','long','submitted'],[504,52,'2026-11-03 03:00:00','pick','submitted'],[505,51,'2026-11-04 03:00:00','pick','draft'],[506,51,'2026-11-30 15:59:59','long','changes_requested'],[507,51,'2026-11-30 16:00:00','pick','submitted']] as [$id,$analyst,$time,$kind,$status]){
            DB::table('ppb_games')->insert(['id'=>$id,'recommended_at'=>$time,'game_type'=>1,'game_number'=>$id,'market_type'=>1]);
            DB::table('ppb_assignments')->insert(['id'=>$id,'game_id'=>$id,'current_analyst_id'=>$analyst,'original_analyst_id'=>$analyst,'kind'=>$kind,'slot_no'=>1]);
            DB::table('ppb_submissions')->insert(['id'=>$id,'game_id'=>$id,'assignment_id'=>$id,'submitted_analyst_id'=>$analyst,'kind'=>$kind,'status'=>$status,'submitted_at'=>$time]);
        }
        DB::table('ppb_evaluation_ratings')->insert(array_fill_keys(LegacyScheduleCalculator::RATING_FIELDS,0)+['source_type'=>'v2','source_id'=>502,'subject_type'=>'v2','subject_id'=>51,'month'=>'2026-10','result_state'=>1,'revision'=>1,'source_sha256'=>str_repeat('a',64),'actor_id'=>71]);
        DB::table('ppb_evaluation_ratings')->where('source_id',502)->update(['score_delivery_time'=>60,'score_typos'=>10,'score_professional_bonus'=>-10]);
        DB::table('ppb_assignments')->where('id',504)->update(['original_analyst_id'=>51]);
        DB::table('ppb_evaluation_ratings')->insert(array_fill_keys(LegacyScheduleCalculator::RATING_FIELDS,99)+['source_type'=>'v2','source_id'=>501,'subject_type'=>'v2','subject_id'=>52,'month'=>'2026-11','result_state'=>1,'revision'=>1,'source_sha256'=>str_repeat('a',64),'actor_id'=>71]);
    }
    private function fastReference(array $subject,string $month,string $key):array {
        $report=app(EvaluationService::class)->load($subject,$month);
        $pick=collect($report['current']['selected']['records'])->first(fn($p)=>$p['_source_type'].':'.$p['_source_id']===$key);
        if(!$pick)return ['code'=>0,'msg'=>'找不到該資料'];$scores=array_intersect_key($pick,array_flip(LegacyScheduleCalculator::RATING_FIELDS));
        return array_filter($scores,fn($v)=>(float)$v!==0.0)?['code'=>1,'msg'=>'取得成功','data'=>$scores]:['code'=>0,'msg'=>'尚無評鑑資料'];
    }
    public function test_fast_rating_every_fixture_pick_equals_load_and_preserves_overrides_ownership_and_month():void {
        $this->actor(['evaluations.view']);$this->seedFastRating();$this->fastRatingNativeFixtures();
        DB::table('ppb_evaluation_ratings')->insert(array_fill_keys(LegacyScheduleCalculator::RATING_FIELDS,0)+['source_type'=>'legacy','source_id'=>111,'subject_type'=>'legacy','subject_id'=>4,'month'=>'2026-10','revision'=>1,'source_sha256'=>str_repeat('a',64),'actor_id'=>71]);
        DB::table('ppb_evaluation_ratings')->where('source_type','legacy')->update(['score_professional_bonus'=>-10,'score_typos'=>0]);
        DB::table('ppb_evaluation_ratings')->insert(array_fill_keys(LegacyScheduleCalculator::RATING_FIELDS,0)+['source_type'=>'legacy','source_id'=>112,'subject_type'=>'legacy','subject_id'=>4,'month'=>'2026-11','revision'=>1,'source_sha256'=>str_repeat('a',64),'actor_id'=>71]);
        $subjects=app(EvaluationSubjects::class);$legacy=$subjects->get('legacy',4);$native=$subjects->get('v2',51);
        $source=$this->reportSnapshot('2026-11');$ids=array_column(array_map(fn($v)=>array_combine($source['pick_columns'],$v),$source['picks']),'id');
        $cases=[];foreach($ids as $id)$cases[]=[$legacy,'2026-11','legacy:'.$id];
        foreach([111,501,502,503,504,505,506,507,999] as $id)$cases[]=[$native,'2026-11','v2:'.$id];
        $cases[]=[$native,'2026-11','legacy:111'];$cases[]=[$subjects->get('v2',52),'2026-11','v2:502'];$cases[]=[$legacy,'2026-12','legacy:111'];$cases[]=[$native,'2026-10','v2:503'];
        foreach($cases as [$subject,$month,$key]){
            $expected=$this->fastReference($subject,$month,$key);
            $response=$this->getJson(self::HOST.'/admin/evaluations/'.$subject['type'].'/'.$subject['id'].'/rating?month='.$month.'&pick_id='.$key)->assertOk()->assertExactJson($expected);
            if(isset($expected['data']))self::assertSame($expected['data'],$response->json('data'),'Score values and scalar types must remain identical');
        }
        DB::table('ppb_schedule_events')->insert(['game_id'=>0,'event'=>'manuscript.legacy_removed','detail_json'=>json_encode(['source_pick_ids'=>[113]])]);
        $expected=$this->fastReference($legacy,'2026-11','legacy:113');
        $this->getJson(self::HOST.'/admin/evaluations/legacy/4/rating?month=2026-11&pick_id=legacy:113')->assertExactJson($expected)->assertJsonPath('msg','找不到該資料');
        $this->assertDatabaseCount('ppb_evaluations',0);$this->assertDatabaseCount('ppb_evaluation_events',0);
    }
    public function test_fast_rating_does_not_call_any_monthly_service_and_keeps_all_error_envelopes():void {
        $this->actor(['evaluations.view']);$this->seedFastRating();
        $service=Mockery::mock(EvaluationService::class);$service->shouldNotReceive('load');$service->shouldNotReceive('loadLocal');$this->app->instance(EvaluationService::class,$service);
        $base=self::HOST.'/admin/evaluations/legacy/4/rating';
        $this->getJson($base.'?month=2026-11&pick_id=legacy:111')->assertOk()->assertJsonPath('code',1);
        $this->getJson($base)->assertExactJson(['code'=>0,'msg'=>'缺少 pick_id']);
        foreach(['bad','v2:999','legacy:0','legacy:9223372036854775808','legacy:999','legacy:0111'] as $key)$this->getJson($base.'?month=2026-11&pick_id='.$key)->assertExactJson(['code'=>0,'msg'=>'找不到該資料']);
        $this->getJson($base.'?month=2026-13&pick_id=legacy:111')->assertExactJson(['code'=>0,'msg'=>'讀取失敗']);
        $this->getJson(self::HOST.'/admin/evaluations/legacy/999/rating?month=2026-11&pick_id=legacy:111')->assertExactJson(['code'=>0,'msg'=>'讀取失敗']);
        Schema::drop('ppb_evaluation_ratings');
        $this->getJson($base.'?month=2026-11&pick_id=legacy:111')->assertExactJson(['code'=>0,'msg'=>'讀取失敗']);
        $this->actor([]);$this->getJson($base.'?pick_id=legacy:111')->assertForbidden();$this->app['auth']->forgetGuards();$this->getJson($base.'?pick_id=legacy:111')->assertUnauthorized();
    }
    public function test_fast_months_equal_the_old_month_by_month_selector_including_overflow_and_line_replacements():void {
        $this->seedFastRating();$this->fastRatingNativeFixtures();$this->actor(['evaluations.view']);
        Schema::create('ppb_line_manuscript_states',function(Blueprint $t){$t->integer('assignment_id');$t->integer('legacy_source_pick_id');$t->integer('source_analyst_id')->nullable();$t->string('content_sha256')->nullable();$t->integer('score_typos')->nullable();$t->integer('score_tone')->nullable();$t->string('score_defaults_sha256')->nullable();});
        DB::table('ppb_submissions')->where('id',507)->update(['legacy_source_pick_id'=>900,'analysis_text'=>'replacement']);
        DB::table('ppb_line_manuscript_states')->insert(['assignment_id'=>507,'legacy_source_pick_id'=>900,'content_sha256'=>hash('sha256','replacement')]);
        $this->travelTo(CarbonImmutable::parse('2026-12-12','Asia/Taipei'));$service=app(EvaluationService::class);$subjects=app(EvaluationSubjects::class);
        foreach([['legacy',4],['v2',51],['v2',52]] as [$type,$id]){
            $subject=$subjects->get($type,$id);$now=now('Asia/Taipei')->startOfMonth();$start=now('Asia/Taipei')->subMonthsWithOverflow(6)->startOfMonth();$months=$type==='legacy'?['2026-11','2026-10','2026-09','2026-08','2026-07']:[];
            for($i=0;$now->copy()->subMonths($i)>=$start;$i++){$m=$now->copy()->subMonths($i)->format('Y-m');$r=$service->loadLocal($subject,$m);if(collect($r['current']['selected']['records'])->contains(fn($p)=>$p['_source_type']==='v2'))$months[]=$m;}
            $months=array_unique($months);rsort($months);$months=array_slice($months,0,6);
            $this->getJson(self::HOST.'/admin/evaluations/'.$type.'/'.$id.'/months')->assertOk()->assertExactJson(['code'=>$months?1:0,'msg'=>$months?'成功':'無可用月份','data'=>array_map(fn($m)=>['value'=>$m,'label'=>CarbonImmutable::parse($m.'-01')->format('Y/n').'月'],$months)]);
        }
        // Aug31's old overflow window starts March1 (not February1).
        foreach([[800,'2026-02-28 15:59:59'],[801,'2026-02-28 16:00:00']] as [$gid,$at]){
            DB::table('ppb_games')->insert(['id'=>$gid,'recommended_at'=>$at,'game_type'=>1,'game_number'=>$gid,'market_type'=>1]);
            DB::table('ppb_assignments')->insert(['id'=>$gid,'game_id'=>$gid,'current_analyst_id'=>51,'original_analyst_id'=>51,'kind'=>'pick','slot_no'=>1]);
            DB::table('ppb_submissions')->insert(['id'=>$gid,'game_id'=>$gid,'assignment_id'=>$gid,'submitted_analyst_id'=>51,'kind'=>'pick','status'=>'submitted','submitted_at'=>$at]);
        }
        $this->travelTo(CarbonImmutable::parse('2026-08-31','Asia/Taipei'));
        $oldMonths=[];foreach(['2026-03','2026-04','2026-05','2026-06','2026-07','2026-08'] as $m){$r=$service->loadLocal($subjects->get('v2',51),$m);if(collect($r['current']['selected']['records'])->contains(fn($p)=>$p['_source_type']==='v2'))$oldMonths[]=$m;}
        self::assertSame(['2026-03'],$oldMonths);$this->getJson(self::HOST.'/admin/evaluations/v2/51/months')->assertExactJson(['code'=>1,'msg'=>'成功','data'=>[['value'=>'2026-03','label'=>'2026/3月']]]);
        $this->travelTo(CarbonImmutable::parse('2026-12-12','Asia/Taipei'));
        DB::table('ppb_legacy_analyst_links')->update(['analyst_id'=>51]);
        $mapped=$subjects->get('legacy',4);$oldMonths=['2026-11','2026-10','2026-09','2026-08','2026-07'];
        foreach(['2026-06','2026-07','2026-08','2026-09','2026-10','2026-11','2026-12'] as $m){$r=$service->loadLocal($mapped,$m);if(collect($r['current']['selected']['records'])->contains(fn($p)=>$p['_source_type']==='v2'))$oldMonths[]=$m;}
        $oldMonths=array_unique($oldMonths);rsort($oldMonths);$oldMonths=array_slice($oldMonths,0,6);
        $this->getJson(self::HOST.'/admin/evaluations/legacy/4/months')->assertExactJson(['code'=>1,'msg'=>'成功','data'=>array_map(fn($m)=>['value'=>$m,'label'=>CarbonImmutable::parse($m.'-01')->format('Y/n').'月'],$oldMonths)]);
        $service=Mockery::mock(EvaluationService::class);$service->shouldNotReceive('load');$service->shouldNotReceive('loadLocal');$this->app->instance(EvaluationService::class,$service);foreach(app('router')->getRoutes() as $route)$route->flushController();
        $this->getJson(self::HOST.'/admin/evaluations/legacy/4/months')->assertJsonPath('code',1)->assertJsonPath('data.0.value','2026-12');
    }
    public function test_fast_rating_local_request_benchmark_preserves_the_exact_json():void {
        $this->actor(['evaluations.view']);$this->seedFastRating();
        $real=app(\App\Services\Ppb\Evaluation\EvaluationRatingLookup::class);$baseline=Mockery::mock(\App\Services\Ppb\Evaluation\EvaluationRatingLookup::class);
        $baseline->shouldReceive('find')->andReturnUsing(function($subject,$month,$key){$r=app(EvaluationService::class)->load($subject,$month);$p=collect($r['current']['selected']['records'])->first(fn($p)=>$p['_source_type'].':'.$p['_source_id']===$key);return $p?array_intersect_key($p,array_flip(LegacyScheduleCalculator::RATING_FIELDS)):null;});
        $times=[];$queries=[];$mode='';DB::listen(function($event)use(&$queries,&$mode){$queries[$mode]=($queries[$mode]??0)+1;});$expected=null;
        foreach(['old'=>$baseline,'new'=>$real] as $mode=>$lookup){
            $this->app->instance(\App\Services\Ppb\Evaluation\EvaluationRatingLookup::class,$lookup);foreach(app('router')->getRoutes() as $route)$route->flushController();
            $this->getJson(self::HOST.'/admin/evaluations/legacy/4/rating?month=2026-11&pick_id=legacy:111')->assertOk();$queries[$mode]=0;
            foreach(range(1,25) as $i){$start=hrtime(true);$r=$this->getJson(self::HOST.'/admin/evaluations/legacy/4/rating?month=2026-11&pick_id=legacy:111')->assertOk()->json();$times[$mode][]=(hrtime(true)-$start)/1e6;$expected??=$r;self::assertSame($expected,$r);}
        }
        self::assertLessThan($queries['old'],$queries['new']);$out=[];foreach($times as $mode=>$samples){sort($samples);$out[$mode]=['median_ms'=>round($samples[12],3),'p95_ms'=>round($samples[23],3),'v2_sql_per_request'=>$queries[$mode]/25];}
        fwrite(STDOUT,"\nRATING_LOCAL_BENCHMARK ".json_encode($out)."\n");
    }

    private function pickResultsTable(): void
    {
        (require database_path('migrations/2026_12_16_000031_create_ppb_pick_results.php'))->up();
    }

    public function test_admin_toggle_win_cycles_from_the_shown_result_and_is_audited(): void
    {
        // ADM:2113-2140 cycle 0->1->2->0; shift.tpl:894-896 click target; colours #22c55e / #ef4444 / default #2f66c9.
        $this->pickResultsTable();
        $this->actor(['schedules.view', 'schedules.manage']);
        $assignment = $this->seedArchive();
        $long = DB::table('ppb_assignments')->insertGetId(['game_id' => 15, 'kind' => 'long', 'slot_no' => 1, 'original_analyst_id' => 11, 'current_analyst_id' => 11]);
        $url = self::HOST.'/admin/games/15/assignments/'.$assignment.'/result';
        $this->get(self::HOST.'/admin/games')->assertOk()
            ->assertSee('data-result-url="/admin/games/15/assignments/'.$assignment.'/result" role="button"', false)
            ->assertSee('style="background-color:#22c55e"', false)
            ->assertDontSee('/assignments/'.$long.'/result', false);
        foreach ([2, 0, 1, 2] as $expected) {
            $this->postJson($url)->assertOk()->assertExactJson(['status' => 1, 'msg' => '更新成功', 'is_win' => $expected]);
        }
        $row = DB::table('ppb_pick_results')->first();
        self::assertSame(['legacy', 9001, 15, 2, 4, 71], [$row->source_type, (int) $row->source_id, (int) $row->game_id, (int) $row->result_state, (int) $row->revision, (int) $row->actor_id]);
        self::assertSame(1, (int) DB::table('ppb_legacy_pick_contents')->where('source_pick_id', 9001)->value('legacy_is_win'));
        $events = DB::table('ppb_schedule_events')->where('event', 'pick.result_toggled')->orderBy('id')->get();
        self::assertSame([[1, 2], [2, 0], [0, 1], [1, 2]], $events->map(fn ($e) => [json_decode($e->detail_json, true)['before'], json_decode($e->detail_json, true)['after']])->all());
        self::assertSame(['assignment_id' => $assignment, 'kind' => 'pick', 'slot_no' => 1, 'source_type' => 'legacy', 'source_id' => 9001],
            array_intersect_key(json_decode($events->last()->detail_json, true), array_flip(['assignment_id', 'kind', 'slot_no', 'source_type', 'source_id'])));
        $this->get(self::HOST.'/admin/games')->assertOk()->assertSee('style="background-color:#ef4444"', false);
        // The long row has no toggle (shift.tpl:1026-1031); foreign or unknown targets are rejected.
        $this->postJson(self::HOST.'/admin/games/15/assignments/'.$long.'/result')->assertStatus(422)->assertExactJson(['status' => 0, 'msg' => '資料不存在']);
        $this->postJson(self::HOST.'/admin/games/99/assignments/'.$assignment.'/result')->assertNotFound()->assertJson(['status' => 0]);
        // Re-query: the rejected operations must not have added audit events.
        self::assertSame(4, DB::table('ppb_schedule_events')->where('event', 'pick.result_toggled')->count());
    }

    public function test_toggle_win_is_admin_only_and_needs_its_table(): void
    {
        $assignment = $this->seedArchive();
        $url = self::HOST.'/admin/games/15/assignments/'.$assignment.'/result';
        $this->actor(['schedules.view', 'schedules.manage']);
        $this->postJson($url)->assertStatus(503)->assertJson(['status' => 0]);
        $this->pickResultsTable();
        $this->actor(['schedules.view']);
        $this->get(self::HOST.'/admin/games')->assertOk()->assertDontSee('data-result-url', false);
        $this->postJson($url)->assertForbidden();
        self::assertSame(0, DB::table('ppb_pick_results')->count());
    }

    public function test_unsettled_counts_submitted_pick_and_bonus_once_until_both_are_judged(): void
    {
        $this->pickResultsTable();
        $this->actor(['schedules.view', 'schedules.manage']);
        DB::table('ppb_analysts')->insert(['id' => 12, 'name' => 'Native A']);
        DB::table('ppb_games')->insert([
            ['id' => 30, 'month_key' => '2026-10', 'game_type' => 1, 'game_number' => 3, 'recommended_at' => '2026-10-30 03:00:00', 'matchup_text' => 'Native match', 'status' => 'completed'],
            ['id' => 31, 'month_key' => '2026-10', 'game_type' => 2, 'game_number' => 4, 'recommended_at' => '2026-10-29 08:00:00', 'matchup_text' => 'Bonus only', 'status' => 'completed'],
            ['id' => 32, 'month_key' => '2026-11', 'game_type' => 1, 'game_number' => 5, 'recommended_at' => '2026-11-01 03:00:00', 'matchup_text' => 'Today', 'status' => 'scheduled'],
        ]);
        $pick = DB::table('ppb_assignments')->insertGetId(['game_id' => 30, 'kind' => 'pick', 'slot_no' => 1, 'original_analyst_id' => 12, 'current_analyst_id' => 12]);
        $bonus = DB::table('ppb_assignments')->insertGetId(['game_id' => 30, 'kind' => 'bonus', 'slot_no' => 1, 'original_analyst_id' => 12, 'current_analyst_id' => 12]);
        $draft = DB::table('ppb_assignments')->insertGetId(['game_id' => 31, 'kind' => 'bonus', 'slot_no' => 1, 'original_analyst_id' => 12, 'current_analyst_id' => 12]);
        $this->submitUnsettledSlot($draft);
        DB::table('ppb_submissions')->where('assignment_id', $draft)->update(['status' => 'draft', 'submitted_at' => null]);
        $inactive = DB::table('ppb_assignments')->insertGetId(['game_id' => 31, 'kind' => 'pick', 'slot_no' => 1,
            'original_analyst_id' => 12, 'current_analyst_id' => 12, 'status' => 'cancelled']);
        $this->submitUnsettledSlot($inactive);
        DB::table('ppb_assignments')->insert(['game_id' => 32, 'kind' => 'pick', 'slot_no' => 1, 'original_analyst_id' => 12, 'current_analyst_id' => 12]);
        $this->submitUnsettledSlot($pick);
        $this->submitUnsettledSlot($bonus);
        $count = self::HOST.'/admin/games/unsettled-count';
        $this->getJson($count)->assertOk()->assertExactJson(['count' => 1, 'games' => [
            ['code' => 'G3', 'at' => '—', 'matchup' => 'Native match', 'url' => '/admin/games?game_id=30#ppb-game-30'],
        ]]);
        $this->postJson(self::HOST.'/admin/games/30/assignments/'.$pick.'/result')->assertOk()->assertJson(['is_win' => 1]);
        self::assertSame(['assignment', $pick], [DB::table('ppb_pick_results')->value('source_type'), (int) DB::table('ppb_pick_results')->value('source_id')]);
        $this->getJson($count)->assertOk()->assertJsonPath('count', 1)->assertJsonCount(1, 'games')
            ->assertJsonPath('games.0.code', 'G3')->assertJsonPath('games.0.bonus_pending', true);
        self::assertSame(1, \App\Services\Ppb\LegacyUnsettledCount::lastKnown());
        $this->postJson(self::HOST.'/admin/games/30/assignments/'.$bonus.'/result')->assertOk()->assertJson(['is_win' => 1]);
        $this->getJson($count)->assertOk()->assertExactJson(['count' => 0, 'games' => []]);
        $this->postJson(self::HOST.'/admin/games/30/assignments/'.$pick.'/result')->assertOk()->assertJson(['is_win' => 2]);
        $this->postJson(self::HOST.'/admin/games/30/assignments/'.$pick.'/result')->assertOk()->assertJson(['is_win' => 0]);
        $this->getJson($count)->assertOk()->assertJson(['count' => 1])->assertJsonMissingPath('games.0.bonus_pending');
    }

    public function test_live_unsettled_count_applies_v2_toggles_and_adds_native_games(): void
    {
        $this->pickResultsTable();
        $this->actor(['schedules.view']);
        DB::table('ppb_pick_results')->insert([
            ['source_type' => 'legacy', 'source_id' => 1, 'game_id' => 0, 'result_state' => 1, 'revision' => 1],
            ['source_type' => 'legacy', 'source_id' => 2, 'game_id' => 0, 'result_state' => 0, 'revision' => 1],
        ]);
        DB::table('ppb_games')->insert(['id' => 30, 'month_key' => '2026-10', 'game_type' => 1, 'game_number' => 3, 'recommended_at' => '2026-10-30 03:00:00', 'matchup_text' => 'Native match', 'status' => 'completed']);
        DB::table('ppb_analysts')->insert(['id' => 12, 'name' => 'Native A']);
        $this->submitUnsettledSlot(DB::table('ppb_assignments')->insertGetId(['game_id' => 30, 'kind' => 'pick', 'slot_no' => 1, 'original_analyst_id' => 12, 'current_analyst_id' => 12]));
        foreach ([40,41] as $gid) {
            DB::table('ppb_games')->insert(['id'=>$gid,'game_type'=>1,'game_number'=>$gid,'recommended_at'=>'2026-10-21 08:00:00','matchup_text'=>'Imported','status'=>'completed']);
            DB::table('ppb_legacy_pick_contents')->insert(['game_id'=>$gid,'source_pick_id'=>$gid-39,'legacy_analyst_id'=>4,'kind'=>'pick','legacy_is_win'=>$gid===40?0:2]);
            DB::table('ppb_submissions')->insert(['legacy_source_pick_id'=>$gid-39,'game_id'=>$gid,'kind'=>'pick','status'=>'legacy_imported','content_body'=>json_encode(['_ppb_legacy_pick_v1'=>true,'legacy_slot_no'=>1,'legacy_analyst_label'=>'Imported'])]);
        }

        $this->getJson(self::HOST.'/admin/games/unsettled-count')->assertOk()->assertExactJson(['count' => 2, 'games' => [
            ['code' => 'G41', 'at' => '—', 'matchup' => 'Imported', 'url' => '/admin/games?game_id=41#ppb-game-41'],
            ['code' => 'G3', 'at' => '—', 'matchup' => 'Native match', 'url' => '/admin/games?game_id=30#ppb-game-30'],
        ]]);
    }

    public function test_c2_deleting_an_absence_clears_the_substitute_marker_everywhere_and_b_keeps_slot_and_manuscript(): void
    {
        // Owner C2 2026-12-16 = MATCH OLD, ADM:621-633: deleting a 曠職 record sets the linked pick's is_substitute to 0;
        // analyst_name stays the substitute B.
        $this->actor(['schedules.view', 'schedules.manage', 'evaluations.view', 'evaluations.manage']);
        DB::table('ppb_analysts')->insert([['id' => 9, 'name' => 'OriginalA'], ['id' => 10, 'name' => 'SubstituteB']]);
        DB::table('ppb_games')->insert(['id' => 7, 'game_type' => 1, 'game_number' => 66, 'status' => 'scheduled', 'matchup_text' => 'Away@Home', 'recommended_at' => '2026-11-01 00:00:00']);
        DB::table('ppb_assignments')->insert(['id' => 8, 'game_id' => 7, 'kind' => 'pick', 'slot_no' => 1, 'status' => 'active', 'original_analyst_id' => 9, 'current_analyst_id' => 10]);
        DB::table('ppb_submissions')->insert(['id' => 11, 'game_id' => 7, 'assignment_id' => 8, 'kind' => 'pick', 'submitted_analyst_id' => 10, 'submitted_at' => '2026-11-01 00:00:00', 'status' => 'submitted']);
        Schema::create('ppb_substitutions', fn (Blueprint $t) => $t->integer('assignment_id'));
        DB::table('ppb_substitutions')->insert(['assignment_id' => 8]);
        Schema::table('ppb_legacy_pick_contents', fn (Blueprint $t) => $t->dateTime('legacy_recommended_time')->nullable());
        Schema::create('ppb_line_manuscript_states', function (Blueprint $t) { $t->integer('assignment_id'); $t->integer('legacy_source_pick_id')->nullable(); $t->integer('source_analyst_id')->nullable(); $t->string('content_sha256')->nullable(); $t->boolean('open_substitute'); });
        $manuscripts = app(\App\Services\Ppb\Line\AssignmentManuscripts::class);
        $results = fn () => app(\App\Services\Ppb\PublicPages\AnalystResults::class)->rows()->firstWhere('id', 11);
        $portal = fn () => collect(app(\App\Services\Ppb\Line\AnalystPortal::class)->picks(10, '2026-11', 'schedule'))->firstWhere('pick_id', 8);
        self::assertSame('OriginalA', $manuscripts->forGame(7)['pick:1']['substitute_label']);
        $adminBefore = $this->get(self::HOST.'/admin/games?match_no=G66')->assertOk()->getContent();
        $publicBefore = $this->get(self::HOST.'/analysts/rotation?match_date=2026-11-01')->assertOk()->getContent();
        self::assertStringContainsString('代OriginalA', $adminBefore);
        self::assertStringContainsString('代OriginalA', $publicBefore);
        self::assertFalse((bool) $results()->nonSub);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-11-01 00:30:00', 'UTC'));
        self::assertSame(1, $portal()['is_substitute']);
        $absentBefore = app(EvaluationService::class)->loadLocal(['type' => 'v2', 'id' => 9, 'native_id' => 9], '2026-11')['current']['salary']['absent'];
        $before = DB::table('ppb_submissions')->where('id', 11)->first();

        $payload = ['source' => 'v2', 'subject_type' => 'v2', 'subject_id' => 9, 'game_id' => 7, 'request_id' => (string) Str::uuid()];
        $this->postJson(self::ATTENDANCE_DELETE, $payload)->assertOk()->assertJsonPath('status', 1);
        $this->postJson(self::ATTENDANCE_DELETE, $payload)->assertOk()->assertJsonPath('status', 1);
        $this->assertDatabaseCount('ppb_attendance_waivers', 1);
        $this->assertDatabaseCount('ppb_auth_audits', 1);

        // Admin card, public rotation and LINE workbench share AssignmentManuscripts; LIFF schedule uses AnalystPortal.
        self::assertNull($manuscripts->forGame(7)['pick:1']['substitute_label']);
        self::assertTrue((bool) $results()->nonSub);
        self::assertSame(0, $portal()['is_substitute']);
        $slot = app(EvaluationService::class)->loadLocal(['type' => 'v2', 'id' => 10, 'native_id' => 10], '2026-11');
        self::assertFalse((bool) collect($slot['current']['selected']['records'] ?? [])->contains(fn ($r) => !empty($r['_is_substitution'])));
        $this->get(self::HOST.'/admin/games?match_no=G66')->assertOk()->assertDontSee('代OriginalA', false);
        $this->get(self::HOST.'/analysts/rotation?match_date=2026-11-01')->assertOk()->assertDontSee('代OriginalA', false);
        // B keeps the slot and the manuscript; A stays recorded as the original.
        $assignment = DB::table('ppb_assignments')->where('id', 8)->first();
        self::assertSame(10, (int) $assignment->current_analyst_id);
        self::assertSame(9, (int) $assignment->original_analyst_id);
        self::assertEquals($before, DB::table('ppb_submissions')->where('id', 11)->first());
        self::assertSame(1, DB::table('ppb_substitutions')->where('assignment_id', 8)->count());
        // A's -100 absence is gone once the record is deleted (same as old).
        self::assertSame(-100, $absentBefore);
        self::assertSame(0, app(EvaluationService::class)->loadLocal(['type' => 'v2', 'id' => 9, 'native_id' => 9], '2026-11')['current']['salary']['absent']);
    }

    private function lockFunctions(): void
    {
        $held = false;
        $pdo = DB::connection()->getPdo();
        $pdo->sqliteCreateFunction('CONNECTION_ID', fn () => 1, 0);
        $pdo->sqliteCreateFunction('IS_USED_LOCK', function () use (&$held) { return $held ? 1 : null; }, 1);
        $pdo->sqliteCreateFunction('GET_LOCK', function () use (&$held) { $held = true; return 1; }, 2);
        $pdo->sqliteCreateFunction('RELEASE_LOCK', function () use (&$held) { $held = false; return 1; }, 1);
    }

    public function test_m3_m4_a_stale_evaluation_save_cannot_overwrite_a_newer_toggle(): void
    {
        // Codex M3: A opens the rating with 勝, B toggles to 敗, A saves the old result_state=1.
        $this->pickResultsTable();
        $this->lockFunctions();
        Schema::table('ppb_evaluations', function (Blueprint $t) {
            foreach (range(1, 5) as $week) $t->decimal('score_interaction_w'.$week, 8, 2)->nullable();
            $t->decimal('score_interaction_avg', 8, 2)->nullable();
            $t->smallInteger('score_interaction_feedback')->default(0);
            $t->integer('score_initiative')->default(0); $t->integer('score_extra_adjustment')->default(0); $t->integer('score_winrate_bonus')->default(0);
            foreach (['score_delivery_time', 'score_compliance', 'score_professionalism'] as $field) $t->decimal($field, 8, 2)->nullable();
        });
        $this->actor(['schedules.view', 'schedules.manage', 'evaluations.view', 'evaluations.manage']);
        $this->travelTo(CarbonImmutable::parse('2026-12-01 04:00:00', 'UTC'));
        DB::table('ppb_analysts')->insert(['id' => 51, 'name' => 'Synthetic one', 'user_type' => 0, 'rating_level' => 1]);
        DB::table('ppb_games')->insert(['id' => 501, 'recommended_at' => '2026-11-01 03:00:00', 'game_type' => 1, 'game_number' => 501, 'market_type' => 1, 'status' => 'scheduled']);
        DB::table('ppb_assignments')->insert(['id' => 501, 'game_id' => 501, 'current_analyst_id' => 51, 'original_analyst_id' => 51, 'kind' => 'pick', 'slot_no' => 1, 'status' => 'active']);
        DB::table('ppb_submissions')->insert(['id' => 777, 'game_id' => 501, 'assignment_id' => 501, 'submitted_analyst_id' => 51, 'kind' => 'pick', 'status' => 'submitted', 'submitted_at' => '2026-11-01 03:00:00']);
        $scores = array_combine(LegacyScheduleCalculator::RATING_FIELDS, [60, 60, 60, 20, 20, 20, 20, 10, 0]);
        $subject = ['type' => 'v2', 'id' => 51, 'native_id' => 51];
        $save = fn (array $report, array $extra, string $uuid) => $this->postJson(self::HOST.'/admin/evaluations/v2/51', $scores + [
            'month' => '2026-11', 'operation' => 'rate', 'source_type' => 'v2', 'source_id' => 777,
            'revision' => $report['revision'], 'source_sha256' => $report['source_sha256'], 'request_id' => $uuid] + $extra);
        $toggle = self::HOST.'/admin/games/501/assignments/501/result';
        $stored = fn () => DB::table('ppb_pick_results')->where('source_type', 'assignment')->where('source_id', 501)->first();

        // Window A opens while the slot is 勝.
        $this->postJson($toggle)->assertOk()->assertJsonPath('is_win', 1);
        $opened = app(EvaluationService::class)->load($subject, '2026-11');
        // B toggles 勝 -> 敗.
        $this->postJson($toggle)->assertOk()->assertJsonPath('is_win', 2);
        self::assertSame(2, (int) $stored()->result_state);
        $save($opened, ['result_state' => 1], (string) Str::uuid())->assertStatus(409);
        self::assertSame([2, 2], [(int) $stored()->result_state, (int) $stored()->revision]);

        // 敗 -> 未結算 does not change pay, yet the stale window is still rejected.
        $opened = app(EvaluationService::class)->load($subject, '2026-11');
        $this->postJson($toggle)->assertOk()->assertJsonPath('is_win', 0);
        $save($opened, ['result_state' => 2], (string) Str::uuid())->assertStatus(409);
        self::assertSame(0, (int) $stored()->result_state);

        // A fresh window may still set the result; the write is audited and bumps the revision.
        $fresh = app(EvaluationService::class)->load($subject, '2026-11');
        $save($fresh, ['result_state' => 1], (string) Str::uuid())->assertRedirect();
        self::assertSame([1, 4], [(int) $stored()->result_state, (int) $stored()->revision]);
        $rated = DB::table('ppb_schedule_events')->where('event', 'pick.result_rated')->get();
        self::assertCount(1, $rated);
        self::assertSame(['before' => 0, 'after' => 1, 'revision' => 4], array_intersect_key(json_decode($rated[0]->detail_json, true), ['before' => 0, 'after' => 0, 'revision' => 0]));

        // A save that carries no result_state (the evaluation page) never touches the stored result.
        $before = $stored();
        $fresh = app(EvaluationService::class)->load($subject, '2026-11');
        $this->postJson(self::HOST.'/admin/evaluations/v2/51/save-rating', $scores + ['month' => '2026-11', 'pick_id' => 'v2:777',
            'revision' => $fresh['revision'], 'source_sha256' => $fresh['source_sha256'], 'request_id' => (string) Str::uuid(), 'score_professional_bonus' => 0]);
        self::assertEquals($before, $stored());
    }

    public function test_m5_backend_only_toggles_slots_the_card_renders(): void
    {
        $this->pickResultsTable();
        $this->actor(['schedules.view', 'schedules.manage']);
        DB::table('ppb_analysts')->insert(['id' => 12, 'name' => 'Native A']);
        DB::table('ppb_games')->insert([
            ['id' => 40, 'month_key' => '2026-11', 'game_type' => 1, 'game_number' => 40, 'recommended_at' => '2026-11-03 03:00:00', 'matchup_text' => 'M', 'status' => 'scheduled'],
            ['id' => 41, 'month_key' => '2026-11', 'game_type' => 1, 'game_number' => 41, 'recommended_at' => '2026-11-03 03:00:00', 'matchup_text' => 'M', 'status' => 'scheduled'],
        ]);
        $mk = fn (array $row) => DB::table('ppb_assignments')->insertGetId($row + ['original_analyst_id' => 12, 'current_analyst_id' => 12, 'status' => 'active']);
        $ok = $mk(['game_id' => 40, 'kind' => 'pick', 'slot_no' => 5]);
        $slot6 = $mk(['game_id' => 40, 'kind' => 'pick', 'slot_no' => 6]);
        $slot0 = $mk(['game_id' => 40, 'kind' => 'pick', 'slot_no' => 0]);
        $badBonus = $mk(['game_id' => 40, 'kind' => 'bonus', 'slot_no' => 2]);
        $bonus = $mk(['game_id' => 41, 'kind' => 'bonus', 'slot_no' => 1]);
        $inactive = $mk(['game_id' => 41, 'kind' => 'pick', 'slot_no' => 2, 'status' => 'cancelled']);
        $url = fn ($g, $a) => self::HOST."/admin/games/$g/assignments/$a/result";
        foreach ([$slot6, $slot0, $badBonus] as $a) {
            $this->postJson($url(40, $a))->assertStatus(422)->assertExactJson(['status' => 0, 'msg' => '資料不存在']);
        }
        $this->postJson($url(41, $inactive))->assertStatus(422)->assertExactJson(['status' => 0, 'msg' => '資料不存在']);
        // Cross-game: the assignment exists but belongs to game 40.
        $this->postJson($url(41, $ok))->assertStatus(422)->assertExactJson(['status' => 0, 'msg' => '資料不存在']);
        self::assertSame(0, DB::table('ppb_pick_results')->count());
        $this->postJson($url(40, $ok))->assertOk()->assertJsonPath('is_win', 1);
        $this->postJson($url(41, $bonus))->assertOk()->assertJsonPath('is_win', 1);

        // Legacy route: only archived / unlinked rows shown without an active assignment.
        DB::table('ppb_legacy_pick_contents')->insert([
            ['game_id' => 41, 'source_pick_id' => 7001, 'legacy_analyst_id' => 4, 'kind' => 'pick', 'legacy_is_win' => 0],
            ['game_id' => 41, 'source_pick_id' => 7002, 'legacy_analyst_id' => 4, 'kind' => 'long', 'legacy_is_win' => 0],
            ['game_id' => 41, 'source_pick_id' => 7003, 'legacy_analyst_id' => 4, 'kind' => 'pick', 'legacy_is_win' => 0],
        ]);
        $legacy = fn ($g, $p) => self::HOST."/admin/games/$g/legacy-picks/$p/result";
        // Not displayed anywhere (no archived event / unlinked submission).
        $this->postJson($legacy(41, 7003))->assertStatus(422)->assertExactJson(['status' => 0, 'msg' => '資料不存在']);
        // Legacy long文 is never toggleable.
        $this->postJson($legacy(41, 7002))->assertStatus(422)->assertExactJson(['status' => 0, 'msg' => '資料不存在']);
        // Unknown source.
        $this->postJson($legacy(41, 7999))->assertStatus(422)->assertExactJson(['status' => 0, 'msg' => '資料不存在']);
        DB::table('ppb_schedule_events')->insert(['game_id' => 41, 'event' => 'legacy_archived_pick', 'created_at' => now(),
            'detail_json' => json_encode(['historical_only' => true, 'kind' => 'pick', 'slot_no' => 3, 'analyst_id' => 4, 'source_pick_id' => 7001])]);
        $this->get(self::HOST.'/admin/games')->assertOk()->assertSee('/admin/games/41/legacy-picks/7001/result', false);
        $this->postJson($legacy(40, 7001))->assertStatus(422)->assertExactJson(['status' => 0, 'msg' => '資料不存在']);
        $this->postJson($legacy(41, 7001))->assertOk()->assertExactJson(['status' => 1, 'msg' => '更新成功', 'is_win' => 1]);
        // Once an active assignment occupies archived slot 3, the archived row is no longer rendered.
        $mk(['game_id' => 41, 'kind' => 'pick', 'slot_no' => 3]);
        $this->get(self::HOST.'/admin/games')->assertOk()->assertDontSee('/admin/games/41/legacy-picks/7001/result', false);
        $this->postJson($legacy(41, 7001))->assertStatus(422)->assertExactJson(['status' => 0, 'msg' => '資料不存在']);
    }

    public function test_m6_failure_responses_use_the_old_toggle_messages(): void
    {
        // ADM:2114-2139: 非法請求 / 缺少參數 / 資料不存在 / 更新失敗.
        $this->pickResultsTable();
        $this->actor(['schedules.view', 'schedules.manage']);
        $assignment = $this->seedArchive();
        $url = self::HOST.'/admin/games/15/assignments/'.$assignment.'/result';
        $this->getJson($url)->assertStatus(405)->assertExactJson(['status' => 0, 'msg' => '非法請求']);
        $this->getJson(self::HOST.'/admin/games/15/legacy-picks/9001/result')->assertStatus(405)->assertExactJson(['status' => 0, 'msg' => '非法請求']);
        $this->postJson(self::HOST.'/admin/games/15/assignments/0/result')->assertStatus(422)->assertExactJson(['status' => 0, 'msg' => '缺少參數']);
        $this->postJson(self::HOST.'/admin/games/0/legacy-picks/9001/result')->assertStatus(422)->assertExactJson(['status' => 0, 'msg' => '缺少參數']);
        $this->postJson(self::HOST.'/admin/games/15/assignments/99999/result')->assertStatus(422)->assertExactJson(['status' => 0, 'msg' => '資料不存在']);
        $events = DB::table('ppb_schedule_events')->where('event', 'pick.result_toggled')->count();
        DB::statement("CREATE TRIGGER fail_toggle_audit BEFORE INSERT ON ppb_schedule_events WHEN NEW.event = 'pick.result_toggled' BEGIN SELECT RAISE(ABORT, 'audit down'); END");
        $this->postJson($url)->assertStatus(500)->assertExactJson(['status' => 0, 'msg' => '更新失敗']);
        DB::statement('DROP TRIGGER fail_toggle_audit');
        // P0: audit insert failure rolls back the result row and its revision.
        self::assertSame(0, DB::table('ppb_pick_results')->count());
        self::assertSame($events, DB::table('ppb_schedule_events')->where('event', 'pick.result_toggled')->count());
        $this->postJson($url)->assertOk()->assertJsonPath('is_win', 2);
    }

    public function test_unsettled_fallback_uses_local_snapshot(): void
    {
        $this->app->bind(LegacyReader::class,fn()=>throw new \RuntimeException('offline'));

        // Codex P0 / M2: when the old-site read fails, the controller answers from localSnapshot().
        $this->actor(['schedules.view']);
        $mock = Mockery::mock(\App\Services\Ppb\LegacyUnsettledCount::class);
        $mock->shouldReceive('snapshot')->once()->andThrow(new \RuntimeException('old site down'));
        $mock->shouldReceive('localSnapshot')->once()->andReturn(['count' => 3, 'games' => []]);
        $this->app->instance(\App\Services\Ppb\LegacyUnsettledCount::class, $mock);
        $this->getJson(self::HOST.'/admin/games/unsettled-count')->assertOk()->assertExactJson(['count' => 3, 'games' => []]);
    }

    public function test_c2_deleting_an_absence_clears_the_marker_when_substitute_b_has_no_manuscript(): void
    {
        // ADM:626-633 clears is_substitute on the pick regardless of content; B without a manuscript row has nothing to waive.
        $this->actor(['schedules.view', 'schedules.manage', 'evaluations.view', 'evaluations.manage']);
        DB::table('ppb_analysts')->insert([['id' => 9, 'name' => 'OriginalA'], ['id' => 10, 'name' => 'SubstituteB']]);
        DB::table('ppb_games')->insert(['id' => 7, 'game_type' => 1, 'game_number' => 66, 'status' => 'scheduled', 'matchup_text' => 'Away@Home', 'recommended_at' => '2026-11-01 00:00:00']);
        DB::table('ppb_assignments')->insert(['id' => 8, 'game_id' => 7, 'kind' => 'pick', 'slot_no' => 1, 'status' => 'active', 'original_analyst_id' => 9, 'current_analyst_id' => 10]);
        Schema::create('ppb_substitutions', function (Blueprint $t) { $t->increments('id'); $t->integer('assignment_id'); });
        DB::table('ppb_substitutions')->insert(['assignment_id' => 8]);
        Schema::create('ppb_line_manuscript_states', function (Blueprint $t) { $t->integer('assignment_id'); $t->integer('legacy_source_pick_id')->nullable(); $t->integer('source_analyst_id')->nullable(); $t->string('content_sha256')->nullable(); $t->boolean('open_substitute'); });
        DB::table('ppb_evaluation_attendance')->insert(['subject_type' => 'v2', 'subject_id' => 9, 'game_id' => 7, 'attendance_status' => 2]);
        $manuscripts = app(\App\Services\Ppb\Line\AssignmentManuscripts::class);
        $portal = fn () => collect(app(\App\Services\Ppb\Line\AnalystPortal::class)->picks(10, '2026-11', 'schedule'))->firstWhere('pick_id', 8);
        self::assertSame(0, DB::table('ppb_submissions')->where('game_id', 7)->count());
        self::assertSame('OriginalA', $manuscripts->forGame(7)['pick:1']['substitute_label']);
        $this->get(self::HOST.'/admin/games?match_no=G66')->assertOk()->assertSee('代OriginalA', false);
        $this->get(self::HOST.'/analysts/rotation?match_date=2026-11-01')->assertOk()->assertSee('代OriginalA', false);
        $this->travelTo(CarbonImmutable::parse('2026-11-01 00:30:00', 'UTC'));
        self::assertSame(1, $portal()['is_substitute']);
        $published = fn () => app(\App\Services\Ppb\Line\ExpertPublisher::class)->payload(\App\Models\PpbGame::find(7));
        $before = $published();

        $payload = ['source' => 'v2', 'subject_type' => 'v2', 'subject_id' => 9, 'game_id' => 7, 'request_id' => (string) Str::uuid()];
        $this->postJson(self::ATTENDANCE_DELETE, $payload)->assertOk()->assertJsonPath('status', 1);
        $this->postJson(self::ATTENDANCE_DELETE, $payload)->assertOk()->assertJsonPath('status', 1);
        $this->assertDatabaseCount('ppb_attendance_waivers', 0);
        self::assertSame(1, DB::table('ppb_schedule_events')->where('event', 'attendance.substitute_cleared')->count());

        self::assertNull($manuscripts->forGame(7)['pick:1']['substitute_label']);
        self::assertSame(0, $portal()['is_substitute']);
        $this->get(self::HOST.'/admin/games?match_no=G66')->assertOk()->assertDontSee('代OriginalA', false);
        $this->get(self::HOST.'/analysts/rotation?match_date=2026-11-01')->assertOk()->assertDontSee('代OriginalA', false);
        $assignment = DB::table('ppb_assignments')->where('id', 8)->first();
        self::assertSame([10, 9], [(int) $assignment->current_analyst_id, (int) $assignment->original_analyst_id]);

        // A later substitution on the same slot is a new marker and is shown again.
        DB::table('ppb_substitutions')->insert(['assignment_id' => 8]);
        self::assertSame('OriginalA', $manuscripts->forGame(7)['pick:1']['substitute_label']);
    }

    public function test_socket_offline_local_http_writes_and_rebuild(): void
    {
        $this->app->bind(LegacyReader::class,fn()=>throw new \RuntimeException('socket offline'));
        $this->actor(['schedules.view','schedules.manage','evaluations.view','evaluations.manage','accounts.manage']);
        $this->batch3bLock();
        $assignment = $this->seedArchive();
        (require database_path('migrations/2026_12_15_000028_create_ppb_public_analyst_ids.php'))->up();
        Schema::table('ppb_analysts',fn($t)=>$t->integer('account_id')->nullable());
        Schema::table('ppb_analysts',fn($t)=>$t->text('internal_notes')->nullable());
        Schema::table('ppb_evaluation_attendance',fn($t)=>$t->integer('legacy_record_id')->nullable());
        Schema::table('ppb_legacy_pick_contents',fn($t)=>$t->dateTime('legacy_recommended_time')->nullable());
        Schema::create('ppb_substitutions',fn($t)=>$t->integer('assignment_id'));
        Schema::create('ppb_line_manuscript_states',function($t){
            $t->integer('assignment_id');$t->integer('source_analyst_id')->nullable();$t->integer('legacy_source_pick_id')->nullable();
            $t->boolean('open_substitute');$t->string('content_sha256')->nullable();
        });
        DB::table('ppb_evaluation_attendance')->insert(['subject_type'=>'legacy','subject_id'=>4,'game_id'=>15,'attendance_status'=>1,'legacy_record_id'=>88]);
        foreach (['/admin/analyst-list/page','/admin/rating/index/page','/admin/rating/salary/page','/admin/evaluations/legacy/4',
            '/admin/schedule/attendance/page','/analysts/performance','/analysts/performance/months','/analysts/performance/data',
            '/eveonline_AdminSchedule_analyststatsLiff.html?id=4'] as $path) {
            $response=$this->get(self::HOST.$path)->assertOk()->assertDontSeeText('舊系統出缺勤暫時無法讀取')->assertDontSeeText('讀取失敗');
            if (str_starts_with($path,'/analysts/performance/')) $response->assertJsonPath('code',1);
        }
        DB::table('ppb_legacy_pick_contents')->where('source_pick_id',9001)->update(['legacy_recommended_time'=>'2026-10-31 23:59:59']);
        $rating=$this->getJson(self::HOST."/admin/games/15/assignments/$assignment/rating")->assertOk()
            ->assertJsonPath('pick._source_id',9001)->assertJsonPath('month','2026-10')->json();
        $scores=array_combine(LegacyScheduleCalculator::RATING_FIELDS,[60,60,60,20,20,20,20,10,0]);
        $this->postJson(self::HOST.$rating['save_url'],$scores+['month'=>$rating['month'],'operation'=>'rate',
            'schedule_scope'=>'rating','source_type'=>'legacy','source_id'=>9001,'revision'=>$rating['revision'],
            'source_sha256'=>$rating['source_sha256'],'request_id'=>(string)Str::uuid()])->assertOk();
        $this->assertDatabaseHas('ppb_evaluation_ratings',['source_type'=>'legacy','source_id'=>9001,'month'=>'2026-10']);
        $receipt=$this->getJson(self::HOST.'/admin/schedule/videos/receipt/legacy/4?month=2026-11')->assertOk()->json();
        $this->postJson(self::HOST.$receipt['save_url'],$receipt+['request_id'=>(string)Str::uuid(),'month'=>'2026-11','operation'=>'input',
            'schedule_scope'=>'video','input_kind'=>'video','scheduled_at'=>'2026-11-20T12:30','guest_1'=>'legacy:4','cancelled'=>false])
            ->assertOk()->assertJsonPath('revision',1);
        $this->assertDatabaseHas('ppb_evaluation_videos',['guest_1'=>'legacy:4']);
        $delete=['source'=>'legacy','legacy_record_id'=>88,'request_id'=>(string)Str::uuid()];
        foreach ([1,2] as $_) $this->postJson(self::ATTENDANCE_DELETE,$delete)->assertOk()->assertJsonPath('status',1);
        $this->assertDatabaseCount('ppb_evaluation_attendance',0);
        self::assertSame(1,app(\App\Services\Ppb\Evaluation\MonthlyRatingRebuild::class)->run('2026-12',71)['success']);
        $this->artisan('ppb:rating-export',['--months'=>'2026-11'])->assertSuccessful();
        $this->postJson(self::HOST.'/admin/analysts',['name'=>'New analyst','status'=>'active','user_type'=>0])->assertRedirect();
        $this->assertDatabaseHas('ppb_public_analyst_ids',['subject_type'=>'v2','subject_id'=>12,'public_id'=>5]);
    }

    public function test_game_list_scans_foreign_keys_once_and_blocks_only_referenced_games(): void
    {
        $this->cancellationReadFixtureSchema();
        $this->actor(['schedules.view','schedules.manage']);
        Schema::create('ppb_test_score_refs', function (Blueprint $t) {
            $t->foreignId('submission_id')->constrained('ppb_submissions');
        });
        foreach ([700,701,702] as $id) {
            PpbGame::unguarded(fn()=>PpbGame::create(['id'=>$id,'month_key'=>'2026-11','game_type'=>1,
                'game_number'=>$id,'active_number'=>$id,'status'=>'scheduled','recommended_at'=>'2026-11-01 03:00:00']));
            DB::table('ppb_submissions')->insert(['id'=>$id,'game_id'=>$id,'kind'=>'pick','status'=>'submitted']);
        }
        DB::table('ppb_test_score_refs')->insert(['submission_id'=>701]);
        DB::enableQueryLog();
        $this->get(self::HOST.'/admin/games')->assertOk()->assertSee('id="delete-game-700"',false)
            ->assertDontSee('id="delete-game-701"',false)->assertSee('id="delete-game-702"',false)
            ->assertSee('稿件有評鑑或評分 FK 參照');
        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();
        self::assertCount(1, $queries->filter(fn ($sql) => str_contains($sql,'foreign_key_list') && str_contains($sql,'ppb_test_score_refs')));
        self::assertCount(1, $queries->filter(fn ($sql) => str_contains($sql,'from "ppb_test_score_refs"')));
    }

    public function test_shift_offer_controls_require_management_line_and_an_available_seat(): void
    {
        $this->actor(['schedules.view','schedules.manage']);
        config(['ppb_line.enabled'=>true]);
        (require database_path('migrations/2026_12_06_000021_create_ppb_line_manuscript_states.php'))->up();
        (require database_path('migrations/2026_12_30_000046_add_score_profile_to_manuscript_states.php'))->up();
        Schema::create('ppb_substitutions',fn($t)=>$t->integer('assignment_id'));
        $this->seedArchive();
        DB::table('ppb_submissions')->delete();
        DB::table('ppb_legacy_pick_contents')->delete();
        DB::table('ppb_assignments')->insert(['id'=>22,'game_id'=>15,'kind'=>'bonus','slot_no'=>1,
            'original_analyst_id'=>11,'current_analyst_id'=>11]);
        DB::table('ppb_line_manuscript_states')->insert(['assignment_id'=>22,'open_substitute'=>1]);
        $url=self::HOST.'/admin/games?match_no=G15';
        $page=$this->get($url)->assertOk()->assertSee('title="點擊開放代班">推薦＋短文',false)
            ->assertSee('title="點擊取消開放代班">BONUS',false)->assertSee('ppb-shift-label-bonus ppb-shift-label-substitute',false);
        self::assertSame(2,substr_count($page->getContent(),'data-offer-url="'));
        $this->actor(['schedules.view']);
        $this->get($url)->assertOk()->assertDontSee('data-offer-url="',false)->assertSee('ppb-shift-label-bonus ppb-shift-label-substitute',false);
        $this->actor(['schedules.view','schedules.manage']);
        config(['ppb_line.enabled'=>false]);
        $this->get($url)->assertOk()->assertDontSee('data-offer-url="',false);
        config(['ppb_line.enabled'=>true]);
        DB::table('ppb_submissions')->insert(['game_id'=>15,'kind'=>'pick','status'=>'legacy_imported','submitted_analyst_id'=>11,'analysis_text'=>'既有分析']);
        $this->get($url)->assertOk()->assertDontSee('title="點擊開放代班"',false)->assertSee('title="點擊取消開放代班"',false);
        DB::table('ppb_games')->update(['wp_locked_at'=>now()]);
        $this->get($url)->assertOk()->assertDontSee('data-offer-url="',false);
    }
    public function test_substitute_pay_starts_in_december_and_matches_sheet_details_and_labor_amount(): void
    {
        $this->actor(['schedules.view', 'evaluations.view']);
        $this->pickResultsTable();
        $this->travelTo(CarbonImmutable::parse('2027-01-01', 'Asia/Taipei'));
        DB::table('ppb_analysts')->insert([
            ['id'=>11, 'name'=>'原負責人'], ['id'=>7, 'name'=>'饒爸'], ['id'=>18, 'name'=>'潔西'],
        ]);
        Schema::table('ppb_evaluation_ratings', fn ($t) => $t->integer('rating_level')->nullable());
        DB::table('ppb_evaluation_ratings')->insert(array_fill_keys(LegacyScheduleCalculator::RATING_FIELDS, 0) + [
            'subject_type'=>'v2', 'subject_id'=>7, 'source_type'=>'monthly', 'source_id'=>7,
            'month'=>'2026-12', 'rating_level'=>3, 'revision'=>1, 'actor_id'=>71, 'source_sha256'=>str_repeat('a', 64),
        ]);
        Schema::create('ppb_substitutions', function (Blueprint $t) {
            $t->id();
            $t->integer('assignment_id');
            $t->integer('from_analyst_id');
            $t->integer('to_analyst_id');
            $t->integer('performed_by_account_id')->nullable();
            $t->string('reason');
        });
        // Local December starts at 16:00 UTC on Nov 30. Auto-drafts are submitted by analyst 18.
        foreach ([
            1=>[7, 'pick', 1, 1], 2=>[7, 'pick', 1, 1], 3=>[7, 'pick', 1, 1],
            4=>[7, 'pick', 1, 1], 5=>[7, 'pick', 2, 2], 6=>[7, 'bonus', 2, 1],
            7=>[18, 'pick', 1, 1], 8=>[7, 'pick', 1, 0], 9=>[7, 'bonus', 1, 2], 10=>[7, 'pick', 1, 1],
        ] as $id => [$author, $kind, $market, $result]) {
            DB::table('ppb_games')->insert([
                'id'=>$id, 'game_number'=>$id, 'game_type'=>1, 'market_type'=>$market,
                'recommended_at'=>$id === 1 ? '2026-11-30 15:59:59' : sprintf('2026-11-30 16:00:%02d', $id),
            ]);
            DB::table('ppb_assignments')->insert(['id'=>$id, 'game_id'=>$id, 'kind'=>$kind, 'slot_no'=>1,
                'original_analyst_id'=>11, 'current_analyst_id'=>$author]);
            DB::table('ppb_substitutions')->insert([
                'assignment_id'=>$id, 'from_analyst_id'=>11, 'to_analyst_id'=>$author,
                'reason'=>$author === 18 ? \App\Services\Ppb\Line\AnalystPortal::AUTO_REASON : 'LINE 開放代班上傳',
            ]);
            $this->submitUnsettledSlot($id);
            DB::table('ppb_pick_results')->insert(['source_type'=>'assignment', 'source_id'=>$id,
                'game_id'=>$id, 'result_state'=>$result]);
        }

        $details = self::HOST.'/admin/rating/details/short?analyst_id=v2:';
        $this->getJson($details.'7&month=2026-11')->assertOk()->assertJsonPath('totalPay', 0)->assertJsonCount(0, 'rows');
        $this->getJson($details.'11&month=2026-12')->assertOk()->assertJsonPath('totalPay', 0)->assertJsonCount(0, 'rows');
        $this->getJson($details.'18&month=2026-12')->assertOk()->assertJsonPath('totalPay', 100)
            ->assertJsonPath('rows.0.gameNo', 'G7（代班）');
        $rows = $this->getJson($details.'7&month=2026-12')->assertOk()->assertJsonPath('totalPay', 600)
            ->assertJsonPath('rows.4.gameNo', 'G6 BONUS（代班）')->json('rows');
        self::assertSame([120,120,120,70,50,0,120], array_column($rows, 'pay'));

        $sheet = $this->get(self::HOST.'/admin/rating/salary/page?month=2026-12&category=sheet')->assertOk()->viewData('sheet');
        $people = array_column($sheet['groups']['分析師'], null, 'name');
        self::assertSame(700, $sheet['grand']['短文分析']);
        self::assertSame(0, $people['原負責人']['values']['短文分析']);
        self::assertLessThan(0, $people['原負責人']['values']['曠職']);
        self::assertSame(600, $people['饒爸']['total']);
        self::assertSame(100, $people['潔西']['total']);
        $template = app(\App\Services\Ppb\Labor\SalaryRewardTemplate::class);
        foreach ([7=>'饒爸', 18=>'潔西'] as $id=>$name) {
            $data = app(\App\Services\Ppb\Labor\SalaryRewardData::class)->build($id, '2026-12')['data'];
            self::assertSame($people[$name]['total'], $template->grandTotal($data));
            self::assertSame($people[$name]['total'], $template->laborTotal($data));
        }
    }

    public function test_salary_reward_pdf_uses_existing_local_pay_selection_and_all_rate_details_without_legacy_calls():void
    {
        $this->seedArchive();
        $this->travelTo(CarbonImmutable::parse('2026-12-25 12:00:00','Asia/Taipei'));
        $subjects=app(EvaluationSubjects::class);$subject=$subjects->get('legacy',4);
        $snapshot=app(\App\Services\Ppb\Labor\SalaryRewardData::class)->build((int)$subject['native_id']);
        self::assertSame('2026-11',$snapshot['month']);
        $report=app(EvaluationService::class)->loadLocal($subject,'2026-11',null,true);
        $sections=$snapshot['data']['sections'];
        self::assertSame($report['current']['salary']['short'],array_sum(array_column($sections[0]['rows'],'base_fee'))+array_sum(array_column($sections[0]['rows'],'win_bonus')));
        self::assertSame($report['current']['salary']['long'],array_sum(array_column($sections[1]['rows'],'long_fee')));
        self::assertSame($report['current']['salary']['video'],array_sum(array_column($sections[2]['rows'],'video_fee')));
        self::assertSame($report['current']['salary']['late']+$report['current']['salary']['absent'],array_sum(array_column($sections[3]['rows'],'deduct_fee')));
        self::assertSame((int)$report['current']['rating']['total_score'],$snapshot['notice']['score']);
        self::assertSame(0,DB::table('ppb_evaluation_events')->count());
    }

    public function test_reward_pdf_long_fee_counts_an_assigned_native_long_slot_even_before_upload_source_has_no_content_filter():void
    {
        $this->seedArchive();$this->travelTo(CarbonImmutable::parse('2026-12-25 12:00:00','Asia/Taipei'));
        DB::table('ppb_assignments')->insert(['id'=>99,'game_id'=>15,'kind'=>'long','slot_no'=>1,'status'=>'active','original_analyst_id'=>11,'current_analyst_id'=>11]);
        $snapshot=app(\App\Services\Ppb\Labor\SalaryRewardData::class)->build(11);
        self::assertCount(1,$snapshot['data']['sections'][1]['rows']);
        self::assertSame(400,$snapshot['data']['sections'][1]['rows'][0]['long_fee']);
        // Existing salary page is outside this change; the PDF alone follows the supplied controller.
        $subject=app(EvaluationSubjects::class)->get('legacy',4);
        self::assertSame(0,app(EvaluationService::class)->loadLocal($subject,'2026-11')['current']['salary']['long']);
    }

    public function test_single_reward_document_accepts_an_existing_profile_outside_the_batch_roster_as_in_source():void
    {
        PpbAnalyst::unguarded(fn()=>PpbAnalyst::create(['id'=>7,'name'=>'Synthetic profile','user_type'=>2,'status'=>'active']));
        $this->travelTo(CarbonImmutable::parse('2026-12-25 12:00:00','Asia/Taipei'));
        $snapshot=app(\App\Services\Ppb\Labor\SalaryRewardData::class)->build(7);
        self::assertSame('2026-11',$snapshot['month']);
        foreach($snapshot['data']['sections'] as $section)self::assertSame([],$section['rows']);
        self::assertSame(60,$snapshot['notice']['score']);
    }

}
