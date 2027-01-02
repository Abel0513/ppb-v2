<?php
namespace App\Services\Ppb\Schedule;

use App\Models\PpbGame;
use App\Services\Ppb\Fixtures\FixtureIdentity;
use App\Services\Ppb\{GameMatchup,GameStartTime};
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{Cache,DB,Http};

/**
 * Backup lottery-number lookup through the configured Taiwan lookup API.
 * Only used from 30 minutes before the game's scheduled recommendation time (recommended_at).
 */
class LotteryBackupLookup
{
    public const LEAD_MINUTES = 30;

    public function configured(): bool
    {
        $url = config('ppb_schedule.lottery_backup_url');
        $token = config('ppb_schedule.lottery_backup_token');
        return is_string($url) && trim($url) !== '' && is_string($token) && trim($token) !== '';
    }

    /** The window opens 30 minutes before 排班推薦時間 (recommended_at), not kickoff. */
    public function windowOpen(PpbGame $game): bool
    {
        if ($game->recommended_at === null) return false;
        return CarbonImmutable::now()->gte($game->recommended_at->toImmutable()->utc()->subMinutes(self::LEAD_MINUTES));
    }

    /** Let fillFromBackup audit lookup failures as unavailable, separately from a completed match. */
    public function lookup(PpbGame $game): ?string
    {
        if (!$this->configured() || !$this->windowOpen($game)) return null;
        $fixture = $game->fixture_id ? DB::table('ppb_sport_fixtures')->where('id', $game->fixture_id)->first() : null;
        $teams = GameMatchup::resolve($game, $fixture);
        $away = JbotTeam::key($teams['away']);
        $home = JbotTeam::key($teams['home']);
        if ($away === '' || $home === '') return null;
        $games = $this->numberedGames();
        $start = app(GameStartTime::class)->actual($game);
        $window = max(0, (int) config('ppb_schedule.jbot_match_window_minutes', 15)) * 60;
        $found = [];
        $identity=app(FixtureIdentity::class);
        $sport=FixtureIdentity::sport((string)($fixture->sport??$game->sport),$teams['league']);
        foreach ($games as $g) {
            if (!is_array($g) || !is_string($g['away'] ?? null) || !is_string($g['home'] ?? null)) continue;
            $number = $g['lottery_no'] ?? null;
            $number = is_int($number) || is_string($number) ? trim((string) $number) : '';
            if (!preg_match('/^[0-9]{1,10}$/D', $number) || in_array($number, ['0', '8888'], true)) continue;
            if (JbotTeam::key($g['away']) !== $away || JbotTeam::key($g['home']) !== $home) {
                if (!$start || !$sport || ($g['league']??null)!==$teams['league'] || !is_string($g['sport']??null)
                    || FixtureIdentity::sport($g['sport'],$teams['league'])!==$sport
                    || !$identity->sameTeams($sport,$teams['league'],$teams,$g)) continue;
            }
            $kickoff = null;
            if (is_string($g['kickoff'] ?? null) && trim($g['kickoff']) !== '') {
                try { $kickoff = CarbonImmutable::parse($g['kickoff']); } catch (\Throwable) {}
            }
            if ($start) {
                if (!$kickoff || abs($kickoff->timestamp - $start->timestamp) > $window) continue;
            } else {
                // No local kickoff: only games that start after the recommendation time.
                if (!$kickoff || $kickoff->lte($game->recommended_at->toImmutable())) continue;
            }
            $found[$number] = true;
        }
        return count($found) === 1 ? (string) array_key_first($found) : null;
    }

    private function numberedGames(): array
    {
        $key = 'ppb:lottery-backup:numbered';
        $cached = Cache::get($key);
        if (is_array($cached)) return $cached;
        $url = rtrim(trim((string) config('ppb_schedule.lottery_backup_url')), '/').'/lottery-numbers';
        $res = Http::withToken(trim((string) config('ppb_schedule.lottery_backup_token')))
            ->acceptJson()->withoutRedirecting()->timeout(30)->get($url);
        if ($res->status() !== 200 || strlen($res->body()) > 8000000) {
            throw new \RuntimeException('Backup lottery list unavailable');
        }
        // Preserve the distinction between an empty JSON list [] and an invalid object {}.
        $json = json_decode($res->body());
        if (($json->ok ?? null) !== true || !is_array($json->numbered_games ?? null)) {
            throw new \UnexpectedValueException('Invalid backup lottery list');
        }
        $games = array_map(static fn ($row) => (array) $row, $json->numbered_games);
        Cache::put($key, $games, 120);
        return $games;
    }
}
