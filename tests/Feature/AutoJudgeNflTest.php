<?php

namespace Tests\Feature;

use App\Services\Ppb\Judging\JudgingSlots;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

/** Offline contract tests on a separate matchup. See tests/Live for the three real score checks. */
final class AutoJudgeNflTest extends TestCase
{
    use LineBusinessFixture;

    private const URL = 'https://site.api.espn.com/apis/site/v2/sports/football/nfl/scoreboard?dates=';

    protected function setUp(): void
    {
        parent::setUp();
        $this->businessDatabase(); // Dec 31, 15:00 UTC
        DB::statement('ALTER TABLE ppb_games ADD COLUMN fixture_id INTEGER');
        DB::statement('ALTER TABLE ppb_games ADD COLUMN matchup_mode TEXT');
        DB::statement('ALTER TABLE ppb_games ADD COLUMN league TEXT');
        DB::statement("ALTER TABLE ppb_games ADD COLUMN sport TEXT DEFAULT 'other'");
        DB::statement('CREATE TABLE ppb_sport_fixtures (id INTEGER PRIMARY KEY,starts_at DATETIME,sport TEXT,league TEXT,away_team TEXT,home_team TEXT)');
        DB::statement('CREATE TABLE ppb_evaluation_ratings (id INTEGER PRIMARY KEY,source_type TEXT,source_id INTEGER,result_state INTEGER)');
        DB::statement('CREATE TABLE IF NOT EXISTS ppb_accounts (id INTEGER PRIMARY KEY)');
        (require database_path('migrations/2026_12_16_000031_create_ppb_pick_results.php'))->up();
        config(['ppb_schedule.auto_judge_max_gpt_calls' => 0]);
        DB::table('ppb_games')->update(['matchup_mode' => 'manual', 'recommended_at' => '2026-12-30 08:00:00',
            'league' => '國家美式足球聯盟', 'away_team' => '芝加哥熊', 'home_team' => '綠灣包裝工',
            'matchup_text' => '芝加哥熊@綠灣包裝工', 'play_type' => 1, 'play_value' => '-3.5', 'notes' => '{"lottery_no":"801"}']);
        DB::table('ppb_submissions')->where('id', 3)->update(['status' => 'submitted', 'recommend_pick' => '推 全場讓分 綠灣包裝工-3.5']);
    }

    private function event(): array
    {
        return ['id' => '1234', 'date' => '2026-12-31T01:00Z', 'status' => ['type' => ['name' => 'STATUS_FINAL', 'completed' => true]],
            'competitions' => [['competitors' => [
                ['homeAway' => 'home', 'team' => ['displayName' => 'Green Bay Packers'], 'score' => '24'],
                ['homeAway' => 'away', 'team' => ['displayName' => 'Chicago Bears'], 'score' => '21'],
            ]]]];
    }

    private function scoreboard(array $events, bool $failSecond = false): void
    {
        Http::fake(function ($request) use ($events, $failSecond) {
            self::assertSame(0, DB::transactionLevel());
            self::assertContains($request->url(), [self::URL.'20261230', self::URL.'20261231']);
            self::assertFalse($request->hasHeader('Authorization'));
            if ($failSecond && $request->url() === self::URL.'20261231') {
                return Http::response([], 503);
            }

            return Http::response(['events' => $events]);
        });
    }

    public function test_manual_cross_day_discovery_and_spread_do_not_bind_or_call_jbot(): void
    {
        $this->scoreboard([$this->event()]);
        $before = DB::table('ppb_games')->first();
        $this->artisan('ppb:auto-judge')->expectsOutputToContain('已判=1')->assertSuccessful();
        $this->assertDatabaseHas('ppb_pick_results', ['game_id' => 1, 'result_state' => 2]);
        self::assertEquals($before, DB::table('ppb_games')->first());
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        Http::assertSentCount(2);
    }

    public function test_bound_fixture_uses_exact_kickoff_and_total(): void
    {
        DB::table('ppb_sport_fixtures')->insert(['id' => 7, 'starts_at' => '2026-12-31 01:00:00', 'sport' => '美式足球',
            'league' => '美國 NFL', 'away_team' => '芝加哥熊', 'home_team' => '綠灣包裝工']);
        DB::table('ppb_games')->update(['fixture_id' => 7, 'league' => '美國 NFL', 'matchup_mode' => 'fixture']);
        DB::table('ppb_submissions')->where('id', 3)->update(['recommend_pick' => '推 全場大小44.5大']);
        $this->scoreboard([$this->event()]);
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        $this->assertDatabaseHas('ppb_pick_results', ['game_id' => 1, 'result_state' => 1]);
        Http::assertSentCount(1);
    }

    public static function rejected(): array
    {
        return array_map(fn ($case) => [$case], ['not final', 'incomplete', 'conflicting status', 'conflicting date', 'missing score', 'invalid score', 'reverse', 'duplicate', 'kickoff', 'too early', 'before recommendation', 'bad date', 'partial history']);
    }

    #[DataProvider('rejected')]
    public function test_no_result_on_unconfirmed_score(string $case): void
    {
        $event = $this->event();
        $other = [];
        switch ($case) {
            case 'not final': $event['status']['type']['name'] = 'STATUS_IN_PROGRESS';
                break;
            case 'incomplete': $event['status']['type']['completed'] = false;
                break;
            case 'conflicting status': $event['competitions'][0]['status']['type']['name'] = 'STATUS_SCHEDULED';
                break;
            case 'conflicting date': $event['competitions'][0]['date'] = '2026-12-31T02:00Z';
                break;
            case 'missing score': unset($event['competitions'][0]['competitors'][0]['score']);
                break;
            case 'invalid score': $event['competitions'][0]['competitors'][1]['score'] = '21.5';
                break;
            case 'reverse':
                $event['competitions'][0]['competitors'][0]['homeAway'] = 'away';
                $event['competitions'][0]['competitors'][1]['homeAway'] = 'home';
                break;
            case 'duplicate': $other[] = ['id' => '999', 'status' => ['type' => ['name' => 'STATUS_SCHEDULED']]] + $event;
                break;
            case 'kickoff': DB::table('ppb_games')->update(['starts_at' => '2026-12-31 02:00:00']);
                break;
            case 'too early': $event['date'] = '2026-12-31T11:01Z';
                break;
            case 'before recommendation': $event['date'] = '2026-12-30T08:00Z';
                break;
            case 'bad date': $event['date'] = 'invalid';
                break;
        }
        $this->scoreboard([$event, ...$other], $case === 'partial history');
        $this->artisan('ppb:auto-judge')->assertExitCode($case === 'partial history' ? 1 : 0);
        $this->assertDatabaseCount('ppb_pick_results', 0);
    }

    public function test_changed_pick_prevents_write_without_another_network_request(): void
    {
        $this->scoreboard([$this->event()]);
        $slots = app(JudgingSlots::class);
        $snapshot = $slots->snapshot(1);
        $id = collect($snapshot)->search(fn ($slot) => $slot['reason'] === null);
        self::assertNotFalse($id);
        DB::table('ppb_submissions')->where('id', 3)->update(['recommend_pick' => '推 全場大小46.5小']);
        self::assertFalse($slots->store(1, $id, $snapshot[$id], 1));
        $this->assertDatabaseCount('ppb_pick_results', 0);
        Http::assertSentCount(2);
    }
}
