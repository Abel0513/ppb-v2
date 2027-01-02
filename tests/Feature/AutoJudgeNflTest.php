<?php

namespace Tests\Feature;

use App\Services\Ppb\Judging\JudgingSlots;
use App\Services\Ppb\Judging\RecommendationParser;
use App\Services\Ppb\LegacyUnsettledCount;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

/** Offline replay of supplied ESPN fields and independent rejection cases. */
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
            self::assertStringStartsWith(self::URL, $request->url());
            self::assertFalse($request->hasHeader('Authorization'));
            if ($failSecond && $request->url() === self::URL.'20261231') {
                return Http::response([], 503);
            }

            return Http::response(['events' => $events]);
        });
    }

    public function test_manual_cross_day_discovery_and_spread_do_not_bind_or_call_jbot(): void
    {
        (require database_path('migrations/2027_01_02_000048_create_ppb_fixture_results.php'))->up();
        $this->scoreboard([$this->event()]);
        $before = DB::table('ppb_games')->first();
        $this->artisan('ppb:auto-judge')->expectsOutputToContain('已判=1')->assertSuccessful();
        $this->assertDatabaseHas('ppb_pick_results', ['game_id' => 1, 'result_state' => 2]);
        $this->assertDatabaseHas('ppb_fixture_results',['source'=>'espn','fixture_key'=>'g:1','version'=>1]);
        config(['ppb_csda.token'=>'example']);
        $this->withToken('example')->getJson('/api/csda/fixtures?fixture_ids=g:1')->assertOk()
            ->assertJsonPath('fixtures.0.final_score.home',24)->assertJsonPath('fixtures.0.source','espn');
        self::assertEquals($before, DB::table('ppb_games')->first());
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        Http::assertSentCount(15);
    }

    public function test_bound_fixture_uses_exact_kickoff_and_total(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-31 05:59:59', 'UTC'));
        DB::table('ppb_sport_fixtures')->insert(['id' => 7, 'starts_at' => '2026-12-31 01:00:00', 'sport' => '美式足球',
            'league' => '美國 NFL', 'away_team' => '芝加哥熊', 'home_team' => '綠灣包裝工']);
        DB::table('ppb_games')->update(['fixture_id' => 7, 'league' => '美國 NFL', 'matchup_mode' => 'fixture']);
        DB::table('ppb_submissions')->where('id', 3)->update(['recommend_pick' => '推 全場大小44.5大']);
        $this->scoreboard([$this->event()]);
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        $this->assertDatabaseCount('ppb_pick_results', 0);
        Http::assertNothingSent();
        self::assertSame('12/31 09:00', app(LegacyUnsettledCount::class)->snapshot()['games'][0]['at']);
        $this->travel(1)->second();
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        $this->assertDatabaseHas('ppb_pick_results', ['game_id' => 1, 'result_state' => 1]);
        Http::assertSentCount(1);
    }

    public static function rejected(): array
    {
        return array_map(fn ($case) => [$case], ['not final', 'incomplete', 'conflicting status', 'conflicting date', 'missing score', 'invalid score', 'reverse', 'duplicate', 'kickoff', 'future', 'before recommendation', 'bad date', 'partial history']);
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
            case 'future': $event['date'] = '2026-12-31T23:01Z';
                break;
            case 'before recommendation': $event['date'] = '2026-12-30T08:00Z';
                break;
            case 'bad date': $event['date'] = 'invalid';
                break;
        }
        $this->scoreboard([$event, ...$other], $case === 'partial history');
        $this->artisan('ppb:auto-judge')->assertExitCode($case === 'partial history' ? 1 : 0);
        $this->travel(4)->hours();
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
        Http::assertSentCount(15);
    }

    public function test_remote_kickoff_waits_exactly_five_hours_even_when_final_and_cache_is_cleared(): void
    {
        Log::spy();
        $this->travelTo(CarbonImmutable::parse('2026-12-31 05:59:59', 'UTC'));
        $this->scoreboard([$this->event()]);
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        $this->assertDatabaseCount('ppb_pick_results', 0);
        Log::shouldHaveReceived('info')->with('ppb.auto_judge', ['gid' => 1, 'reason' => 'NFL 開賽未滿 5 小時'])->once();
        Log::shouldNotHaveReceived('info', ['ppb.auto_judge', ['gid' => 1, 'reason' => '賽事已異動或無可判席位，略過']]);
        Cache::flush();
        $this->travel(1)->second();
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        $this->assertDatabaseHas('ppb_pick_results', ['game_id' => 1, 'result_state' => 2]);
    }

    public function test_g82_manual_nfl_alias_uses_local_fixture_and_retries_non_final_next_hour(): void
    {
        Log::spy();
        $this->travelTo(CarbonImmutable::parse('2026-12-29 06:00:00', 'UTC'));
        DB::table('ppb_games')->update(['league' => 'NFL', 'recommended_at' => '2026-12-28 03:00:00',
            'matchup_text' => 'NFL 紐約巨人@底特律獅', 'away_team' => '紐約巨人', 'home_team' => '底特律獅']);
        DB::table('ppb_submissions')->where('id', 3)->update(['recommend_pick' => '推 全場大小44.5大']);
        DB::table('ppb_sport_fixtures')->insert(['id' => 1101, 'starts_at' => '2026-12-29 01:15:00',
            'league' => '國家美式足球聯盟', 'away_team' => '紐約巨人', 'home_team' => '底特律獅']);
        $event = $this->event();
        $event['date'] = '2026-12-29T01:15Z';
        $event['competitions'][0]['competitors'][0]['team']['displayName'] = 'Detroit Lions';
        $event['competitions'][0]['competitors'][1]['team']['displayName'] = 'New York Giants';
        $event['status']['type'] = ['name' => 'STATUS_IN_PROGRESS', 'completed' => false];
        Http::fake(function ($request) use (&$event) {
            self::assertSame(self::URL.'20261228', $request->url());

            return Http::response(['events' => [$event]]);
        });
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        Http::assertNothingSent();
        Log::shouldHaveReceived('info')->with('ppb.auto_judge', ['gid' => 1, 'reason' => 'NFL 開賽未滿 5 小時'])->once();
        $this->travel(1)->hour();
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        Log::shouldHaveReceived('info')->with('ppb.auto_judge', ['gid' => 1, 'reason' => 'ESPN NFL not final'])->once();
        $this->assertDatabaseCount('ppb_pick_results', 0);
        $this->travel(1)->hour();
        $event['status']['type'] = ['name' => 'STATUS_FINAL', 'completed' => true];
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        $this->assertDatabaseHas('ppb_pick_results', ['game_id' => 1, 'result_state' => 1]);
        Http::assertSentCount(2);
    }

    public function test_alias_spelling_cannot_break_a_tie_between_local_fixtures(): void
    {
        DB::table('ppb_games')->update(['matchup_text' => '國家美式足球聯盟 芝加哥熊@綠灣包裝工']);
        foreach (['NFL', '國家美式足球聯盟'] as $league) {
            DB::table('ppb_sport_fixtures')->insert(['league' => $league, 'starts_at' => '2026-12-31 01:00:00',
                'away_team' => '芝加哥熊', 'home_team' => '綠灣包裝工']);
        }
        $this->scoreboard([$this->event()]);
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        Http::assertNothingSent();
        $this->assertDatabaseCount('ppb_pick_results', 0);
    }

    public function test_signed_team_short_name_is_a_spread_without_stealing_other_markets(): void
    {
        $game = ['away' => '舊金山四九人', 'home' => '堪薩斯酋長', 'play_type' => 1, 'play_value' => '+2.5'];
        $parser = new RecommendationParser;
        self::assertSame(['period' => '全場', 'side' => 'away', 'market' => '讓分', 'choice' => '客隊', 'line' => '-2.5'],
            $parser->parse($game, '推 49人-2.5'));
        self::assertSame('+2.5', $parser->parse($game, '推 酋長+2.5')['line']);
        self::assertSame('大小', $parser->parse($game, '推 總分大小44.5大')['market']);
        self::assertSame('角球', $parser->parse($game, '推 角球49人-2.5')['market']);
        foreach (['推 49人-2.5大', '推 49人+2.5小', '推 總分49人-2.5'] as $text) {
            self::assertNotSame('讓分', $parser->parse($game, $text)['market'] ?? null);
        }
    }

    public static function decemberGames(): array
    {
        return [
            [787, 71, '802', 24, '休士頓德州人', '費城老鷹', 'Houston Texans', 'Philadelphia Eagles', '2026-12-25T01:15Z', '12/25 09:15', 17, 13, '+7.5'],
            [790, 74, '804', 25, '洛杉磯公羊', '西雅圖海鷹', 'Los Angeles Rams', 'Seattle Seahawks', '2026-12-26T01:15Z', '12/26 09:15', 13, 20, '-3.5'],
            [797, 80, '814', 27, '舊金山四九人', '堪薩斯酋長', 'San Francisco 49ers', 'Kansas City Chiefs', '2026-12-27T21:25Z', '12/28 05:25', 9, 20, '+2.5'],
        ];
    }

    public static function decemberPicks(): array
    {
        $games = self::decemberGames();
        $games['G80 assignment 8210'] = [...$games[2], '推 49人-2.5', 2];

        return $games;
    }

    #[DataProvider('decemberPicks')]
    public function test_first_lookup_after_five_hours_settles_and_supplies_missing_dropdown_time(
        $id, $number, $lottery, $day, $away, $home, $awayName, $homeName, $utc, $taipei, $awayScore, $homeScore, $line, $pick = null, $expected = 1
    ): void {
        $this->travelTo(CarbonImmutable::parse($utc)->addHours(5)->subSecond());
        $matchup = "國家美式足球聯盟 $away@$home";
        DB::table('ppb_games')->update(['id' => $id, 'game_number' => $number, 'active_number' => $number,
            'recommended_at' => "2026-12-$day 08:00:00", 'matchup_text' => $matchup, 'away_team' => $away,
            'home_team' => $home, 'play_value' => $line, 'notes' => json_encode(['lottery_no' => $lottery])]);
        DB::table('ppb_assignments')->update(['game_id' => $id]);
        DB::table('ppb_submissions')->update(['game_id' => $id]);
        // Keep the three home-spread controls alongside assignment 8210.
        DB::table('ppb_submissions')->where('id', 3)->update(['recommend_pick' => $pick ?? "推 全場讓分 $home$line"]);
        $event = $this->event();
        $event['date'] = $utc;
        $event['competitions'][0]['competitors'] = [
            ['homeAway' => 'home', 'team' => ['displayName' => $homeName], 'score' => (string) $homeScore],
            ['homeAway' => 'away', 'team' => ['displayName' => $awayName], 'score' => (string) $awayScore],
        ];
        $date = CarbonImmutable::parse($utc)->tz('America/New_York')->format('Ymd');
        Http::fake(function ($request) use ($date, $event) {
            self::assertStringStartsWith(self::URL, $request->url());

            return Http::response(['events' => $request->url() === self::URL.$date ? [$event] : []]);
        });
        $list = app(LegacyUnsettledCount::class);
        $before = $list->snapshot();
        self::assertSame('—', $before['games'][0]['at']);
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        $this->assertDatabaseCount('ppb_pick_results', 0);
        $before['games'][0]['at'] = $taipei;
        self::assertSame($before, $list->snapshot());
        $this->travelTo(CarbonImmutable::parse('2026-12-28 08:00:00', 'UTC'));
        Cache::flush();
        $this->artisan('ppb:auto-judge')->assertSuccessful();
        $this->assertDatabaseHas('ppb_pick_results', ['game_id' => $id, 'result_state' => $expected]);
    }
}
