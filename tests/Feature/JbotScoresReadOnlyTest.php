<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Ppb\Judging\JbotDiagnostic;
use App\Services\Ppb\Judging\JbotScoresClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

final class JbotScoresReadOnlyTest extends TestCase
{
    public function test_no_implicit_execution_or_embedded_replay(): void
    {
        Http::preventStrayRequests();
        $this->artisan('ppb:jbot-judge')->assertExitCode(2);
        $this->artisan('ppb:jbot-judge --dry-run --n=0')->assertExitCode(2);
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

    public function test_daily_limit_prevents_calls(): void
    {
        Http::fake();
        config(['cache.default' => 'array', 'ppb_schedule.jbot_token' => bin2hex(random_bytes(16))]);
        Cache::put('ppb:jbot:daily:'.now('Asia/Taipei')->format('Y-m-d'), 300);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('JBOT_LOCAL_CAP sport=NBA date=2026-12-16 request=1');
        (new JbotScoresClient)->finalFor('NBA', '2026-12-16', '美國職籃', 'A', 'B');
    }

    private function retryClient(): JbotScoresClient
    {
        config(['cache.default' => 'array', 'ppb_schedule.jbot_token' => bin2hex(random_bytes(16)),
            'ppb_schedule.jbot_min_interval_seconds' => 5, 'ppb_schedule.jbot_daily_call_cap' => 300]);
        $this->travelTo(now('Asia/Taipei')->setTime(12, 0));
        Sleep::fake(true, true);
        Http::preventStrayRequests();

        return new JbotScoresClient;
    }

    public function test_retries_same_lookup_with_header_then_default_delay(): void
    {
        $client = $this->retryClient();
        $start = now()->getTimestamp();
        $row = ['league' => '美國職籃', 'away' => 'A', 'home' => 'B', 'status' => 'Final', 'result' => ['away' => ['score' => 120], 'home' => ['score' => 111]]];
        Http::fakeSequence()->push('slow down', 429, ['Retry-After' => '12'])->push('still busy', 429)->push([$row]);
        self::assertSame(111, $client->finalFor('NBA', '2026-12-16', '美國職籃', 'A', 'B')['result']['home']['score']);
        self::assertSame(72, now()->getTimestamp() - $start);
        self::assertSame(3, Cache::get('ppb:jbot:daily:'.now('Asia/Taipei')->format('Y-m-d')));
        Http::assertSentCount(3);
        foreach (Http::recorded() as [$request]) {
            self::assertSame('https://api.sportsbot.tech/v2/scores?sport=NBA&date=2026-12-16', $request->url());
        }
    }

    public function test_third_429_stops_with_diagnostics(): void
    {
        $client = $this->retryClient();
        $start = now()->getTimestamp();
        Http::fakeSequence()->push('busy', 429, ['Retry-After' => gmdate(DATE_RFC7231, $start + 15)])
            ->push('busy', 429, ['Retry-After' => '8'])->push('busy', 429, ['Retry-After' => '7']);
        try {
            $client->finalFor('NBA', '2026-12-16', '美國職籃', 'A', 'B');
            self::fail('Expected 429');
        } catch (\RuntimeException $error) {
            self::assertSame('JBOT_HTTP_429 sport=NBA date=2026-12-16 request=3 attempt=3 Retry-After=7 body=busy', $error->getMessage());
        }
        self::assertSame(23, now()->getTimestamp() - $start);
        Http::assertSentCount(3);
    }

    public function test_retry_cannot_bypass_run_budget(): void
    {
        $client = $this->retryClient();
        $client->setBudget(1);
        Http::fakeSequence()->push('busy', 429);
        $this->expectExceptionMessage('JBOT_RUN_BUDGET sport=NBA date=2026-12-16 request=2');
        $client->finalFor('NBA', '2026-12-16', '美國職籃', 'A', 'B');
    }

    public function test_retry_checks_daily_limit_before_sending_again(): void
    {
        $client = $this->retryClient();
        config(['ppb_schedule.jbot_daily_call_cap' => 1]);
        Http::fakeSequence()->push('busy', 429);
        try {
            $client->finalFor('NBA', '2026-12-16', '美國職籃', 'A', 'B');
            self::fail('Expected local cap');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('JBOT_LOCAL_CAP sport=NBA date=2026-12-16 request=2 attempt=2 used=1 cap=1 sent=no', $e->getMessage());
        }
        Http::assertSentCount(1);
    }

    public function test_misses_are_cached_and_next_date_can_succeed(): void
    {
        $client = $this->retryClient();
        Http::fakeSequence()->push('', 404)->push(['error' => 'unsupported_sport'], 422)->push([
            ['league' => '美國職籃', 'away' => 'A', 'home' => 'B', 'status' => 'Final', 'result' => ['away' => ['score' => 120], 'home' => ['score' => 111]]],
        ]);
        foreach (['16', '16', '15'] as $day) {
            self::assertNull($client->finalFor('NBA', "2026-12-$day", '美國職籃', 'A', 'B'));
        }
        self::assertNotNull($client->finalFor('NBA', '2026-12-14', '美國職籃', 'A', 'B'));
        Http::assertSentCount(3);
    }

    public function test_preview_masks_private_fields_before_character_limit(): void
    {
        $secret = bin2hex(random_bytes(16));
        config(['ppb_schedule.jbot_token' => $secret]);
        $preview = JbotDiagnostic::preview(json_encode(['email' => 'test@example.invalid', 'access_token' => 'private-value', 'msg' => str_repeat('球', 400)]));
        self::assertSame(300, mb_strlen($preview));
        self::assertStringNotContainsString('@', $preview);
        self::assertStringNotContainsString('private-value', $preview);
        self::assertSame(str_repeat('球', 295).'[reda', JbotDiagnostic::preview(str_repeat('球', 295).$secret));
    }
}
