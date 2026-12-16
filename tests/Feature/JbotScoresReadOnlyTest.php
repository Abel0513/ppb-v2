<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Ppb\Judging\JbotScoresClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class JbotScoresReadOnlyTest extends TestCase
{
    public function test_replay_is_offline_and_honors_limit(): void
    {
        Http::preventStrayRequests();
        $this->artisan('ppb:jbot-judge --fixture --n=1')
            ->expectsOutput('| overall | 6 / 6 | 100.0% | 0 |')->assertSuccessful();
        $this->artisan('ppb:jbot-judge --fixture')
            ->expectsOutput('| overall | 59 / 59 | 100.0% | 1 |')->assertSuccessful();
        $this->artisan('ppb:jbot-judge --fixture --n=11')->assertExitCode(2);
    }

    public function test_one_request_per_day_and_exact_unique_final_only(): void
    {
        config(['cache.default' => 'array', 'ppb_schedule.jbot_token' => bin2hex(random_bytes(16))]);
        $row = ['league' => '美國職籃', 'away' => 'A', 'home' => 'B', 'status' => 'Final', 'result' => ['away' => ['score' => 120], 'home' => ['score' => 111]]];
        $duplicate = ['home' => 'C'] + $row;
        Http::fake(['https://api.sportsbot.tech/*' => Http::response(['data' => [$row, $duplicate, $duplicate, ['home' => 'D', 'status' => 'Live'] + $row]])]);
        $client = new JbotScoresClient;
        $lookup = fn ($home) => $client->finalFor('NBA', '2026-12-16', '美國職籃', 'A', $home);
        self::assertSame(111, $lookup('B')['result']['home']['score']);
        self::assertNull($lookup('C'));
        self::assertNull($lookup('D'));
        self::assertNull($lookup('E'));
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.sportsbot.tech/v2/scores?sport=NBA&date=2026-12-16' && $request->hasHeader('X-JBot-Token'));
        Http::assertSentCount(1);
    }

    public function test_daily_limit_and_database_store_prevent_calls(): void
    {
        Http::fake();
        config(['cache.default' => 'array', 'ppb_schedule.jbot_token' => bin2hex(random_bytes(16))]);
        Cache::put('ppb:jbot:daily:'.now('Asia/Taipei')->format('Y-m-d'), 300);
        foreach (['array', 'database'] as $store) {
            config(['cache.default' => $store]);
            self::assertNull((new JbotScoresClient)->finalFor('NBA', '2026-12-16', '美國職籃', 'A', 'B'));
        }
        Http::assertNothingSent();
    }
}
