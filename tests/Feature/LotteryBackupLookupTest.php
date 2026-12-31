<?php
namespace Tests\Feature;

use App\Models\PpbGame;
use App\Services\Ppb\Schedule\UploadLotteryNumber;
use Illuminate\Support\Facades\{Cache,DB,Http,Schema};
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

class LotteryBackupLookupTest extends TestCase
{
    use LineBusinessFixture;
    private const BACKUP = 'https://backup.example.test';

    private function prepare(string $recommendedIn): void
    {
        $this->businessDatabase(); Cache::flush();
        \Illuminate\Support\Sleep::fake();
        Schema::table('ppb_games', function ($t) {
            $t->unsignedBigInteger('fixture_id')->nullable();
            $t->string('matchup_mode')->nullable();
            $t->string('league')->nullable();
            $t->string('sport')->nullable();
        });
        Schema::create('ppb_sport_fixtures', function ($t) {
            $t->id(); $t->string('sport'); $t->string('league'); $t->string('away_team'); $t->string('home_team'); $t->dateTime('starts_at')->nullable();
        });
        DB::table('ppb_sport_fixtures')->insert(['id' => 1, 'sport' => '籃球', 'league' => '美國職籃', 'away_team' => 'A', 'home_team' => 'H', 'starts_at' => now('UTC')->addHours(5)]);
        DB::table('ppb_games')->where('id', 1)->update(['fixture_id' => 1, 'starts_at' => now('UTC')->addHours(5),
            'recommended_at' => now('UTC')->add($recommendedIn), 'notes' => json_encode(['keep' => 'preserved'])]);
        config(['ppb_schedule.jbot_enabled' => true, 'ppb_schedule.jbot_token' => 'synthetic-test-only',
            'ppb_schedule.lottery_backup_url' => self::BACKUP, 'ppb_schedule.lottery_backup_token' => 'synthetic-backup-token']);
    }

    public static function skippedLookups(): array
    {
        return [
            'connection failure' => ['connection', 'UNAVAILABLE'],
            'timeout' => ['timeout', 'UNAVAILABLE'],
            'HTTP error' => ['http', 'UNAVAILABLE'],
            'invalid JSON' => ['json', 'UNAVAILABLE'],
            'unsuccessful response' => ['failed', 'UNAVAILABLE'],
            'missing list' => ['missing', 'UNAVAILABLE'],
            'object instead of list' => ['object', 'UNAVAILABLE'],
            'empty list' => ['empty', 'NO_MATCH'],
            'different teams' => ['different', 'NO_MATCH'],
            'multiple matching numbers' => ['ambiguous', 'NO_MATCH'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('skippedLookups')]
    public function test_backup_audit_distinguishes_unavailable_list_from_no_unique_match(string $case, string $reason): void
    {
        $this->prepare('10 minutes');
        config(['ppb_schedule.jbot_enabled' => false]);
        $before = PpbGame::findOrFail(1)->getAttributes();
        $game = ['away' => 'A', 'home' => 'H', 'kickoff' => now('Asia/Taipei')->addHours(5)->toIso8601String()];
        Http::fake([self::BACKUP.'/*' => fn () => match ($case) {
            'connection', 'timeout' => throw new \Illuminate\Http\Client\ConnectionException($case.' synthetic-backup-token'),
            'http' => Http::response('private response', 503),
            'json' => Http::response('invalid JSON'),
            'failed' => Http::response(['ok' => false, 'numbered_games' => []]),
            'missing' => Http::response(['ok' => true]),
            'object' => Http::response('{"ok":true,"numbered_games":{}}'),
            'empty' => Http::response(['ok' => true, 'numbered_games' => []]),
            'different' => Http::response(['ok' => true, 'numbered_games' => [['away' => 'X', 'lottery_no' => '802'] + $game]]),
            'ambiguous' => Http::response(['ok' => true, 'numbered_games' => [
                ['lottery_no' => '802'] + $game, ['lottery_no' => '803'] + $game,
            ]]),
        }]);

        self::assertFalse(app(UploadLotteryNumber::class)->fill(1));
        self::assertSame($before, PpbGame::findOrFail(1)->getAttributes());
        $event = DB::table('ppb_schedule_events')->where('game_id', 1)->where('event', 'line.lottery_backup_skipped')->sole();
        self::assertSame(['code' => 'LOTTERY_BACKUP_BACKUP_'.$reason], json_decode($event->detail_json, true));
    }

    public static function autosaves(): array
    {
        return [['/liff/upload/autosave', '原備註'], ['/analyst/autosave', '{"lottery_no":"8888","keep":"原備註"}']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('autosaves')]
    public function test_autosave_returns_revision_before_slow_backup_and_survives_later_fill(string $path, string $notes): void
    {
        $this->prepare('10 minutes');
        config(['app.url' => 'https://ppbaos.com']);
        DB::table('ppb_games')->where('id', 1)->update([
            'fixture_id' => null, 'starts_at' => null, 'matchup_mode' => 'manual',
            'sport' => 'other', 'league' => '未對照聯盟', 'notes' => $notes,
        ]);
        $responses = [];
        $calls = [];
        // HTTP tests run termination before postJson returns. Observe the response at the kernel boundary.
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Foundation\Http\Events\RequestHandled::class,
            function ($event) use (&$responses) {
                $responses[] = $event->response->getContent();
            });
        Http::fake([self::BACKUP.'/*' => function () use (&$calls, &$responses) {
            $calls[] = count($responses);
            $this->travel(30)->seconds();
            if (count($calls) === 1) throw new \Illuminate\Http\Client\ConnectionException('timeout');
            return Http::response(['ok' => true, 'numbered_games' => [[
                'lottery_no' => '802', 'away' => 'A', 'home' => 'H',
                'kickoff' => now('Asia/Taipei')->addHours(5)->toIso8601String(),
            ]]]);
        }]);

        $save = fn ($revision, $text) => $this->postJson('https://ppbaos.com'.$path, [
            'pick_id' => 3, 'revision_token' => $revision, 'recommend_pick' => '推主隊', 'short_analysis' => $text,
        ]);
        $initial = $this->token(3);
        $first = $save($initial, '第一版')->assertOk()->json('revision_token');
        self::assertNotSame($initial, $first);
        self::assertSame($first, json_decode($responses[0], true)['revision_token']);
        if ($path === '/analyst/autosave') {
            self::assertSame([], $calls);
            app(\App\Services\Ppb\Schedule\UploadLotteryNumber::class)->fill(1);
        }
        self::assertSame([1], $calls);
        self::assertSame($notes, PpbGame::find(1)->notes);

        $second = $save($first, '第二版')->assertOk()->json('revision_token');
        if ($path === '/analyst/autosave') {
            self::assertSame([1], $calls);
            app(\App\Services\Ppb\Schedule\UploadLotteryNumber::class)->fill(1);
        }
        self::assertSame([1, 2], $calls);
        self::assertSame('802', PpbGame::find(1)->lotteryNumber());
        $third = $save($second, '第三版')->assertOk()->json('revision_token');
        self::assertSame([1, 2], $calls);
        $save($second, '過期稿')->assertConflict();
        DB::table('ppb_games')->where('id', 1)->update(['notes' => '{"lottery_no":"802","keep":"後台修改"}']);
        $save($third, '覆寫')->assertConflict();
        self::assertSame('第三版', DB::table('ppb_submissions')->where('assignment_id', 3)->value('analysis_text'));
    }

    private function fake(array $jbotRows): void
    {
        Http::fake([
            'api.sportsbot.tech/*' => Http::response(['data' => $jbotRows]),
            'backup.example.test/*' => Http::response(['ok' => true, 'numbered_games' => [
                ['lottery_no' => '802', 'sport' => '籃球', 'league' => '美國職籃', 'away' => 'A', 'home' => 'H',
                    'kickoff' => now('Asia/Taipei')->addHours(5)->toIso8601String()],
                ['lottery_no' => '803', 'sport' => '籃球', 'league' => '美國職籃', 'away' => 'X', 'home' => 'Y',
                    'kickoff' => now('Asia/Taipei')->addHours(5)->toIso8601String()],
            ], 'schedule_games_without_numbers' => []]),
        ]);
    }

    private function backupCalls(): int
    {
        return Http::recorded(fn ($request) => str_contains($request->url(), 'backup.example.test'))->count();
    }

    public function test_backup_is_not_called_before_thirty_minutes_before_recommendation_time(): void
    {
        $this->prepare('2 hours'); // window opens in 90 minutes; kickoff is 5 hours away
        $this->fake([]);
        self::assertFalse(app(UploadLotteryNumber::class)->fill(1));
        self::assertFalse(app(UploadLotteryNumber::class)->fill(1, scheduled: true));
        self::assertSame(0, $this->backupCalls());
        self::assertNull(PpbGame::find(1)->lotteryNumber());

        $this->travel(89)->minutes(); // one minute before the window
        self::assertFalse(app(UploadLotteryNumber::class)->fill(1, scheduled: true));
        self::assertSame(0, $this->backupCalls());
        self::assertNull(PpbGame::find(1)->lotteryNumber());
    }

    public function test_backup_fills_from_thirty_minutes_before_recommendation_time_when_jbot_cannot(): void
    {
        $this->prepare('2 hours');
        $this->fake([]);
        $this->travel(90)->minutes(); // exactly recommended_at - 30 minutes
        self::assertTrue(app(UploadLotteryNumber::class)->fill(1, scheduled: true));
        self::assertSame(1, $this->backupCalls());
        self::assertSame('802', PpbGame::find(1)->lotteryNumber());
        self::assertSame('preserved', json_decode(PpbGame::find(1)->notes, true)['keep']);
        Http::assertSent(fn ($request) => !str_contains($request->url(), 'backup.example.test')
            || ($request->hasHeader('Authorization', 'Bearer synthetic-backup-token') && str_ends_with($request->url(), '/lottery-numbers')));
    }

    public function test_jbot_success_inside_window_does_not_use_backup(): void
    {
        $this->prepare('10 minutes');
        $this->fake([['id' => '335', 'away' => 'A', 'home' => 'H', 'time' => now('Asia/Taipei')->addHours(5)->toDateTimeString()]]);
        self::assertTrue(app(UploadLotteryNumber::class)->fill(1));
        self::assertSame('335', PpbGame::find(1)->lotteryNumber());
        self::assertSame(0, $this->backupCalls());
    }

    public function test_window_uses_recommendation_time_not_kickoff(): void
    {
        // Kickoff is 5 hours away, but the recommendation time is 20 minutes away: window already open.
        $this->prepare('20 minutes');
        $this->fake([]);
        self::assertTrue(app(UploadLotteryNumber::class)->fill(1));
        self::assertSame('802', PpbGame::find(1)->lotteryNumber());
    }
}
