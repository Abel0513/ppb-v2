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
