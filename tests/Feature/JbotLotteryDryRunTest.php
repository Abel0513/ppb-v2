<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Ppb\Judging\JbotScoresClient;
use App\Services\Ppb\Judging\LegacyRecommendations;
use App\Services\Ppb\Judging\PredictionFile;
use App\Services\Ppb\Judging\RecommendationJudging;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

final class JbotLotteryDryRunTest extends TestCase
{
    private array $games;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array', 'ppb_schedule.jbot_token' => bin2hex(random_bytes(16))]);
        Sleep::fake(true, true);
        Http::preventStrayRequests();
        $this->games = json_decode(file_get_contents(base_path('tests/Fixtures/legacy/jbot-20261217.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    // The supplied extract lacks actual lottery numbers and raw snapshots.
    private function schedule(array $game, string $number): array
    {
        return ['lottery_no' => $number, 'fixture_snapshot' => json_encode([
            'lottery_no' => $number, 'game_time' => $game['start'], 'league' => $game['league'],
            'away' => $game['away'], 'home' => $game['home'],
        ]), 'recommended_time' => '2000-01-01 16:00:00', 'matchup' => 'ignore this text'];
    }

    public function test_official_date_drives_lookup_for_all_ten_games(): void
    {
        $input = $days = [];
        foreach ($this->games as $i => $game) {
            $number = sprintf('%04d', $i + 1);
            $fixture = (new LegacyRecommendations)->fixture($this->schedule($game, $number));
            $input[] = $fixture + array_intersect_key($game, array_flip(['gid', 'play_type', 'play_value', 'picks']));
            $url = 'https://api.sportsbot.tech/v2/scores?sport='.$game['sport'].'&date='.substr($game['start'], 0, 10);
            $days[$url][] = ['lottery_no' => $number] + array_intersect_key($game, array_flip(['league', 'away', 'home'])) + $game['jbot'];
        }
        Http::fake(array_map(fn ($rows) => Http::response(['data' => $rows]), $days));
        $batch = app(RecommendationJudging::class)->run($input, 10, 30, fn () => self::fail('Unexpected skip'));
        self::assertSame(10, $batch['finished']);
        self::assertCount(60, $batch['rows']);
        self::assertSame('0001', $batch['rows'][0]['lottery_no']);
        self::assertNull($batch['stopped']);
        Http::assertSentCount(count($days));
    }

    public function test_incomplete_or_conflicting_snapshot_is_excluded_before_http(): void
    {
        $row = $this->schedule($this->games[0], '0123');
        $fixture = json_decode($row['fixture_snapshot'], true);
        $input = [];
        foreach (['lottery_no', 'league', 'home', 'away', 'game_time'] as $key) {
            $candidate = $row;
            if ($key === 'lottery_no') {
                unset($candidate[$key]);
            } else {
                $candidate['fixture_snapshot'] = json_encode(array_diff_key($fixture, [$key => true]));
            }
            $input[] = ['gid' => count($input) + 1] + (new LegacyRecommendations)->fixture($candidate);
        }
        foreach ([['lottery_no' => '123'], ['game_time' => '2026-02-30 00:00:00']] as $change) {
            $row['fixture_snapshot'] = json_encode($change + $fixture);
            $input[] = ['gid' => count($input) + 1] + (new LegacyRecommendations)->fixture($row);
        }
        $events = [];
        $batch = app(RecommendationJudging::class)->run($input, 10, 30, function ($skip) use (&$events) {
            $events[] = $skip;
        });
        self::assertSame($events, $batch['skipped']);
        self::assertCount(7, $events);
        Http::assertNothingSent();
    }

    public function test_selects_only_the_requested_number_and_converts_offset_to_taipei(): void
    {
        $row = $this->schedule($this->games[0], '0123');
        $fixture = json_decode($row['fixture_snapshot'], true);
        $fixture['game_time'] = '2026-12-15T18:00:00Z';
        $row['fixture_snapshot'] = json_encode([['lottery_no' => '123', 'home' => 'other'] + $fixture, $fixture]);
        $selected = (new LegacyRecommendations)->fixture($row);
        self::assertSame('2026-12-16', $selected['date']);
        self::assertSame($fixture['home'], $selected['home']);
        $row['fixture_snapshot'] = json_encode([$fixture, $fixture]);
        self::assertArrayHasKey('excluded', (new LegacyRecommendations)->fixture($row));
        Http::fakeSequence()->push([['lottery_no' => '123'] + $fixture + $this->games[0]['jbot']]);
        $client = new JbotScoresClient;
        self::assertNull($client->finalFor('NBA', $selected['date'], $selected['league'], $selected['away'], $selected['home'], $selected['lottery_no']));
        self::assertSame('JBOT lottery_no mismatch', $client->reason());
    }

    public function test_budget_stop_with_zero_matches_retains_skips_but_has_no_reportable_rows(): void
    {
        $game = $this->games[0];
        $fixture = json_decode($this->schedule($game, '0010')['fixture_snapshot'], true);
        unset($fixture['lottery_no']);
        $fixture['game_time'] = '2026-12-16 00:05:00';
        $identity = (new LegacyRecommendations)->fixture(['lottery_no' => '0010', 'fixture_snapshot' => json_encode($fixture)]);
        self::assertSame('2026-12-16', $identity['date']);
        Http::fakeSequence()->push([]);
        $batch = app(RecommendationJudging::class)->run([
            $identity + $game,
            ['gid' => 759, 'date' => '2026-12-15'] + $identity + $game,
        ], 30, 1, static function (array $skip): void {
            self::assertSame(760, $skip['gid']);
        });
        Http::assertSentCount(1);
        self::assertSame(0, $batch['finished']);
        self::assertSame([], $batch['rows']);
        self::assertSame([760], array_column($batch['skipped'], 'gid'));
        self::assertStringContainsString('request=2', $batch['stopped']);
        $dir = sys_get_temp_dir().'/jbot-'.bin2hex(random_bytes(8));
        mkdir($dir, 0700);
        $path = $dir.'/empty.json';
        try {
            $file = new PredictionFile;
            $digest = $file->save($path, $batch);
            self::assertSame(hash_file('sha256', $path), $digest);
            self::assertSame($batch, json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR));
            $this->expectExceptionMessage('batch');
            $file->load($path, $digest);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
            rmdir($dir);
        }
    }

    public function test_budget_stop_preserves_prior_predictions_and_skips_for_report(): void
    {
        $game = $this->games[0];
        $identity = (new LegacyRecommendations)->fixture($this->schedule($game, '0123'));
        $input = $identity + $game;
        Http::fakeSequence()->push([array_intersect_key($identity, array_flip(['away', 'home', 'league'])) + $game['jbot']]);
        $skips = [];
        $batch = app(RecommendationJudging::class)->run([
            $input, ['gid' => 759, 'excluded' => 'missing fixture_snapshot'],
            ['gid' => 758, 'date' => '2026-12-15'] + $input,
        ], 3, 1, function ($skip) use (&$skips) {
            $skips[] = $skip;
        });
        self::assertSame(1, $batch['finished']);
        self::assertSame([['gid' => 759, 'reason' => 'missing fixture_snapshot']], $skips);
        self::assertSame($skips, $batch['skipped']);
        self::assertStringStartsWith('JBOT_RUN_BUDGET', $batch['stopped']);
        self::assertCount(6, $batch['rows']);
        Http::assertSentCount(1);
        $dir = sys_get_temp_dir().'/jbot-'.bin2hex(random_bytes(8));
        mkdir($dir, 0700);
        $path = $dir.'/partial.json';
        try {
            $file = new PredictionFile;
            $digest = $file->save($path, $batch);
            self::assertSame(hash_file('sha256', $path), $digest);
            self::assertSame($batch, $file->load($path, $digest));
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
            rmdir($dir);
        }
    }
}
