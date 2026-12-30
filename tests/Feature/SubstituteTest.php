<?php

namespace Tests\Feature;

use App\Models\PpbGame;
use App\Services\Ppb\Line\ExpertPublisher;
use App\Services\Ppb\Substitute\Drafts;
use App\Services\Ppb\Substitute\Form;
use App\Services\Ppb\Substitute\Markets;
use App\Services\Ppb\Substitute\Writer;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

class SubstituteTest extends TestCase
{
    use LineBusinessFixture;

    private function group(int $level): string
    {
        return 'C'.str_repeat((string) $level, 32);
    }

    private function batch(int $hour, string $kind = 'pick', ?callable $line = null, ?callable $wp = null): void
    {
        $time = CarbonImmutable::parse("2026-12-31 $hour:00", 'Asia/Taipei');
        $this->travelTo($time);
        DB::table('ppb_games')->update(['recommended_at' => $time->utc()]);
        DB::table('ppb_assignments')->where('id', 3)->update(['kind' => $kind]);
        DB::table('ppb_analysts')->where('id', 7)->update(['line_id' => 'U'.str_repeat('a', 32)]);
        DB::statement('DROP TABLE ppb_line_bindings');
        config(['ppb_line.mode' => 'production', 'ppb_line.provider_id' => '200', 'ppb_line.channel_id' => '201',
            'ppb_line.reminder_groups' => ['level_0' => $this->group(0), 'level_1' => $this->group(1)],
            'ppb_line.webhook_enabled' => true, 'ppb_line.messaging_send_enabled' => true,
            'ppb_line.messaging_channel_id' => '202', 'ppb_line.production_messaging_channel_id' => '202',
            'ppb_line.messaging_api_token' => 'synthetic', 'ppb_line.wp_publish_enabled' => true,
            'ppb_line.wp_expert_rest_base' => 'expert', 'ppb_line.wp_site' => 'https://csdatw.com',
            'ppb_line.wp_user' => 'synthetic', 'ppb_line.wp_app_password' => 'synthetic']);
        $this->withSession(['ppb_line_identity' => $this->lineIdentity()]);
        $nextId = 321;
        Http::fake(function ($r) use ($line, $wp, &$nextId) {
            if ($wp && str_contains($r->url(), 'csdatw.com')) return $wp($r);
            if (str_contains($r->url(), 'api.line.me')) {
                return $line ? $line($r) : Http::response([]);
            }
            if (str_contains($r->url(), '/acf/')) {
                return Http::response([]);
            }
            if (str_ends_with($r->url(), '/wp/v2/expert')) {
                return Http::response(['id' => $nextId++], 201);
            }
            if (str_contains($r->url(), 'csdatw.com')) {
                return Http::response([]);
            }

            return $this->gpt($r);
        });
    }

    private function messages(): array
    {
        return Http::recorded(fn ($r) => str_contains($r->url(), 'api.line.me'))->map(function ($pair) {
            self::assertSame($this->group(0), $pair[0]['to']);

            return $pair[0]['messages'][0]['text'];
        })->values()->all();
    }

    public static function batches(): array
    {
        return [[11, 'pick'], [16, 'bonus']];
    }

    #[DataProvider('batches')]
    public function test_taipei_stages_record_absence_and_transfer_ownership_before_publication(int $hour, string $kind): void
    {
        $this->batch($hour, $kind);
        $this->travel(-30)->minutes();
        $this->artisan('ppb:record-late')->assertSuccessful();
        $prefix = "G1 洛杉磯湖人 @ 明尼蘇達灰狼\n推薦+短文 Synthetic 7\n\n提醒您，以上人員尚未上傳!\n";
        $expected = [$prefix."🆘請於時限前{$hour}點前 盡速上傳!"];
        self::assertSame($expected, $this->messages());
        $this->assertDatabaseCount('ppb_evaluation_attendance', 0);
        $this->travel(45)->minutes();
        $this->artisan('ppb:record-late')->assertSuccessful();
        $expected[] = $prefix.'🆘已遲到，請盡快上稿，逾期未上稿將記曠職並安排代班人員上稿。';
        self::assertSame($expected, $this->messages());
        Http::assertSentCount(2);
        self::assertFalse(Cache::has('ppb:prepared:1'));
        $this->assertDatabaseHas('ppb_evaluation_attendance', ['subject_id' => 7, 'attendance_status' => 1]);
        self::assertTrue($this->get('https://v2.csdatw.xyz/liff/upload')->assertOk()->viewData('picks')[0]['editable']);
        $this->travel(15)->minutes();
        $this->artisan('ppb:record-late')->expectsOutputToContain('ready=1 failed=0')->assertSuccessful();
        $expected[] = $prefix.'🆘已記曠職，請聯繫排班人員確認後續安排。';
        self::assertSame($expected, $this->messages());
        $this->assertDatabaseHas('ppb_evaluation_attendance', ['subject_id' => 7, 'attendance_status' => 2, 'revision' => 2]);
        $this->artisan('ppb:record-late')->assertSuccessful();
        self::assertSame($expected, $this->messages());
        self::assertCount(1, Http::recorded(fn ($r) => str_ends_with($r->url(), '/acf/v3/expert/321')));
        $this->travel(2)->minutes();
        $this->get('https://v2.csdatw.xyz/liff/upload')->assertOk()->assertDontSee('上稿已鎖定')
            ->assertDontSee('value="3"', false);
        $name = $kind === 'pick' ? '分析師1' : '分析師Bonus';
        $photo = $kind === 'pick' ? '分析師1照片' : '分析師bonus照片';
        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/acf/v3/expert/321') && $r['fields'][$name] === '潔西' && $r['fields'][$photo] === '15950');
        DB::table('ppb_analysts')->where('id', 18)->update(['name' => '新署名', 'wp_photo' => '123']);
        $fields = app(ExpertPublisher::class)->payload(PpbGame::find(1))['fields'];
        self::assertSame('新署名', $fields[$name]);
        self::assertSame('123', $fields[$photo]);
        DB::table('ppb_analysts')->where('id', 18)->update(['wp_photo' => ' ']);
        self::assertSame('15950', app(ExpertPublisher::class)->payload(PpbGame::find(1))['fields'][$photo]);
        $this->postJson('https://v2.csdatw.xyz/liff/upload/autosave', ['revision_token'=>$this->token(3),'pick_id'=>3,'recommend_pick'=>'主勝','short_analysis'=>'自動存'])->assertNotFound();
        $this->sendManuscript(3)->assertNotFound();
        $this->sendMessageManuscript(3, false, ['short_analysis'=>'私訊補稿'])->assertNotFound();
        $this->assertDatabaseHas('ppb_substitutions', ['assignment_id'=>3,'from_analyst_id'=>7,'to_analyst_id'=>18]);
        $this->assertDatabaseHas('ppb_submissions', ['assignment_id'=>3,'submitted_analyst_id'=>18,'status'=>'submitted']);
        $this->assertDatabaseHas('ppb_evaluation_attendance', ['subject_id'=>7, 'attendance_status'=>2, 'revision'=>2]);
    }

    private function missingInBothGroups(): void
    {
        DB::table('ppb_analysts')->where('id', 8)->update(['analyst_level' => 1, 'line_id' => null]);
        DB::table('ppb_submissions')->where('id', 2)->update(['analysis_text' => null, 'recommend_pick' => null]);
    }

    public function test_group_rosters_use_real_names_without_bindings_and_deduplicate_only_within_a_game(): void
    {
        $this->batch(11);
        $this->missingInBothGroups();
        DB::table('ppb_analysts')->where('id', 7)->update(['name' => '新銳甲', 'display_name' => 'Alias', 'line_id' => null]);
        DB::table('ppb_analysts')->where('id', 18)->update(['analyst_level' => 0]);
        DB::table('ppb_submissions')->where('id', 1)->update(['analysis_text' => '', 'recommend_pick' => '']);
        $second = (array) DB::table('ppb_games')->first();
        DB::table('ppb_games')->insert(['id' => 2, 'matchup_text' => '另一場', 'active_number' => null] + $second);
        foreach ([[1, 18], [2, 7]] as [$game, $analyst]) {
            DB::table('ppb_assignments')->insert(['game_id' => $game, 'kind' => 'bonus', 'slot_no' => 1,
                'current_analyst_id' => $analyst, 'original_analyst_id' => $analyst, 'status' => 'active']);
        }
        $this->travel(-30)->minutes();
        $this->artisan('ppb:record-late')->assertSuccessful();
        $this->artisan('ppb:record-late')->assertSuccessful();
        Http::assertSentCount(2);
        $end = "\n\n提醒您，以上人員尚未上傳!\n🆘請於時限前11點前 盡速上傳!";
        foreach ([
            0 => "G1 洛杉磯湖人 @ 明尼蘇達灰狼\n推薦+短文 新銳甲\n推薦+短文 潔西\n\nG1 另一場\n推薦+短文 新銳甲",
            1 => "G1 洛杉磯湖人 @ 明尼蘇達灰狼\n推薦+短文 Synthetic 8",
        ] as $level => $roster) {
            Http::assertSent(fn ($r) => $r->url() === 'https://api.line.me/v2/bot/message/push'
                && $r['to'] === $this->group($level) && $r['messages'] === [['type' => 'text', 'text' => $roster.$end]]);
        }
        $this->assertDatabaseCount('ppb_evaluation_attendance', 0);
    }

    public static function lineFailures(): array
    {
        return [[0, 400], [1, 401], [0, 429], [1, 500], [0, 302], [1, null]];
    }

    #[DataProvider('lineFailures')]
    public function test_only_failed_group_retries_without_blocking_attendance_substitute_or_wp(int $failed, ?int $status): void
    {
        $attempts = [0, 0];
        $this->batch(16, 'pick', function ($request) use (&$attempts, $failed, $status) {
            $level = array_search($request['to'], [$this->group(0), $this->group(1)], true);
            ++$attempts[$level];
            if ($level === $failed && $attempts[$level] === 1) {
                if ($status === null) throw new \RuntimeException('synthetic network failure');
                return Http::response([], $status);
            }
            return Http::response([], 202);
        });
        $this->missingInBothGroups();
        $this->travel(30)->minutes();
        $this->artisan('ppb:record-late')->expectsOutputToContain("level_$failed 發送未獲受理")->assertFailed();
        self::assertSame([1, 1], $attempts);
        foreach ([7, 8] as $id) {
            $this->assertDatabaseHas('ppb_evaluation_attendance', ['subject_id' => $id, 'attendance_status' => 2]);
        }
        self::assertTrue(Cache::has('ppb:prepared:1'));
        $this->artisan('ppb:record-late')->assertSuccessful();
        $this->artisan('ppb:record-late')->assertSuccessful();
        self::assertSame($failed === 0 ? [2, 1] : [1, 2], $attempts);
        self::assertCount(1, Http::recorded(fn ($r) => str_ends_with($r->url(), '/acf/v3/expert/321')));
        self::assertSame(2, DB::table('ppb_schedule_events')->where('event', 'absence.recorded')->count());
    }

    public function test_missing_invalid_or_shared_group_never_falls_back_to_a_personal_push(): void
    {
        $this->batch(11);
        $this->travel(15)->minutes();
        foreach ([null, '', 'U'.str_repeat('a', 32), 'C_invalid', $this->group(1)] as $bad) {
            config(['ppb_line.reminder_groups.level_0' => $bad]);
            $this->artisan('ppb:record-late')->expectsOutputToContain('level_0 群組設定無效')->assertFailed();
        }
        Http::assertNothingSent();
        $this->assertDatabaseHas('ppb_evaluation_attendance', ['subject_id' => 7, 'attendance_status' => 1]);
        config(['ppb_line.reminder_groups.level_0' => $this->group(0)]);
        $this->artisan('ppb:record-late')->assertSuccessful();
        self::assertCount(1, $this->messages());
    }

    public function test_a_missing_group_does_not_block_the_other_and_the_repaired_group_can_retry(): void
    {
        $this->batch(16);
        $this->missingInBothGroups();
        $this->travel(15)->minutes();
        config(['ppb_line.reminder_groups.level_1' => '']);
        $this->artisan('ppb:record-late')->expectsOutputToContain('level_1 群組設定無效')->assertFailed();
        self::assertCount(1, $this->messages());
        config(['ppb_line.reminder_groups.level_1' => $this->group(1)]);
        $this->artisan('ppb:record-late')->assertSuccessful();
        Http::assertSentCount(2);
        Http::assertSent(fn ($r) => $r['to'] === $this->group(1)
            && str_contains($r['messages'][0]['text'], 'Synthetic 8')
            && str_contains($r['messages'][0]['text'], '已遲到'));
    }

    public function test_test_mode_cannot_push_to_reminder_groups_even_with_test_messaging_enabled(): void
    {
        $this->batch(11);
        config(['ppb_line.mode' => 'test', 'ppb_line.provider_id' => '100',
            'ppb_line.channel_id' => '101', 'ppb_line.messaging_channel_id' => '102']);
        $this->travel(-30)->minutes();
        $this->artisan('ppb:record-late')->assertSuccessful();
        Http::assertNothingSent();
    }

    public function test_disabled_delivery_and_in_flight_lock_do_not_mark_a_group_sent(): void
    {
        $this->batch(11);
        $this->travel(-30)->minutes();
        config(['ppb_line.messaging_send_enabled' => false]);
        $this->artisan('ppb:record-late')->assertFailed();
        config(['ppb_line.messaging_send_enabled' => true]);
        Cache::lock('ppb:deadline:2026123111:0:line:level_0:lock', 60)->get(function () {
            $this->artisan('ppb:record-late')->assertFailed();
        });
        Http::assertNothingSent();
        $this->artisan('ppb:record-late')->assertSuccessful();
        self::assertCount(1, $this->messages());
    }

    #[DataProvider('batches')]
    public function test_grace_period_submission_keeps_only_late(int $hour, string $kind): void
    {
        $this->batch($hour, $kind);
        config(['ppb_line.gpt_api_key' => '', 'ppb_line.wp_publish_enabled' => false]);
        $this->travel(15)->minutes();
        $this->artisan('ppb:record-late')->assertSuccessful();
        $this->travel(14)->minutes();
        $this->artisan('ppb:record-late')->assertSuccessful();
        $this->sendManuscript(3)->assertOk();
        $this->travel(1)->minute();
        $this->artisan('ppb:record-late')->assertSuccessful();
        $this->assertDatabaseHas('ppb_evaluation_attendance', ['subject_id' => 7, 'attendance_status' => 1, 'revision' => 1]);
        self::assertFalse(Cache::has('ppb:prepared:1'));
        self::assertCount(1, $this->messages());
    }

    public function test_old_times_cancelled_started_outside_and_complete_are_silent(): void
    {
        $this->batch(11);
        foreach (['10:00', '11:00', '15:00', '16:00'] as $time) {
            $this->travelTo(CarbonImmutable::parse('2026-12-31 '.$time, 'Asia/Taipei'));
            DB::table('ppb_games')->update(['recommended_at' => now('UTC')]);
            $this->artisan('ppb:record-late')->assertSuccessful();
        }
        foreach (['10:30', '11:15', '11:30'] as $time) {
            $this->travelTo(CarbonImmutable::parse('2026-12-31 '.$time, 'Asia/Taipei'));
            foreach ([['status' => 'cancelled'], ['starts_at' => now('UTC')], ['recommended_at' => '2026-12-31 04:30:01']] as $changes) {
                DB::table('ppb_games')->update($changes + ['recommended_at' => '2026-12-31 03:00:00', 'status' => 'scheduled', 'starts_at' => null]);
                $this->artisan('ppb:record-late')->assertSuccessful();
            }
        }
        DB::table('ppb_games')->update(['recommended_at' => '2026-12-31 03:00:00']);
        DB::table('ppb_submissions')->insert(['assignment_id' => 3, 'game_id' => 1, 'kind' => 'pick', 'submitted_analyst_id' => 7, 'status' => 'submitted', 'analysis_text' => '完成', 'recommend_pick' => '推薦']);
        foreach (['10:30', '11:15', '11:30'] as $time) {
            $this->travelTo(CarbonImmutable::parse('2026-12-31 '.$time, 'Asia/Taipei'));
            $this->artisan('ppb:record-late')->assertSuccessful();
        }
        Http::assertNothingSent();
        $this->assertDatabaseCount('ppb_evaluation_attendance', 0);
    }

    public function test_multiple_missing_assignments_notify_once_and_blank_autosave_is_vacant(): void
    {
        $this->batch(11);
        DB::table('ppb_games')->update(['starts_at'=>now('UTC')->addHours(2)]);
        DB::table('ppb_submissions')->where('id', 1)->update(['recommend_pick' => null, 'analysis_text' => null]);
        $this->postJson('https://v2.csdatw.xyz/liff/upload/autosave', ['revision_token'=>$this->token(3),'pick_id' => 3, 'recommend_pick' => '', 'short_analysis' => ''])->assertOk();
        foreach ([-30, 45, 15] as $minutes) {
            $this->travel($minutes)->minutes();
            $this->artisan('ppb:record-late')->assertSuccessful();
            $this->artisan('ppb:record-late')->assertSuccessful();
        }
        self::assertCount(3, $this->messages());
        $this->assertDatabaseCount('ppb_evaluation_attendance', 1);
        self::assertSame(2, DB::table('ppb_schedule_events')->where('event', 'absence.recorded')->count());
        $this->sendManuscript(1, true)->assertOk();
        self::assertTrue(Cache::has('ppb:prepared:1'));
    }

    public function test_one_second_before_late_at_earliest_window_boundary_is_on_time(): void
    {
        $this->batch(11);
        config(['ppb_line.gpt_api_key' => '']);
        DB::table('ppb_games')->update(['recommended_at' => now('UTC')->subMinutes(90)]);
        $this->travel(899)->seconds();
        $this->sendManuscript(3)->assertOk();
        $this->travel(1)->second();
        $this->artisan('ppb:record-late')->assertSuccessful();
        $this->travel(15)->minutes();
        $this->artisan('ppb:record-late')->assertSuccessful();
        $this->assertDatabaseCount('ppb_evaluation_attendance', 0);
        Http::assertNothingSent();
    }

    private const BODY = '湖人這趟作客灰狼，兩邊實力接近，勝負很可能得等到最後才見分曉，看好湖人受讓過盤。';

    private const BONUS = '灰狼在主場迎戰湖人，開局有機會掌握主動權，支持灰狼拿下勝利。';

    protected function setUp(): void
    {
        parent::setUp();
        $this->businessDatabase();
        Http::preventStrayRequests();
        config(['cache.default' => 'array', 'ppb_schedule.jbot_token' => '', 'ppb_line.gpt_api_key' => 'test']);
        DB::statement('ALTER TABLE ppb_analysts ADD COLUMN analyst_level INTEGER');
        DB::statement('ALTER TABLE ppb_analysts ADD COLUMN wp_photo TEXT');
        DB::table('ppb_analysts')->insert(['id' => 18, 'name' => '潔西', 'status' => 'active', 'wp_photo' => '15950']);
        DB::statement('ALTER TABLE ppb_games ADD COLUMN fixture_id INTEGER');
        DB::statement('ALTER TABLE ppb_games ADD COLUMN league TEXT');
        DB::statement('ALTER TABLE ppb_games ADD COLUMN sport TEXT');
        DB::statement('CREATE TABLE ppb_sport_fixtures (id INTEGER PRIMARY KEY,starts_at DATETIME,sport TEXT,league TEXT,away_team TEXT,home_team TEXT)');
        DB::table('ppb_sport_fixtures')->insert(['id' => 1, 'starts_at' => '2027-01-02 01:00:00', 'sport' => '籃球', 'league' => '美國職籃', 'away_team' => '洛杉磯湖人', 'home_team' => '明尼蘇達灰狼']);
        DB::table('ppb_games')->update(['fixture_id' => 1, 'play_value' => '-2.5', 'matchup_text' => '洛杉磯湖人 @ 明尼蘇達灰狼', 'notes' => '{"lottery_no":"123"}']);
        DB::table('ppb_submissions')->where('kind', 'long')->update(['status'=>'submitted', 'submitted_at'=>now()]);
        DB::table('ppb_submissions')->where('id', 3)->delete();
    }

    private function answer(array $data)
    {
        return Http::response(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode($data)]]]]);
    }

    private ?string $draftBody = null;

    private function gpt($req)
    {
        $data = json_decode($req['messages'][1]['content'], true);
        if (isset($data['候選稿'])) {
            return $this->answer(['index' => 0, 'code' => 'OK']);
        }

        return $this->answer(['drafts' => [$this->draftBody ?? (str_contains($data['推薦方向'] ?? '', '不讓分') ? self::BONUS : self::BODY)]]);
    }

    public function test_preview_generates_a_fresh_pick_after_kickoff_without_writes_or_other_services(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-04', 'Asia/Taipei'));
        DB::table('ppb_sport_fixtures')->update(['away_team' => '休士頓火箭', 'home_team' => '金州勇士']);
        DB::table('ppb_games')->update(['matchup_text' => '休士頓火箭@金州勇士', 'play_value' => '+6.5']);
        DB::table('ppb_assignments')->where('id', 3)->update(['current_analyst_id' => 18]);
        DB::table('ppb_submissions')->insert([
            'game_id' => 1, 'assignment_id' => 3, 'kind' => 'pick', 'submitted_analyst_id' => 18,
            'status' => 'submitted', 'recommend_pick' => '推 全場讓分 金州勇士+6.5', 'analysis_text' => '舊稿',
        ]);
        $body = '勇士主場迎戰火箭，有機會靠熟悉的場地穩住節奏，將分差控制在可追範圍，看好勇士全場受讓。';
        $this->draftBody = $body;
        Http::fake(fn ($request) => $this->gpt($request));
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        $this->artisan('ppb:expert-recommend-preview --game=1')
            ->expectsOutput('推 全場讓分 金州勇士+6.5')->expectsOutput($body)->assertSuccessful();
        self::assertNotEmpty($queries);
        foreach ($queries as $query) {
            self::assertMatchesRegularExpression('/^select /i', $query);
        }
        self::assertFalse(Cache::has('ppb:prepared:1'));
        Http::assertSentCount(2);
        foreach (Http::recorded() as [$request]) {
            self::assertSame('https://api.openai.com/v1/chat/completions', $request->url());
            self::assertStringContainsString('禁寫對手優勢', $request['messages'][0]['content']);
            self::assertStringContainsString('勇士全場受讓', $request['messages'][1]['content']);
        }
    }

    public function test_preview_requires_a_game_and_never_substitutes_a_cached_draft_for_gpt(): void
    {
        Http::fake(['*' => Http::response([], 503)]);
        $this->artisan('ppb:expert-recommend-preview')->assertExitCode(2);
        $this->artisan('ppb:expert-recommend-preview --game=999')->assertExitCode(2);
        Http::assertNothingSent();
        $game = PpbGame::findOrFail(1);
        $drafts = app(Drafts::class);
        $seat = collect(app(ExpertPublisher::class)->picks($game))->firstWhere('id', 3);
        $key = $drafts->key($game, $drafts->context($game), $seat);
        $old = ['title' => '推湖人', 'body' => self::BODY, 'label' => '客隊'];
        Cache::put($key, $old);
        $this->artisan('ppb:expert-recommend-preview --game=1')
            ->expectsOutputToContain('GPT 試產失敗')->assertFailed();
        Http::assertSent(fn ($request) => $request->url() === 'https://api.openai.com/v1/chat/completions');
        self::assertSame($old, Cache::get($key));
    }

    public function test_relative_dates_never_reach_review_even_on_the_last_attempt(): void
    {
        $word = '';
        Http::fake(function ($request) use (&$word) {
            return $this->answer(['drafts' => [$word.self::BODY]]);
        });
        foreach (['今晚', '明晚', '今早', '明天', '昨天', '今日', '明日', '昨晚', '明 天'] as $word) {
            self::assertNull(app(Writer::class)->write(['away' => '湖人', 'home' => '灰狼',
                'sport' => '籃球', 'stats' => [], 'background' => [], 'pick' => '湖人受讓'], []));
        }
        Http::assertSentCount(27);
        foreach (Http::recorded() as [$request]) {
            self::assertStringNotContainsString('候選稿', $request['messages'][1]['content']);
        }
    }

    public function test_opposing_evidence_is_rejected_by_review_and_rewritten_even_in_basic_mode(): void
    {
        $round = 0;
        $bad = '火箭作客表現亮眼，進攻效率優異，勇士仍有主場之利，支持勇士全場受讓。';
        $good = '勇士在主場有機會掌握節奏，讓火箭難以拉開差距，看好勇士全場受讓。';
        Http::fake(function ($request) use (&$round, $bad, $good) {
            $data = json_decode($request['messages'][1]['content'], true);
            if (isset($data['候選稿'])) {
                return $this->answer($data['候選稿'] === [$bad]
                    ? ['index' => -1, 'code' => 'FACT'] : ['index' => 0, 'code' => 'OK']);
            }

            return $this->answer(['drafts' => [++$round < 3 ? $bad : $good]]);
        });
        $ctx = ['away' => '火箭', 'home' => '勇士', 'sport' => '籃球', 'pick' => '勇士全場受讓',
            'background' => [], 'stats' => ['火箭' => ['平均淨分差' => 3.4], '勇士' => ['場次' => 5]]];
        self::assertSame($good, app(Writer::class)->write($ctx, []));
        Http::assertSentCount(6);
        foreach (Http::recorded() as [$request]) {
            $prompt = $request['messages'][0]['content'];
            self::assertStringContainsString('禁止今晚', $prompt);
            self::assertStringContainsString('禁寫對手優勢', $prompt);
            self::assertStringContainsString('對手資訊只限有利推薦方', $prompt);
        }
    }

    private function submitPrepared(): void
    {
        DB::transaction(function () {
            $game = PpbGame::whereKey(1)->lockForUpdate()->firstOrFail();
            $drafts = app(Drafts::class);
            $context = $drafts->context($game);
            foreach (app(ExpertPublisher::class)->picks($game) as $seat) {
                if (!$drafts->vacant($seat)) continue;
                $draft = $drafts->read($drafts->key($game, $context, $seat));
                $assignment = $game->assignments()->whereKey($seat->id)->lockForUpdate()->firstOrFail();
                app(\App\Services\Ppb\Line\AnalystPortal::class)->takeOver($assignment, $draft);
            }
        });
    }

    public static function expertNames(): array
    {
        // Null means a generated pick. Human photos are the assignment ID times ten.
        $tail = [['丙', '50'], ['丁', '60'], ['戊', '70']];
        return [
            'two generated' => ['代稿員', [null, null, '丙', '丁', '戊'],
                [['原分析師', '30'], ['潔西', '15950'], ...$tail]],
            'single generated pick and generated bonus' => ['潔西', [null, '乙', '丙', '丁', '戊'],
                [['潔西', '180'], ['乙', '40'], ...$tail]],
            'generated before human Jessie' => ['潔西', [null, '潔西', '丙', '丁', '戊'],
                [['潔西', '180'], ['潔西', '15950'], ...$tail]],
            'human Jessie before generated' => ['潔西', ['潔西', null, '丙', '丁', '戊'],
                [['潔西', '30'], ['潔西', '15950'], ...$tail]],
            'generated sees human replacement' => ['潔西', ['甲', '甲', null, '丁', '戊'],
                [['甲', '30'], ['潔西', '15950'], ['潔西', '15950'], ['丁', '60'], ['戊', '70']]],
            'human sees generated replacement' => ['甲', ['甲', null, '潔西', '丁', '戊'],
                [['甲', '30'], ['潔西', '15950'], ['潔西', '15950'], ['丁', '60'], ['戊', '70']]],
            'ordinary Jessie matches the previous displayed replacement' => ['甲', ['甲', '甲', '潔西', '丁', '戊'],
                [['甲', '30'], ['潔西', '15950'], ['潔西', '15950'], ['丁', '60'], ['戊', '70']]],
            'assignment order before sorting' => ['代稿員', [null, null, '丙', '丁', '戊'],
                [['潔西', '15950'], ...$tail, ['原分析師', '30']], true],
        ];
    }

    #[DataProvider('expertNames')]
    public function test_generated_pick_names_and_photos_use_prior_display_names(
        string $subName, array $names, array $expected, bool $sortFirstLast = false
    ): void {
        DB::table('ppb_analysts')->where('id', 18)->update(['name' => $subName, 'wp_photo' => '180']);
        $answers = [];
        foreach ([...$names, null] as $i => $name) {
            $id = $i + 3;
            $analyst = 100 + $id;
            DB::table('ppb_analysts')->insert(['id' => $analyst, 'name' => $name ?? '原分析師', 'wp_photo' => (string) ($id * 10)]);
            DB::table('ppb_assignments')->updateOrInsert(['id' => $id], [
                'game_id' => 1, 'kind' => $i === 5 ? 'bonus' : 'pick', 'status' => 'active',
                'slot_no' => 5 - $i, 'current_analyst_id' => $analyst, 'original_analyst_id' => $analyst,
            ]);
            if ($name !== null) {
                DB::table('ppb_submissions')->insert([
                    'game_id' => 1, 'assignment_id' => $id, 'kind' => 'pick', 'submitted_analyst_id' => $analyst,
                    'status' => 'submitted', 'recommend_pick' => '推主隊', 'analysis_text' => "真人$id",
                ]);
                $answers['analyst'.($i + 1)] = ['recommend' => '主隊'];
            }
        }
        Http::fake(fn () => $this->answer($answers));
        $game = PpbGame::findOrFail(1);
        $publisher = app(ExpertPublisher::class);
        $drafts = app(Drafts::class);
        $context = $drafts->context($game);
        foreach ($publisher->picks($game) as $seat) {
            if (!$drafts->vacant($seat)) continue;
            Cache::put($drafts->key($game, $context, $seat), [
                'title' => "推薦$seat->id", 'body' => "代稿$seat->id",
                'label' => $sortFirstLast && $seat->id === 3 ? '客隊' : '主隊',
            ]);
        }
        $this->submitPrepared();
        Cache::flush();
        $fields = $publisher->payload($game)['fields'];
        $actual = array_map(fn ($i) => [$fields["分析師$i"], $fields["分析師{$i}照片"]], range(1, 5));
        self::assertSame($expected, $actual);
        self::assertSame([$subName, '180'], [$fields['分析師Bonus'], $fields['分析師bonus照片']]);
        if ($sortFirstLast) {
            self::assertSame('代稿3', $fields['分析師5推薦短文']);
            self::assertSame('推薦4', $fields['分析師1推薦投注']);
        }
    }

    public function test_generated_and_human_takeovers_count_the_same_current_writer_only_among_picks(): void
    {
        Http::fake(fn () => $this->answer(['analyst2' => ['recommend' => '主隊']]));
        DB::table('ppb_analysts')->where('id', 7)->update(['name'=>'原甲', 'wp_photo'=>'70']);
        DB::table('ppb_analysts')->where('id', 8)->update(['name'=>'原乙', 'wp_photo'=>'80']);
        DB::table('ppb_assignments')->where('id', 1)->update(['original_analyst_id'=>18, 'current_analyst_id'=>18]);
        DB::table('ppb_submissions')->where('assignment_id', 1)->update(['submitted_analyst_id'=>18]);
        $game = PpbGame::findOrFail(1);
        $publisher = app(ExpertPublisher::class);
        $drafts = app(Drafts::class);
        $seat = collect($publisher->picks($game))->firstWhere('id', 3);
        Cache::put($drafts->key($game, $drafts->context($game), $seat), ['title'=>'自動推薦','body'=>'代稿','label'=>'主隊']);
        $this->submitPrepared();
        $single = $publisher->payload($game)['fields'];
        self::assertSame(['潔西', '15950'], [$single['分析師1'], $single['分析師1照片']]);

        DB::table('ppb_assignments')->insert(['id'=>4, 'game_id'=>1, 'kind'=>'pick', 'slot_no'=>4,
            'status'=>'active', 'original_analyst_id'=>8, 'current_analyst_id'=>18]);
        DB::table('ppb_submissions')->insert(['assignment_id'=>4, 'game_id'=>1, 'kind'=>'pick', 'status'=>'submitted',
            'submitted_analyst_id'=>18, 'recommend_pick'=>'推主隊', 'analysis_text'=>'人工稿']);
        $both = $publisher->payload($game)['fields'];
        self::assertSame(['原甲', '70', '自動推薦', '代稿'], [
            $both['分析師1'], $both['分析師1照片'], $both['分析師1推薦投注'], $both['分析師1推薦短文'],
        ]);
        self::assertSame(['原乙', '80', '人工稿'], [$both['分析師2'], $both['分析師2照片'], $both['分析師2推薦短文']]);
    }

    public function test_missing_sources_still_prepare_once_and_late_human_takes_priority(): void
    {
        Http::fake(fn ($r) => $this->gpt($r));
        for ($i = 0; $i < 2; $i++) {
            $this->artisan('ppb:substitute --game=1')->assertSuccessful();
        }
        Http::assertSentCount(2);
        self::assertFalse(DB::table('ppb_submissions')->where('assignment_id', 3)->exists());
        $publisher = app(ExpertPublisher::class);
        $game = PpbGame::find(1);
        $fields = $publisher->payload($game)['fields'];
        self::assertEmpty($fields['分析師1推薦短文']);
        self::assertNotSame('潔西', $fields['分析師1']);
        $drafts = app(Drafts::class);
        $seat = collect($publisher->picks($game))->firstWhere('id', 3);
        $draft = $drafts->read($drafts->key($game, $drafts->context($game), $seat));
        self::assertSame(self::BODY, $draft['body']);
        self::assertSame('推 全場讓分 洛杉磯湖人+2.5', $draft['title']);
        $game->play_value = '-3.5';
        self::assertNull($drafts->read($drafts->key($game, $drafts->context($game), $seat)));
        DB::table('ppb_submissions')->insert(['assignment_id' => 3, 'game_id' => 1, 'kind' => 'pick', 'submitted_analyst_id' => 7, 'status' => 'submitted', 'analysis_text' => '人工', 'recommend_pick' => '湖人']);
        self::assertSame('人工', $publisher->payload($game->refresh())['fields']['分析師1推薦短文']);
        $this->assertDatabaseCount('ppb_evaluation_attendance', 0);
    }

    public function test_preview_never_stages_and_one_peer_can_support_injury(): void
    {
        DB::table('ppb_assignments')->where('id', 2)->update(['kind' => 'pick']);
        DB::table('ppb_submissions')->where('id', 2)->update(['kind' => 'pick', 'status' => 'submitted', 'analysis_text' => 'Synthetic 8 灰狼中鋒確定缺陣，因此看好湖人受讓。']);
        Http::fake(function ($r) {
            $x = json_decode($r['messages'][1]['content'], true);
            if (isset($x['src'])) {
                return $this->answer(['facts' => [['fact' => '灰狼中鋒缺陣', 'quotes' => ['S1' => '灰狼中鋒確定缺陣']]]]);
            }

            return $this->gpt($r);
        });
        $this->artisan('ppb:substitute --game=1 --dry-run')->expectsOutputToContain(self::BODY)->assertSuccessful();
        Http::assertSentCount(3);
        Http::assertNotSent(fn ($r) => str_contains($r->body(), 'Synthetic') || str_contains($r->url(), 'sportsbot'));
        Http::assertSent(fn ($r) => (json_decode($r['messages'][1]['content'], true)['背景'] ?? []) === ['灰狼中鋒缺陣'] && ! str_contains($r['messages'][1]['content'], '因此看好'));
        self::assertFalse(Cache::has('ppb:prepared:1'));
    }

    public function test_bonus_when_daily_budget_exhausted(): void
    {
        DB::table('ppb_assignments')->where('id', 3)->update(['kind' => 'bonus']);
        config(['ppb_schedule.jbot_token' => 'fake']);
        Cache::put('ppb:jbot:daily:2026-12-31', 300);
        Http::fake(fn ($r) => $this->gpt($r));
        $this->artisan('ppb:substitute --game=1 --dry-run')->expectsOutputToContain(self::BONUS)->assertSuccessful();
        Http::assertSentCount(2);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'sportsbot'));
    }

    public function test_history_only_uses_previous_finals_and_shared_cache(): void
    {
        $this->travel(1)->day();
        $form = app(Form::class);
        $g = app(Drafts::class)->context(PpbGame::find(1));
        $row = ['league' => '美國職籃', 'away' => $g['away'], 'home' => $g['home'], 'status' => 'Final', 'result' => ['home' => ['score' => 102], 'away' => ['score' => 106]]];
        for ($i = 1; $i <= 5; $i++) {
            Cache::put('ppb:substitute:history:NBA:'.$g['start']->subDays($i)->toDateString(), [$row, ['status' => 'Live'] + $row, ['league' => 'other'] + $row]);
        }
        $stats = $form->recent($g);
        self::assertEquals(4, $stats['湖人']['平均淨分差']);
        self::assertEquals(5, $stats['湖人']['客場子集']['勝']);
        self::assertEquals(106, $stats['灰狼']['場均失']);
        Http::assertNothingSent();
    }

    public function test_bonus_queries_current_odds_and_skips_primary_market(): void
    {
        config(['ppb_schedule.jbot_token' => 'fake']);
        $g = app(Drafts::class)->context(PpbGame::find(1));
        $g['type'] = 2;
        Http::fake(['api.sportsbot.tech/v2/odds*' => Http::response(['data' => [['league' => $g['league'], 'id' => '123', 'away' => $g['away'], 'home' => $g['home'], 'odds' => [['normal' => ['s' => 1, 'h' => 1.1], 'total_home' => ['111.5' => ['s' => 1, 'o' => 1.6, 'u' => 1.8]]]]]]])]);
        $pick = app(Markets::class)->choose($g, [], app(Form::class)->odds($g));
        self::assertSame('推 灰狼單隊總分 111.5 大', $pick['title']);
        Http::assertSent(fn ($r) => ! str_contains($r->url(), 'mode=close'));
    }

    public function test_reject_copy_system_phrasing_and_unsourced_numbers(): void
    {
        $peer = '湖人這場做客面對灰狼攻守兩端都具備相當明顯優勢，尤其進攻表現突出。';
        Http::fake(function ($r) use ($peer) {
            $x = json_decode($r['messages'][1]['content'], true);
            if (isset($x['候選稿'])) {
                return $this->answer(['index' => 0, 'code' => 'OK']);
            }

            return $this->answer(['drafts' => ! str_contains($r['messages'][0]['content'], '重新獨立') ? [$peer, '湖人近兩次可查作客對上灰狼表現亮眼，看好湖人受讓過盤。'] : ['湖人作客挑戰灰狼，本場比賽受讓2.5分值得支持。', self::BODY]]);
        });
        self::assertSame(self::BODY, app(Writer::class)->write(['away' => '湖人', 'home' => '灰狼', 'stats' => [], 'background' => [], 'sport' => '籃球', 'pick' => '湖人受讓'], [$peer]));
        Http::assertSentCount(3);
    }

    public function test_preview_excludes_simulated_author_and_preserves_live_manuscript(): void
    {
        DB::table('ppb_submissions')->insert(['assignment_id' => 3, 'game_id' => 1, 'kind' => 'pick', 'submitted_analyst_id' => 7, 'status' => 'submitted', 'analysis_text' => '禁止透露的原稿', 'recommend_pick' => '原來的推薦']);
        Http::fake(fn ($r) => $this->gpt($r));
        $this->artisan('ppb:substitute --game=1 --assignment=3')->assertExitCode(2);
        $this->artisan('ppb:substitute --game=1 --assignment=3 --dry-run')->expectsOutputToContain(self::BODY)->assertSuccessful();
        Http::assertSentCount(2);
        Http::assertNotSent(fn ($r) => str_contains($r['messages'][1]['content'], '原稿'));
        self::assertFalse(Cache::has('ppb:prepared:1'));
    }

    public function test_failed_jbot_still_produces_bonus_in_acf_and_no_false_win_streak(): void
    {
        DB::table('ppb_assignments')->where('id', 3)->update(['kind' => 'bonus']);
        config(['ppb_schedule.jbot_token' => 'fake']);
        Http::fake(fn ($r) => str_contains($r->url(), 'sportsbot') ? Http::response([], 429) : $this->gpt($r));
        $this->artisan('ppb:substitute --game=1')->expectsOutputToContain('source=unpriced')->assertSuccessful();
        $this->submitPrepared();
        $fields = app(ExpertPublisher::class)->payload(PpbGame::find(1))['fields'];
        self::assertSame(self::BONUS, $fields['Bonus推薦短文']);
        self::assertSame('潔西', $fields['分析師Bonus']);
        self::assertSame('15950', $fields['分析師bonus照片']);
        self::assertSame('正常', $fields['分析師bonus狀態']);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'scores'));
    }

    public function test_single_unsourced_or_tentative_injury_is_not_forwarded(): void
    {
        Http::fake(fn () => $this->answer(['facts' => [
            ['fact' => '湖人前鋒缺陣', 'quotes' => ['S1' => '湖人前鋒出賽存疑']],
            ['fact' => '灰狼中鋒輪休', 'quotes' => ['S1' => '灰狼中鋒輪休']],
        ]]));
        self::assertSame([], app(Writer::class)->background(['S1' => '湖人前鋒出賽存疑'], '湖人', '灰狼'));
    }

    public function test_primary_real_score_calls_share_quota_and_do_not_fetch_odds(): void
    {
        config(['ppb_schedule.jbot_token' => 'fake']);
        Http::fake(function ($r) {
            if (str_contains($r->url(), 'sportsbot')) {
                return Http::response(['user' => ['day_used' => 300], 'data' => []]);
            }

            return $this->gpt($r);
        });
        $this->artisan('ppb:substitute --game=1 --dry-run')->expectsOutputToContain(self::BODY)->assertSuccessful();
        Http::assertSentCount(3);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), '/odds'));
        self::assertSame(300, Cache::get('ppb:jbot:daily:2026-12-31'));
    }

    public function test_persistent_writer_failure_does_not_stage_a_blank_article(): void
    {
        Http::fake(['*' => Http::response([], 503)]);
        $this->artisan('ppb:substitute --game=1')->assertFailed();
        self::assertFalse(Cache::has('ppb:prepared:1'));
        Http::assertSentCount(3);
    }

    public function test_history_windows_stop_even_if_one_team_never_matches(): void
    {
        config(['ppb_schedule.jbot_token' => 'fake']);
        $this->travel(1)->day();
        $g = app(Drafts::class)->context(PpbGame::find(1));
        $row = ['league' => $g['league'], 'away' => $g['away'], 'home' => '其他', 'status' => 'Final', 'result' => ['home' => ['score' => 102], 'away' => ['score' => 106]]];
        foreach (['NBA' => 28, 'BSK' => 28, 'FTB' => 56] as $sport => $days) {
            $g['sport'] = $sport;
            for ($day = 1; $day <= $days; $day++) {
                Cache::put("ppb:substitute:history:$sport:".$g['start']->subDays($day)->toDateString(), $day < 5 || $day === $days ? [$row] : []);
            }
            $stats = app(Form::class)->recent($g);
            self::assertSame(['湖人'], array_keys($stats));
        }
        Http::assertNothingSent();
    }

    public function test_history_uses_suggester_normalization_and_rejects_alias_collision(): void
    {
        config(['ppb_schedule.jbot_team_aliases' => ['LA 湖人' => '洛杉磯湖人']]);
        $this->travel(1)->day();
        $g = app(Drafts::class)->context(PpbGame::find(1));
        $row = ['league' => $g['league'], 'away' => '明尼蘇達 灰狼', 'home' => 'ｌａ-湖人', 'status' => 'Final', 'result' => ['home' => ['score' => 102], 'away' => ['score' => 106]]];
        for ($day = 1; $day <= 5; $day++) {
            Cache::put('ppb:substitute:history:NBA:'.$g['start']->subDays($day)->toDateString(), [$row]);
        }
        $stats = app(Form::class)->recent($g);
        self::assertSame(5, $stats['湖人']['主場子集']['敗']);
        self::assertSame(5, $stats['灰狼']['客場子集']['勝']);
        $g['home'] = 'LA 湖人';
        self::assertSame([], app(Form::class)->recent($g));
        Http::assertNothingSent();
    }

    public function test_third_round_accepts_safe_short_free_text_after_two_style_rejections(): void
    {
        $short = '湖人作客灰狼，看好湖人受讓。';
        Http::fake(function ($r) use ($short) {
            $x = json_decode($r['messages'][1]['content'], true);
            if (isset($x['候選稿'])) {
                return $this->answer(['index' => 0, 'code' => 'OK']);
            }

            return $this->answer(['drafts' => ['可查湖人對灰狼', $short]]);
        });
        $this->artisan('ppb:substitute --game=1 --dry-run')->expectsOutputToContain($short)->assertSuccessful();
        Http::assertSentCount(4);
        Http::assertSent(fn ($r) => str_contains($r['messages'][0]['content'], '只核對安全性'));
    }

    public function test_basic_gate_keeps_hard_errors_out_and_checks_direction(): void
    {
        $copy = '湖人作客灰狼實力明顯有落差，看好湖人受讓。';
        $wrong = '灰狼能拉開差距，看好灰狼擊敗湖人。';
        $round = 0;
        Http::fake(function ($r) use (&$round, $copy, $wrong) {
            $x = json_decode($r['messages'][1]['content'], true);
            if (isset($x['候選稿'])) {
                return $this->answer(['index' => -1, 'code' => 'LINE']);
            }

            return $this->answer(['drafts' => match (++$round) {
                1 => ['湖人對勇士', ''],
                2 => ['湖人對勇士', ''],
                3 => [$copy, '湖人受讓+2.5對灰狼'],
                default => ['我看好湖人對灰狼', $wrong]
            }]);
        });
        $writer = app(Writer::class);
        $ctx = ['away' => '湖人', 'home' => '灰狼', 'sport' => '籃球', 'pick' => '湖人全場受讓', 'stats' => [], 'background' => []];
        self::assertNull($writer->write($ctx, [$copy], 2.5));
        Http::assertSentCount(3);
        self::assertNull($writer->write($ctx, [], 2.5));
        Http::assertSent(fn ($r) => (json_decode($r['messages'][1]['content'], true)['候選稿'] ?? []) === [$wrong]);
    }

    public function test_last_review_can_recover_earlier_safe_candidate_when_last_generation_is_empty(): void
    {
        $short = '灰狼難拉開差距，支持湖人受讓。';
        $round = 0;
        Http::fake(function ($r) use ($short, &$round) {
            $x = json_decode($r['messages'][1]['content'], true);
            if (isset($x['候選稿'])) {
                return $this->answer(['index' => 0, 'code' => 'OK']);
            }

            return ++$round === 1 ? $this->answer(['drafts' => [$short]]) : Http::response([], 503);
        });
        $this->artisan('ppb:substitute --game=1 --dry-run')->expectsOutputToContain($short)->assertSuccessful();
        Http::assertSentCount(4);
    }

    public function test_g768_clean_before_review_and_do_not_claim_unverified_habits(): void
    {
        $body = '高陽天槍作客首爾三星閃電，兩邊有機會先穩住防守。兩邊近況資料不多，攻勢可能偏慢。pick看全場，推薦全場總分小分。';
        Http::fake(function ($r) use ($body) {
            $x = json_decode($r['messages'][1]['content'], true);
            self::assertArrayNotHasKey('pick', $x);
            self::assertArrayNotHasKey('賽前統計', $x);
            self::assertArrayNotHasKey('背景', $x);
            self::assertStringNotContainsString('pick', $r['messages'][0]['content']);
            if (isset($x['候選稿'])) {
                self::assertCount(1, $x['候選稿']);

                return $this->answer(['index' => 0, 'code' => 'OK']);
            }

            return $this->answer(['drafts' => ['高陽天槍作客節奏未必快，首爾三星閃電回到主場通常先把防守站穩。全場看小分。', $body]]);
        });
        self::assertSame('高陽天槍作客首爾三星閃電，兩邊有機會先穩住防守。攻勢可能偏慢。推薦全場總分小分。', app(Writer::class)->write(['away' => '高陽天槍', 'home' => '首爾三星閃電', 'sport' => '籃球', 'stats' => [], 'background' => [], 'pick' => '全場小分'], [], 167.5));
    }

    public function test_peer_alias_excerpt_and_number_exclusion(): void
    {
        $long = '三星中鋒確定缺陣，教練已決定調整禁區輪替安排並由替補球員負責籃下防守工作';
        Http::fake(fn () => $this->answer(['facts' => [
            ['fact' => $long, 'quotes' => [['source' => 'S1', 'text' => '三星中鋒 確定缺陣 教練已決定調整禁區輪替安排並由替補球員負責籃下防守工作']]],
            ['fact' => '高陽近五場全勝', 'quotes' => ['S2' => '高陽近五場全勝']],
            ['fact' => '高陽近５場全勝', 'quotes' => ['S2' => '高陽近５場全勝']],
            ['fact' => '高陽連勝', 'quotes' => ['S2' => '高陽近五場全勝']],
            ['fact' => '三星前鋒缺陣', 'quotes' => ['S3' => '三星前鋒缺陣']],
        ]]));
        $writer = app(Writer::class);
        self::assertSame([str_replace('三星', '首爾三星閃電', $long)], $writer->background(['S1' => $long, 'S2' => '高陽近五場全勝', 'S3' => '三星前鋒缺陣尚未確定'], '高陽天槍', '首爾三星閃電'));
        self::assertSame(['number' => 3, 'uncertain' => 1], $writer->diagnostics()['rejected']);
        self::assertSame([], $writer->background([], '高陽天槍', '首爾三星閃電'));
        self::assertSame('no peers', $writer->diagnostics()['status']);
    }

    private function historyRow(array $g): array
    {
        return ['league' => $g['league'], 'away' => $g['away'], 'home' => $g['home'], 'status' => 'Final', 'result' => ['home' => ['score' => 102], 'away' => ['score' => 106]]];
    }

    public function test_preview_uses_remaining_quota_at_250_and_retains_partial_stats(): void
    {
        config(['ppb_schedule.jbot_token' => 'fake']);
        Cache::put('ppb:jbot:daily:2026-12-31', 250);
        $g = app(Drafts::class)->context(PpbGame::find(1));
        foreach (range(0, 2) as $offset) {
            Cache::put('ppb:substitute:history:NBA:'.today('Asia/Taipei')->subDays($offset)->toDateString(), [$this->historyRow($g)]);
        }
        Http::fake(fn ($r) => str_contains($r->url(),'sportsbot')
            ? Http::response(['user'=>['day_used'=>300,'day_limit'=>300],'data'=>[]]) : $this->gpt($r));
        $this->artisan('ppb:substitute --game=1 --dry-run')->expectsOutputToContain('JBOT daily cap')->expectsOutputToContain(self::BODY)->assertSuccessful();
        self::assertCount(1,Http::recorded(fn ($r) => str_contains($r->url(), 'sportsbot')));
        Http::assertSent(fn ($r) => !str_contains($r->url(),'sportsbot') && (json_decode($r['messages'][1]['content'], true)['賽前統計']['湖人']['場次'] ?? 0) === 3);
    }

    public function test_missing_quota_metadata_and_transient_errors_do_not_discard_history(): void
    {
        config(['ppb_schedule.jbot_token' => 'fake']);
        $g = app(Drafts::class)->context(PpbGame::find(1));
        $row = $this->historyRow($g);
        Http::fakeSequence()->push([], 503)->push(['data' => [$row]])->push([], 502)->push([], 502)->push(['data' => [$row], 'user' => ['day_used' => 250]])->push([],429);
        $form = app(Form::class);
        $form->preview(true);
        Sleep::fake(true, true);
        try {
            $stats = $form->recent($g);
        } finally {
            Sleep::fake(false);
        }
        Http::assertSentCount(6);
        self::assertCount(2, $stats['湖人']['單場紀錄']);
        self::assertFalse($form->diagnostics()[1]['quota_reported']);
        self::assertSame('history gap', collect($form->diagnostics())->last()['stop']);
        self::assertSame(251, Cache::get('ppb:jbot:daily:2026-12-31'));
        self::assertNotEmpty(app(Markets::class)->choose($g, $stats, null)['title']);
    }

    public function test_final_review_does_not_reject_process_or_habit_style(): void
    {
        $texts = ['湖人作客灰狼，掌握的資訊有限，仍看好湖人受讓。', '灰狼通常會先求穩，湖人有機會咬住比分，看好湖人受讓。'];
        $round = 0;
        Http::fake(function ($r) use (&$round, $texts) {
            $data = json_decode($r['messages'][1]['content'], true);
            if (isset($data['候選稿'])) {
                self::assertSame(3, $round);
                self::assertSame($texts, $data['候選稿']);
                self::assertStringContainsString('只核對安全性', $r['messages'][0]['content']);
                self::assertStringNotContainsString('排除欄位名', $r['messages'][0]['content']);

                return $this->answer(['index' => 1, 'code' => 'OK']);
            }
            $round++;

            return $this->answer(['drafts' => $texts]);
        });
        $this->artisan('ppb:substitute --game=1 --dry-run')->expectsOutputToContain($texts[1])->assertSuccessful();
        Http::assertSentCount(4);
    }

    public function test_only_approved_field_names_filter_candidates_in_strict_rounds(): void
    {
        $good = '湖人與灰狼的近況資料分析 home away draft reason valid，看好湖人受讓。';
        $fields = ['pick', 'stats', 'background', 'drafts', 'JSON', 'prompt'];
        Http::fake(function ($r) use (&$fields, $good) {
            $data = json_decode($r['messages'][1]['content'], true);
            if (isset($data['候選稿'])) {
                self::assertSame([$good], $data['候選稿']);

                return $this->answer(['index' => 0, 'code' => 'OK']);
            }

            return $this->answer(['drafts' => [array_shift($fields).self::BODY, $good]]);
        });
        foreach ($fields as $field) {
            self::assertSame($good, app(Writer::class)->write(['away' => '湖人', 'home' => '灰狼', 'sport' => '籃球', 'stats' => [], 'background' => [], 'pick' => '湖人受讓'], []), $field);
        }
        Http::assertSentCount(12);
    }

    public function test_peer_words_with_yi_are_not_stats_but_one_win_is(): void
    {
        $src = ['S1' => '湖人球員一起參加訓練', 'S2' => '灰狼一般安排合練', 'S3' => '湖人有一定的防守強度', 'S4' => '灰狼防守步調一致', 'S5' => '湖人近戰僅一勝', 'S6' => '灰狼輸了一場'];
        $facts = [];
        foreach ($src as $id => $fact) {
            $facts[] = compact('fact') + ['quotes' => [$id => $fact]];
        }
        Http::fake(fn () => $this->answer(['facts' => $facts]));
        $writer = app(Writer::class);
        self::assertSame(array_slice(array_values($src), 0, 4), $writer->background($src, '湖人', '灰狼'));
        self::assertSame(['number' => 2], $writer->diagnostics()['rejected']);
    }

    public function test_delayed_cron_and_manual_replay_are_idempotent_per_stage(): void
    {
        $this->batch(11);
        $this->travel(-21)->minutes(); // 10:39
        $this->artisan('ppb:record-late')->assertSuccessful();
        $this->travel(1)->minute();
        $this->artisan('ppb:record-late --stage=0')->assertSuccessful();
        $this->artisan('ppb:record-late --stage=2')->assertExitCode(2);
        $this->artisan('ppb:record-late --stage=3')->assertExitCode(2);
        $this->travel(46)->minutes(); // 11:26
        $this->artisan('ppb:record-late')->assertSuccessful();
        $this->assertDatabaseCount('ppb_evaluation_attendance',0);
        $this->artisan('ppb:record-late --stage=1')->assertSuccessful();
        $this->artisan('ppb:record-late --stage=1')->assertSuccessful();
        $this->assertDatabaseHas('ppb_evaluation_attendance',['attendance_status'=>1,'revision'=>1]);
        $this->travel(5)->minutes();
        $this->artisan('ppb:record-late')->assertSuccessful();
        $this->travel(8)->minutes();
        $this->artisan('ppb:record-late')->assertSuccessful();
        $this->assertDatabaseHas('ppb_evaluation_attendance',['attendance_status'=>2,'revision'=>2]);
        self::assertCount(3,$this->messages());
        self::assertCount(1,Http::recorded(fn($r)=>str_contains($r->url(),'/acf/')));
    }

    public function test_substitute_exception_releases_locks_and_only_success_notifies(): void
    {
        $this->batch(16);
        $this->travel(31)->minutes();
        $publisher=\Mockery::mock(ExpertPublisher::class)->makePartial();
        $publisher->shouldReceive('publish')->once()->ordered()->andThrow(new \RuntimeException('synthetic'));
        $publisher->shouldReceive('publish')->once()->ordered()->andReturn('created');
        $this->app->instance(ExpertPublisher::class,$publisher);
        $this->artisan('ppb:record-late')->assertFailed();
        self::assertSame([], $this->messages());
        self::assertTrue(Cache::has('ppb:deadline:2026123116:2:substitute:1'));
        self::assertFalse(Cache::has('ppb:deadline:2026123116:2:done:1'));
        $this->artisan('ppb:record-late')->assertSuccessful();
        self::assertCount(1,$this->messages());
        $this->assertDatabaseCount('ppb_evaluation_attendance',1);
    }

    public function test_failed_draft_never_announces_success_and_can_be_repaired(): void
    {
        $this->batch(11);
        $this->travel(30)->minutes();
        config(['ppb_line.gpt_api_key' => '']);
        $this->artisan('ppb:record-late')->assertFailed();
        self::assertFalse(Cache::has('ppb:prepared:1'));
        self::assertSame([], $this->messages());
        config(['ppb_line.gpt_api_key' => 'test']);
        $this->artisan('ppb:record-late --stage=2')->assertSuccessful();
        self::assertTrue(Cache::has('ppb:prepared:1'));
        self::assertCount(1,$this->messages());
    }

    public function test_partial_slot_list_is_not_ready_until_all_requested_slots_are_available(): void
    {
        $this->batch(11);
        $this->artisan('ppb:substitute --game=1 --only=3 --only=999')->assertFailed();
        self::assertFalse(Cache::has('ppb:prepared:1'));
        $this->artisan('ppb:substitute --game=1 --only=3')->assertSuccessful();
        self::assertTrue(Cache::has('ppb:prepared:1'));
    }

    public function test_expert_retry_uses_existing_id_without_preparing_or_recording_again(): void
    {
        $calls = [];
        $this->batch(11, wp: function ($request) use (&$calls) {
            $calls[] = $request->method().' '.parse_url($request->url(), PHP_URL_PATH);
            return match (count($calls)) {
                1 => Http::response(['id'=>321], 201),
                2 => Http::response([], 503),
                default => Http::response([]),
            };
        });
        $this->travel(31)->minutes();
        $prefix = 'ppb:deadline:2026123111:2:';
        $this->artisan('ppb:record-late')->expectsOutputToContain('pending')->assertFailed();
        $this->assertDatabaseHas('ppb_game_expert_publications', ['wp_expert_id'=>321, 'status'=>'pending']);
        self::assertTrue(Cache::has($prefix.'substitute:1'));
        self::assertFalse(Cache::has($prefix.'expert:1'));
        self::assertFalse(Cache::has($prefix.'done:1'));
        self::assertSame([], $this->messages());
        // The separate Expert consensus prompt may run again when rebuilding the WP payload.
        $draftCalls = fn () => Http::recorded(function ($request) {
            if (! str_contains($request->url(), 'api.openai.com')) return false;
            $input = json_decode($request['messages'][1]['content'], true);
            return isset($input['推薦方向']) || isset($input['候選稿']);
        })->count();
        $count = $draftCalls();
        self::assertGreaterThan(0, $count);
        $this->artisan('ppb:record-late --stage=2')->assertSuccessful();
        $this->artisan('ppb:record-late')->assertSuccessful();
        self::assertSame($count, $draftCalls());
        self::assertSame(['POST /wp-json/wp/v2/expert', 'POST /wp-json/acf/v3/expert/321',
            'PUT /wp-json/wp/v2/expert/321', 'POST /wp-json/acf/v3/expert/321'], $calls);
        self::assertTrue(Cache::has($prefix.'expert:1'));
        self::assertTrue(Cache::has($prefix.'done:1'));
        self::assertCount(1, $this->messages());
        self::assertSame(1, DB::table('ppb_schedule_events')->where('event','absence.recorded')->count());
        self::assertSame(1, DB::table('ppb_evaluation_attendance')->sole()->revision);
    }

    public function test_expert_retry_uses_committed_submission_after_cache_loss(): void
    {
        $attempts = 0;
        $this->batch(11, wp: function ($request) use (&$attempts) {
            if (str_contains($request->url(), '/acf/')) return Http::response([], ++$attempts < 3 ? 503 : 200);
            return Http::response(['id'=>321], 201);
        });
        $this->travel(31)->minutes();
        $this->artisan('ppb:record-late')->assertFailed();
        Cache::flush();
        $this->artisan('ppb:record-late --stage=2')->assertFailed();
        $this->artisan('ppb:record-late --stage=2')->assertSuccessful();
        $this->assertDatabaseCount('ppb_substitutions', 1);
        $this->assertDatabaseCount('ppb_manuscript_versions', 1);
        self::assertSame(3, $attempts);
        $this->assertDatabaseCount('ppb_evaluation_attendance', 1);
        self::assertCount(1, $this->messages());
    }

    public function test_unknown_expert_creation_is_not_reposted_or_marked_complete(): void
    {
        $this->batch(16, wp: fn () => Http::response([], 503));
        $this->travel(31)->minutes();
        foreach (range(1, 2) as $attempt) {
            $this->artisan('ppb:record-late --stage=2')->expectsOutputToContain('請先對帳')->assertFailed();
            self::assertFalse(Cache::has('ppb:deadline:2026123116:2:done:1'));
        }
        $this->assertDatabaseHas('ppb_game_expert_publications', ['status'=>'uncertain', 'wp_expert_id'=>null]);
        self::assertCount(1, Http::recorded(fn ($r) => str_contains($r->url(), 'csdatw.com')));
        self::assertSame([], $this->messages());
    }

    public function test_disabled_expert_is_not_a_successful_publication(): void
    {
        $this->batch(11);
        $this->travel(31)->minutes();
        config(['ppb_line.wp_publish_enabled'=>false]);
        $this->artisan('ppb:record-late')->expectsOutputToContain('configuration_error')->assertFailed();
        self::assertSame([], $this->messages());
        self::assertFalse(Cache::has('ppb:deadline:2026123111:2:done:1'));
        config(['ppb_line.wp_publish_enabled'=>true]);
        $this->artisan('ppb:record-late --stage=2')->assertSuccessful();
        self::assertCount(1, $this->messages());
    }

    public function test_group_retry_does_not_republish_expert(): void
    {
        $attempt = 0;
        $this->batch(11, line: function () use (&$attempt) {
            return Http::response([], ++$attempt === 1 ? 503 : 200);
        });
        $this->travel(31)->minutes();
        $this->artisan('ppb:record-late')->assertFailed();
        $this->artisan('ppb:record-late')->assertSuccessful();
        self::assertSame(2, $attempt);
        self::assertCount(1, Http::recorded(fn ($r) => str_contains($r->url(), '/acf/')));
    }

    public function test_group_messages_split_on_games_and_retry_only_unsent_sections(): void
    {
        $attempts = $delivered = [];
        $this->batch(11, line: function ($request) use (&$attempts, &$delivered) {
            $text = $request['messages'][0]['text'];
            $attempts[] = $text;
            if (count($attempts) === 2) return Http::response([], 503);
            $delivered[] = $text;
            return Http::response([]);
        });
        $games = [];
        foreach (range(1, 100) as $id) {
            $games[$id] = ['heading'=>"G$id ".str_repeat('🏀', 80), 'analysts'=>[7=>true]];
        }
        $send = fn () => app(\App\Services\Ppb\Line\DeadlineReminders::class)->deliver($games, 'test:batch:', '請盡快上稿');
        self::assertSame(['level_0 發送未獲受理'], $send());
        self::assertCount(2, $attempts);
        self::assertSame([], $send());
        self::assertSame($attempts[1], $attempts[2]);
        self::assertSame([], $send());
        self::assertCount(count($delivered)+1, $attempts);
        $ids = [];
        foreach ($delivered as $text) {
            self::assertLessThanOrEqual(4800, strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')) / 2);
            self::assertStringEndsWith("提醒您，以上人員尚未上傳!\n請盡快上稿", $text);
            preg_match_all('/G(\d+) 🏀{80}\n推薦\+短文 Synthetic 7/u', $text, $matches);
            array_push($ids, ...array_map('intval', $matches[1]));
        }
        self::assertSame(range(1, 100), $ids);
    }

    public function test_baseball_and_unbound_bonus_both_generate_publish_and_notify_once(): void
    {
        $this->batch(11);
        $this->travel(30)->minutes();
        DB::table('ppb_sport_fixtures')->update(['league'=>'美國職棒','sport'=>'棒球']);
        DB::table('ppb_submissions')->insert(['assignment_id'=>3,'game_id'=>1,'kind'=>'pick',
            'submitted_analyst_id'=>7,'status'=>'draft','recommend_pick'=>'未送審']);
        $game = (array) DB::table('ppb_games')->first();
        DB::table('ppb_games')->insert(['id'=>2,'fixture_id'=>null,'game_number'=>2,'away_team'=>'洛杉磯湖人','home_team'=>'明尼蘇達灰狼']+$game);
        DB::table('ppb_assignments')->insert(['id'=>4,'game_id'=>2,'kind'=>'bonus','status'=>'active',
            'current_analyst_id'=>7,'original_analyst_id'=>7]);
        foreach ([1,2] as $_) $this->artisan('ppb:record-late')->assertSuccessful();
        self::assertCount(1, $this->messages());
        self::assertCount(2, Http::recorded(fn ($r) => str_contains($r->url(), '/acf/')));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'openai.com') && (json_decode($r['messages'][1]['content'], true)['運動'] ?? '') === '棒球');
        foreach ([1,2] as $id) {
            self::assertStringContainsString("G$id ", $this->messages()[0]);
            $this->assertDatabaseHas('ppb_evaluation_attendance',['game_id'=>$id,'attendance_status'=>2]);
        }
        self::assertStringContainsString('已記曠職', $this->messages()[0]);
    }

    public static function incompleteGames(): array
    {
        return [
            '781' => ['美國職籃', 'other', '底特律活塞', '奧克拉荷馬雷霆', '', 1, 'invalid', '籃球', '活塞與雷霆若都先求穩，雙方可能僵持到最後，看好雷霆。'],
            '782' => ['義大利超級盃', 'other', '—', '—', '', null, null, '運動賽事', '雙方開局可能都力求穩健，本場看好彼此拉鋸到最後。'],
            'empty' => ['', '', '', '', '', 3, null, '運動賽事', '雙方開局可能都力求穩健，本場看好彼此拉鋸到最後。'],
            'equal' => ['新聯盟', 'other', '同名', '同名', '新聯盟 New York@San Diego', 4, '全場勝負', '運動賽事', 'New York作客San Diego，兩邊可能都先穩住局面，看好主場一方。'],
            'one side' => ['冰球聯盟', '冰球', '飛鷹', '', '', 5, '射門次數', '冰球', '飛鷹若能多創造射門機會，應有機會壓制對手，支持飛鷹。'],
            'no total' => ['聯賽', '網球', '甲方', '乙方', '', 3, null, '網球', '甲方若未能把握開局，乙方有機會取得優勢，看好乙方。'],
        ];
    }

    #[DataProvider('incompleteGames')]
    public function test_incomplete_game_reaches_expert_without_jbot($league, $sport, $away, $home, $matchup, $type, $value, $label, $body): void
    {
        $this->batch(16);
        $this->travel(30)->minutes();
        config(['ppb_schedule.jbot_token' => 'synthetic']);
        DB::table('ppb_games')->update(compact('league', 'sport') + [
            'fixture_id'=>null, 'starts_at'=>null, 'away_team'=>$away, 'home_team'=>$home,
            'matchup_text'=>$matchup ?: ($away && $away !== '—' && $home ? "$league $away@$home" : $league),
            'play_type'=>$type, 'play_value'=>$value,
        ]);
        $this->draftBody = $body;
        $this->artisan('ppb:record-late')->assertSuccessful();
        $this->artisan('ppb:record-late')->assertSuccessful();
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'sportsbot'));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'openai.com')
            && (json_decode($r['messages'][1]['content'], true)['運動'] ?? '') === $label);
        $requests = Http::recorded(fn ($r) => str_contains($r->url(), '/acf/'));
        self::assertCount(1, $requests);
        $fields = $requests->first()[0]['fields'];
        self::assertSame($league, $fields['聯盟']);
        self::assertSame($body, $fields['分析師1推薦短文']);
        self::assertNotEmpty($fields['分析師1推薦投注']);
        self::assertSame('2026-12-31 16:00:00', $fields['日期']);
        if (in_array($type, [4, 5], true)) {
            self::assertSame('推 '.$value, $fields['分析師1推薦投注']);
        }
        if ($league === '美國職籃') {
            self::assertSame('底特律活塞', $fields['賽事客隊']);
            self::assertSame('奧克拉荷馬雷霆', $fields['賽事主隊']);
            self::assertStringNotContainsString('invalid', $fields['分析師1推薦投注']);
        }
        if ($matchup) {
            self::assertSame('New York', $fields['賽事客隊']);
            self::assertSame('San Diego', $fields['賽事主隊']);
        }
        self::assertCount(1, $this->messages());
        $this->assertDatabaseHas('ppb_evaluation_attendance', ['game_id'=>1, 'attendance_status'=>2]);
    }

    public function test_unresolved_fixture_uses_game_time_and_sport_for_bonus_without_inventing_periods(): void
    {
        $this->batch(11, 'bonus');
        DB::table('ppb_games')->update([
            'fixture_id'=>999, 'league'=>'聯賽', 'sport'=>'網球', 'play_type'=>2,
            'starts_at'=>'2027-01-02 01:00:00', 'away_team'=>'甲方', 'home_team'=>'乙方',
        ]);
        $g = app(Drafts::class)->context(PpbGame::find(1));
        self::assertNull($g['fixture']);
        self::assertSame('TNS', $g['sport']);
        self::assertSame('2027-01-02 09:00', $g['start']->format('Y-m-d H:i'));
        $odds = ['normal_h1'=>['s'=>1, 'h'=>1.2], 'normal_q1'=>['s'=>1, 'a'=>1.5]];
        $market = app(Markets::class)->choose($g, [], $odds);
        self::assertTrue($market['fallback']);
        self::assertSame('推 全場不讓分 乙方', $market['title']);
        $this->travel(30)->minutes();
        $this->draftBody = '甲方若未能把握開局，乙方有機會取得優勢，看好乙方。';
        $this->artisan('ppb:record-late')->assertSuccessful();
        Http::assertSent(fn ($r) => str_contains($r->url(), '/acf/')
            && $r['fields']['Bonus推薦短文'] === $this->draftBody
            && $r['fields']['日期'] === '2027-01-02 09:00:00');
    }

    public function test_unsubmitted_text_is_still_vacant_for_automatic_substitution(): void
    {
        $this->batch(11);
        DB::table('ppb_submissions')->insert(['assignment_id'=>3,'game_id'=>1,'kind'=>'pick',
            'submitted_analyst_id'=>7,'status'=>'draft','recommend_pick'=>'未送審','analysis_text'=>'尚未完成']);
        $this->travel(30)->minutes();
        $this->artisan('ppb:record-late')->expectsOutputToContain('ready=1 failed=0')->assertSuccessful();
        Http::assertSent(fn ($r) => str_contains($r->url(),'/acf/v3/expert/') && $r['fields']['分析師1']==='潔西');
        $this->assertDatabaseHas('ppb_submissions',['assignment_id'=>3,'status'=>'submitted','submitted_analyst_id'=>18,'analysis_text'=>self::BODY]);
    }

    private function schedulePage()
    {
        DB::statement('CREATE TABLE ppb_legacy_wp_articles (game_id INTEGER, source_pick_id INTEGER, wp_link TEXT)');
        $user = \Mockery::mock(\App\Models\PpbAccount::class)->makePartial();
        $user->forceFill(['id'=>71,'username'=>'staff','name'=>'staff','is_active'=>true]);
        $user->shouldReceive('hasPpbPermission')->andReturn(true);
        $roles = \Mockery::mock(\Illuminate\Database\Eloquent\Relations\BelongsToMany::class);
        $roles->shouldReceive('where')->andReturnSelf();
        $roles->shouldReceive('exists')->andReturn(false);
        $user->shouldReceive('roles')->andReturn($roles);
        $this->actingAs($user, 'ppb');
        return $this->get('https://v2.csdatw.xyz/admin/games?match_no=G1')->assertOk();
    }

    #[DataProvider('batches')]
    public function test_incomplete_autosave_becomes_a_real_substitute_even_after_cache_expiry(int $hour, string $kind): void
    {
        $this->batch($hour, $kind);
        DB::table('ppb_submissions')->insert(['assignment_id'=>3,'game_id'=>1,'kind'=>$kind,'status'=>'submitted',
            'submitted_analyst_id'=>7,'recommend_pick'=>$kind === 'pick' ? '推 全場讓分' : ' ',
            'analysis_text'=>$kind === 'pick' ? '' : '只有內容']);
        $this->travel(15)->minutes();
        $this->artisan('ppb:record-late')->assertSuccessful();
        $this->travel(15)->minutes();
        $this->artisan('ppb:record-late')->assertSuccessful();
        Cache::flush();
        $this->travel(8)->days();
        $this->assertDatabaseHas('ppb_assignments', ['id'=>3,'current_analyst_id'=>18,'original_analyst_id'=>7]);
        $this->assertDatabaseHas('ppb_evaluation_attendance', ['subject_id'=>7,'attendance_status'=>2,'revision'=>2]);
        $this->assertDatabaseCount('ppb_evaluation_attendance', 1);
        $this->assertDatabaseHas('ppb_schedule_events', ['event'=>'late.recorded']);
        $this->assertDatabaseHas('ppb_schedule_events', ['event'=>'absence.recorded']);
        $row = DB::table('ppb_submissions')->where('assignment_id',3)->sole();
        self::assertSame('submitted', $row->status);
        self::assertSame(18, $row->submitted_analyst_id);
        self::assertNotEmpty(trim($row->recommend_pick));
        self::assertNotSame('推 全場讓分', $row->recommend_pick);
        self::assertSame($kind === 'pick' ? self::BODY : self::BONUS, $row->analysis_text);
        $this->assertDatabaseHas('ppb_line_manuscript_states', ['assignment_id'=>3,'open_substitute'=>0,'content_sha256'=>hash('sha256',$row->analysis_text)]);
        $this->assertDatabaseHas('ppb_manuscript_versions', ['subject_id'=>3,'analyst_id'=>18,'source'=>'automatic','raw_text'=>$row->analysis_text]);
        $this->schedulePage()->assertSee('>潔西</div>', false)->assertSee($row->analysis_text)
            ->assertSee($row->recommend_pick.($kind === 'pick' ? '( 代Synthetic 7 )' : '(代Synthetic 7)'));
    }

    private function previewRecovery(string $args, ?string &$output = null): string
    {
        self::assertSame(0, \Illuminate\Support\Facades\Artisan::call('ppb:recover-substitute '.$args));
        $output = \Illuminate\Support\Facades\Artisan::output();
        self::assertSame(1, preg_match('/--apply=[a-f0-9]{64}/', $output, $m));
        return 'ppb:recover-substitute '.$args.' '.$m[0];
    }

    public function test_g68_restore_then_replace_system_text_uses_two_real_takeovers_and_one_expert_update(): void
    {
        $this->batch(16);
        $this->travel(30)->minutes();
        DB::table('ppb_analysts')->where('id',7)->update(['name'=>'羽羽','wp_photo'=>'707']);
        DB::table('ppb_analysts')->where('id',8)->update(['name'=>'運彩ABC','wp_photo'=>'808']);
        DB::table('ppb_assignments')->where('id',3)->update(['id'=>8126,'slot_no'=>4]);
        DB::table('ppb_assignments')->insert(['id'=>4,'slot_no'=>1,'game_id'=>1,'kind'=>'pick','status'=>'active','current_analyst_id'=>8,'original_analyst_id'=>8]);
        DB::table('ppb_submissions')->insert(['id'=>8061,'assignment_id'=>8126,'game_id'=>1,'kind'=>'pick','status'=>'legacy_imported',
            'legacy_source_pick_id'=>21,'submitted_analyst_id'=>7,'analysis_text'=>'']);
        DB::table('ppb_submissions')->insert(['assignment_id'=>4,'game_id'=>1,'kind'=>'pick','status'=>'submitted',
            'submitted_analyst_id'=>8,'recommend_pick'=>'推 全場讓分','analysis_text'=>'系統補文']);
        DB::table('ppb_game_expert_publications')->insert(['game_id'=>1,'wp_site'=>'https://csdatw.com','wp_expert_id'=>321,'status'=>'published']);
        DB::table('ppb_evaluation_attendance')->insert(['subject_type'=>'v2','subject_id'=>7,'game_id'=>1,'attendance_status'=>2,'revision'=>2,'updated_at'=>now()]);
        $before = DB::table('ppb_evaluation_attendance')->sole();
        \App\Services\Ppb\Line\LineAudit::event(1,'absence.recorded',['assignment_id'=>8126,'analyst_id'=>7]);
        $game = PpbGame::find(1);
        $drafts = app(Drafts::class);
        $seat = collect(app(ExpertPublisher::class)->picks($game))->firstWhere('id',8126);
        $this->artisan('ppb:recover-substitute 1 7 --restore=8126')->assertFailed();
        Cache::put($drafts->key($game,$drafts->context($game),$seat), ['title'=>'原代稿推薦','body'=>'原代稿內文','label'=>'客隊']);
        $restore = $this->previewRecovery('1 7 --restore=8126');
        $this->assertDatabaseCount('ppb_substitutions',0);
        $this->artisan($restore)->assertSuccessful();
        $this->artisan($restore)->assertFailed();
        Http::assertNothingSent();
        self::assertEquals($before, DB::table('ppb_evaluation_attendance')->sole());
        $this->assertDatabaseHas('ppb_submissions',['id'=>8061,'submitted_analyst_id'=>18,'analysis_text'=>'原代稿內文']);
        $this->assertDatabaseHas('ppb_line_manuscript_states',['assignment_id'=>8126,'source_analyst_id'=>7,'legacy_source_pick_id'=>21]);
        Cache::flush();
        $args = '1 8 --replace-system-text="推 全場讓分"';
        $stale = $this->previewRecovery($args);
        DB::table('ppb_submissions')->where('assignment_id',4)->update(['analysis_text'=>'另一版系統補文']);
        $this->artisan($stale)->assertFailed();
        $replace = $this->previewRecovery($args, $preview);
        self::assertStringContainsString('新推薦 = "推 全場讓分 洛杉磯湖人+2.5"', $preview);
        self::assertStringContainsString('新短文 = "'.self::BODY.'"', $preview);
        self::assertStringContainsString('保留原標題', $preview);
        self::assertStringContainsString('原代稿內文', $preview);
        $this->assertDatabaseCount('ppb_substitutions', 1);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'csdatw.com'));
        $gptCalls = fn () => Http::recorded(fn ($r) => str_contains($r->url(), 'openai.com'))->count();
        $beforeApply = $gptCalls();
        self::assertGreaterThan(0, $beforeApply);
        $this->artisan($replace)->assertSuccessful();
        self::assertSame($beforeApply, $gptCalls());
        $fields = Http::recorded(fn ($r) => str_ends_with($r->url(), '/acf/v3/expert/321'))->sole()[0]['fields'];
        foreach ($fields as $key => $value) {
            self::assertStringContainsString($key.' = '.json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $preview);
        }
        Http::assertSent(fn ($r) => $r->method() === 'PUT' && $r->data() === ['status'=>'publish', 'content'=>'']);
        $this->assertDatabaseHas('ppb_submissions', ['assignment_id'=>4,'recommend_pick'=>'推 全場讓分 洛杉磯湖人+2.5']);
        $this->artisan($replace)->assertFailed();
        $this->assertDatabaseCount('ppb_substitutions',2);
        $this->assertDatabaseCount('ppb_evaluation_attendance',2);
        $this->assertDatabaseHas('ppb_evaluation_attendance',['subject_id'=>8,'attendance_status'=>2]);
        $this->assertDatabaseHas('ppb_submissions',['assignment_id'=>4,'submitted_analyst_id'=>18,'analysis_text'=>self::BODY]);
        Http::assertSent(fn ($r) => $r->method()==='PUT' && str_ends_with($r->url(),'/wp/v2/expert/321'));
        // G68: check each byline against its own text after Expert sorting.
        $byText = [];
        foreach ([1, 2] as $i) {
            $byText[$fields["分析師{$i}推薦短文"]] = [
                $fields["分析師$i"], $fields["分析師{$i}照片"], $fields["分析師{$i}推薦投注"],
            ];
        }
        self::assertSame(['運彩ABC', '808', '推 全場讓分 洛杉磯湖人+2.5'], $byText[self::BODY]);
        self::assertSame(['羽羽', '707', '原代稿推薦'], $byText['原代稿內文']);
        $assignments = $game->assignments()->get();
        self::assertFalse(\App\Services\Ppb\ScheduleManager::newDuplicate([1=>18,4=>18], $assignments));
        self::assertTrue(\App\Services\Ppb\ScheduleManager::newDuplicate([1=>18,2=>18,4=>18], $assignments));
        $this->schedulePage()->assertSee('原代稿推薦( 代羽羽 )')->assertSee('原代稿內文')->assertSee('( 代運彩ABC )')->assertSee(self::BODY);
    }

    public function test_recovery_rejects_expired_preview_and_changes_to_other_seats_without_writing(): void
    {
        $this->batch(16);
        DB::table('ppb_game_expert_publications')->insert(['game_id'=>1,'wp_site'=>'https://csdatw.com','wp_expert_id'=>321,'status'=>'published']);
        DB::table('ppb_submissions')->insert(['assignment_id'=>3,'game_id'=>1,'kind'=>'pick','status'=>'submitted',
            'submitted_analyst_id'=>7,'recommend_pick'=>'推 全場讓分','analysis_text'=>'系統補文']);
        $args = '1 7 --replace-system-text="推 全場讓分"';
        $expired = $this->previewRecovery($args);
        $this->travel(31)->minutes();
        $this->artisan($expired)->assertFailed();
        $stale = $this->previewRecovery($args);
        DB::table('ppb_submissions')->where('assignment_id',1)->update(['recommend_pick'=>'另一席的新稿']);
        $this->artisan($stale)->assertFailed();
        $this->assertDatabaseCount('ppb_substitutions',0);
        $this->assertDatabaseCount('ppb_evaluation_attendance',0);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'csdatw.com'));
    }

    public function test_recovery_retry_only_updates_existing_expert_after_a_failed_acf(): void
    {
        $calls = 0;
        $this->batch(16, wp: function ($request) use (&$calls) {
            if (str_contains($request->url(), '/acf/')) return Http::response([], ++$calls === 1 ? 503 : 200);
            return Http::response([]);
        });
        DB::table('ppb_game_expert_publications')->insert(['game_id'=>1,'wp_site'=>'https://csdatw.com','wp_expert_id'=>321,'status'=>'published']);
        DB::table('ppb_submissions')->insert(['assignment_id'=>3,'game_id'=>1,'kind'=>'pick','status'=>'submitted',
            'submitted_analyst_id'=>7,'recommend_pick'=>'推 全場讓分','analysis_text'=>'系統補文']);
        $this->artisan($this->previewRecovery('1 7 --replace-system-text="推 全場讓分"'))->assertFailed();
        Cache::flush();
        $this->artisan($this->previewRecovery('1 7 --retry'))->assertSuccessful();
        $this->artisan('ppb:recover-substitute 1 7 --retry')->assertFailed();
        $this->assertDatabaseCount('ppb_substitutions', 1);
        $this->assertDatabaseCount('ppb_manuscript_versions', 1);
        $this->assertDatabaseHas('ppb_evaluation_attendance', ['subject_id'=>7, 'revision'=>1, 'attendance_status'=>2]);
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/wp/v2/expert'));
        self::assertSame(2, $calls);
        $updates = Http::recorded(fn ($r) => $r->method() === 'PUT');
        self::assertCount(2, $updates);
        foreach ($updates as [$request]) self::assertArrayNotHasKey('title', $request->data());
    }
}
