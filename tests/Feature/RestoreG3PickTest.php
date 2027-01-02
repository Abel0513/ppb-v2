<?php

namespace Tests\Feature;

use App\Models\PpbAssignment;
use App\Models\PpbGame;
use App\Services\Ppb\Evaluation\EvaluationInputs;
use App\Services\Ppb\Evaluation\EvaluationReport;
use App\Services\Ppb\Evaluation\LegacyMonthSelector;
use App\Services\Ppb\Evaluation\LocalEvaluationData;
use App\Services\Ppb\Judging\RecommendationParser;
use App\Services\Ppb\Line\AnalystPortal;
use App\Services\Ppb\Line\ExpertPublisher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

class RestoreG3PickTest extends TestCase
{
    use LineBusinessFixture;

    protected function setUp(): void
    {
        parent::setUp();
        $this->businessDatabase();
        $this->travelTo(now()->parse('2027-01-01 08:32:02 UTC'));
        config(['ppb_line.mode' => 'production', 'ppb_line.provider_id' => '200', 'ppb_line.channel_id' => '201',
            'ppb_line.wp_publish_enabled' => true, 'ppb_line.wp_site' => 'https://csdatw.com',
            'ppb_line.wp_expert_rest_base' => 'expert', 'ppb_line.wp_user' => 'synthetic',
            'ppb_line.wp_app_password' => 'synthetic', 'ppb_line.gpt_api_key' => 'synthetic']);
        DB::statement('ALTER TABLE ppb_analysts ADD COLUMN wp_photo TEXT');
        DB::statement('ALTER TABLE ppb_games ADD COLUMN fixture_id INTEGER');
        DB::statement('CREATE TABLE ppb_legacy_analyst_links (legacy_analyst_id INT, analyst_id INT)');
        DB::table('ppb_legacy_analyst_links')->insert(['legacy_analyst_id' => 12, 'analyst_id' => 12]);
        DB::statement('CREATE TABLE ppb_accounts (id INTEGER PRIMARY KEY)');
        DB::statement('CREATE TABLE ppb_evaluation_ratings (source_type TEXT,source_id INT,result_state INT)');
        (require database_path('migrations/2026_12_15_000027_create_ppb_attendance_waivers.php'))->up();
        (require database_path('migrations/2026_12_16_000031_create_ppb_pick_results.php'))->up();
        DB::table('ppb_analysts')->insert([['id' => 12, 'name' => '小洋', 'status' => 'active'], ['id' => 18, 'name' => '潔西', 'status' => 'active']]);
        DB::table('ppb_games')->insert(['id' => 816, 'status' => 'scheduled', 'game_type' => 1, 'game_number' => 3,
            'month_key' => '2027-01', 'recommended_at' => '2027-01-01 08:00:00', 'starts_at' => '2027-01-02 01:30:00',
            'play_type' => 1, 'play_value' => '-15.5', 'home_team' => '休士頓火箭', 'away_team' => '達拉斯獨行俠',
            'matchup_text' => '達拉斯獨行俠@休士頓火箭']);
        foreach ([8331 => 7, 8332 => 12] as $id => $owner) {
            DB::table('ppb_assignments')->insert(['id' => $id, 'game_id' => 816, 'original_analyst_id' => $owner,
                'current_analyst_id' => $owner, 'kind' => 'pick', 'status' => 'active', 'slot_no' => $id - 8330]);
        }
        DB::table('ppb_submissions')->insert(['id' => 8251, 'assignment_id' => 8331, 'game_id' => 816, 'kind' => 'pick',
            'submitted_analyst_id' => 7, 'status' => 'submitted', 'submitted_at' => now(), 'analysis_text' => '第一席', 'recommend_pick' => '達拉斯獨行俠+15.5']);
        DB::table('ppb_substitutions')->insert(['id' => 57, 'assignment_id' => 3]);
        DB::transaction(fn () => app(AnalystPortal::class)->takeOver(PpbAssignment::findOrFail(8332),
            ['title' => '推 全場讓分 達拉斯獨行俠+15.5', 'body' => '原自動代稿', 'label' => '客隊']));
        DB::table('ppb_evaluation_attendance')->where('game_id', 816)->delete();
        DB::table('ppb_attendance_waivers')->insert(['game_id' => 816, 'submission_id' => 8252, 'subject_type' => 'legacy',
            'subject_id' => 12, 'source_status' => 2, 'request_id' => (string) Str::uuid(), 'created_at' => now()]);
        DB::table('ppb_game_expert_publications')->insert(['game_id' => 816, 'wp_site' => 'https://csdatw.com',
            'wp_expert_id' => 31143, 'status' => 'published']);
    }

    private function fakePublisher(int $firstStatus = 200, string $second = '主隊'): void
    {
        $writes = Http::sequence()->push([], $firstStatus)->push([]);
        Http::fake(function ($request) use ($writes, $second) {
            if ($request->url() === 'https://api.openai.com/v1/chat/completions') {
                return Http::response(['choices' => [['message' => ['content' => json_encode([
                    'analyst1' => ['recommend' => '客隊'], 'analyst2' => ['recommend' => $second],
                    'analyst3' => ['recommend' => '主隊'], 'analyst4' => ['recommend' => '主隊'],
                ])]]]]);
            }
            if ($request->url() === 'https://csdatw.com/wp-json/wp/v2/expert/31143?context=edit') {
                return Http::response(['id' => 31143, 'type' => 'expert', 'status' => 'publish', 'content' => ['raw' => '']]);
            }
            if ($request->url() === 'https://csdatw.com/wp-json/acf/v3/expert/31143') {
                return $request->method() === 'GET'
                    ? Http::response(['acf' => ['分析師1' => '蕭安', '分析師2' => '運彩ABC', '分析師3' => '饒爸', '分析師4' => '潔西']])
                    : $writes($request);
            }
            self::assertSame('PUT', $request->method());
            self::assertSame('https://csdatw.com/wp-json/wp/v2/expert/31143', $request->url());

            return Http::response([]);
        });
    }

    public function test_conflicting_options_fail_before_preview(): void
    {
        $this->artisan('ppb:restore-g3-pick --apply --dry-run')->expectsOutputToContain('不可同時使用')->assertExitCode(2);
        Http::assertNothingSent();
    }

    public function test_preview_rejects_wrong_classification(): void
    {
        $this->fakePublisher(second: '客隊');
        $this->artisan('ppb:restore-g3-pick --dry-run')->expectsOutputToContain('分類或署名不符')->assertFailed();
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'csdatw.com') && $r->method() !== 'GET');
        $this->assertDatabaseHas('ppb_substitutions', ['id' => 58]);
    }

    public function test_preview_checks_the_assignment_even_if_another_card_shows_the_same_name(): void
    {
        DB::table('ppb_analysts')->where('id', 7)->update(['name' => '小洋']);
        $this->fakePublisher();
        $this->artisan('ppb:restore-g3-pick --dry-run')->expectsOutputToContain('分類或署名不符')->assertFailed();
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'csdatw.com') && $r->method() !== 'GET');
        $this->assertDatabaseHas('ppb_substitutions', ['id' => 58]);
    }

    public function test_restore_and_pay_once(): void
    {
        // The second assignment sorts first (home), ahead of the first assignment (away).
        foreach ([8333 => 8, 8334 => 9] as $id => $owner) {
            if ($owner === 9) {
                DB::table('ppb_analysts')->insert(['id' => 9, 'name' => '第四席', 'status' => 'active']);
            }
            DB::table('ppb_assignments')->insert(['id' => $id, 'game_id' => 816, 'original_analyst_id' => $owner,
                'current_analyst_id' => $owner, 'kind' => 'pick', 'status' => 'active', 'slot_no' => $id - 8330]);
            DB::table('ppb_submissions')->insert(['assignment_id' => $id, 'game_id' => 816, 'kind' => 'pick',
                'submitted_analyst_id' => $owner, 'status' => 'submitted', 'submitted_at' => now(), 'analysis_text' => '其他席'.$id, 'recommend_pick' => '休士頓火箭-15.5']);
        }
        $this->fakePublisher();
        foreach (['', ' --dry-run'] as $flags) {
            $this->artisan('ppb:restore-g3-pick'.$flags)->expectsOutputToContain('原自動代稿')
                ->expectsOutputToContain('休士頓火箭-15.5')
                ->expectsOutputToContain('代班 #58')
                ->expectsOutputToContain('"subject_type":"legacy","subject_id":12')
                ->expectsOutputToContain('考勤（小洋）  null → null')
                ->expectsOutputToContain('排序後對應官網 分析師1')
                ->expectsOutputToContain('ACF 分析師1  "蕭安" → "小洋"')->assertSuccessful();
        }
        Http::assertSentCount(6);
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'csdatw.com') && $r->method() !== 'GET');
        $this->assertDatabaseHas('ppb_substitutions', ['id' => 58]);
        $this->artisan('ppb:restore-g3-pick --apply')->assertSuccessful();
        $this->artisan('ppb:restore-g3-pick --apply')->expectsOutputToContain('已完成')->assertSuccessful();
        $this->assertDatabaseHas('ppb_assignments', ['id' => 8332, 'current_analyst_id' => 12, 'original_analyst_id' => 12]);
        $this->assertDatabaseMissing('ppb_substitutions', ['id' => 58]);
        $this->assertDatabaseHas('ppb_substitutions', ['id' => 57]);
        $this->assertDatabaseMissing('ppb_attendance_waivers', ['submission_id' => 8252]);
        $this->assertDatabaseHas('ppb_submissions', ['id' => 8252, 'kind' => 'pick', 'submitted_analyst_id' => 12,
            'recommend_pick' => '休士頓火箭-15.5', 'status' => 'submitted']);
        $parsed = app(RecommendationParser::class)->parse(['play_type' => 1, 'play_value' => '-15.5', 'home' => '休士頓火箭', 'away' => '達拉斯獨行俠'], DB::table('ppb_submissions')->where('id', 8252)->value('recommend_pick'));
        self::assertSame(['讓分', 'home', '-15.5'], [$parsed['market'], $parsed['side'], $parsed['line']]);
        $this->assertDatabaseHas('ppb_manuscript_versions', ['subject_id' => 8332, 'source' => 'admin', 'analyst_id' => 12]);
        $this->assertDatabaseHas('ppb_manuscript_versions', ['subject_id' => 8332, 'source' => 'automatic', 'analyst_id' => 18]);
        $body = DB::table('ppb_submissions')->where('id', 8252)->value('analysis_text');
        self::assertStringStartsWith('西區第3火箭22勝11敗', $body);
        $this->assertDatabaseHas('ppb_line_manuscript_states', ['assignment_id' => 8332, 'content_sha256' => hash('sha256', $body), 'open_substitute' => false]);
        Http::assertSentCount(11);
        Http::assertSent(fn ($r) => $r->method() === 'PUT' && str_ends_with($r->url(), '/wp/v2/expert/31143') && ! isset($r['title']));
        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/acf/v3/expert/31143') && $r['fields']['分析師1'] === '小洋'
            && $r['fields']['分析師1推薦投注'] === '推 讓分 休士頓火箭-15.5' && $r['fields']['分析師1推薦短文'] === $body
            && $r['fields']['分析師4推薦短文'] === '第一席' && $r['fields']['分析師2推薦短文'] === '其他席8333');

        $normal = app(ExpertPublisher::class)->payload(PpbGame::findOrFail(816));
        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/acf/v3/expert/31143')
            && $r['fields'] === $normal['fields']);

        // Only the isolated fixture is settled, after the correction.
        DB::table('ppb_pick_results')->insert(['game_id' => 816, 'source_type' => 'assignment', 'source_id' => 8332, 'result_state' => 1]);
        $rows = app(LocalEvaluationData::class)->records(gameId: 816)->all();
        self::assertSame([], app(EvaluationInputs::class)->attendanceRows($rows, app(LocalEvaluationData::class)->corrections(gameId: 816)));
        $schedule = ['v2:816' => ['market_type' => 1]];
        $report = app(EvaluationReport::class);
        foreach ([12 => 100, 18 => 0] as $author => $pay) {
            $selection = app(LegacyMonthSelector::class)->select($rows, $author === 12 ? 'legacy:12' : 'v2:18', '2027-01', $schedule);
            self::assertCount($author === 12 ? 1 : 0, $selection['regular']);
            $salary = $report->calculate($selection, $report->defaults('2027-01'), $schedule, [], 0, 2);
            self::assertSame($pay, $salary['salary']['total']);
        }
    }

    public function test_retry_after_acf_failure_only_syncs_existing_expert(): void
    {
        $this->fakePublisher(503);
        $this->artisan('ppb:restore-g3-pick --apply')->expectsOutputToContain('pending')->assertFailed();
        $this->artisan('ppb:restore-g3-pick --apply')->expectsOutputToContain('只重試官網')->assertSuccessful();
        self::assertSame(1, DB::table('ppb_schedule_events')->where('event', 'g3.pick_restored')->count());
        $this->assertDatabaseHas('ppb_game_expert_publications', ['game_id' => 816, 'wp_expert_id' => 31143, 'status' => 'published']);
    }

    public function test_modified_manuscript_is_not_replaced(): void
    {
        DB::table('ppb_submissions')->where('id', 8252)->update(['analysis_text' => '後台已修改']);
        $this->artisan('ppb:restore-g3-pick --apply')->assertFailed();
        Http::assertNothingSent();
        $this->assertDatabaseHas('ppb_submissions', ['id' => 8252, 'analysis_text' => '後台已修改']);
    }

    public function test_drift_or_result_blocks_writes(): void
    {
        DB::table('ppb_game_expert_publications')->update(['wp_expert_id' => null]);
        $this->artisan('ppb:restore-g3-pick --apply')->expectsOutputToContain('Expert 身分')->assertFailed();
        DB::table('ppb_game_expert_publications')->update(['wp_expert_id' => 31143]);
        DB::table('ppb_pick_results')->insert(['game_id' => 816, 'source_type' => 'assignment', 'source_id' => 8332, 'result_state' => 1]);
        $this->artisan('ppb:restore-g3-pick --apply')->expectsOutputToContain('已有判定')->assertFailed();
        Http::assertNothingSent();
        $this->assertDatabaseHas('ppb_submissions', ['id' => 8252, 'submitted_analyst_id' => 18]);
    }
}
