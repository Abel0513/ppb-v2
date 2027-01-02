<?php

namespace App\Console\Commands;

use App\Services\Ppb\Fixtures\FixtureFeed;
use App\Services\Ppb\Fixtures\FixtureIdentity;
use App\Services\Ppb\Fixtures\FixtureImport;
use App\Services\Ppb\Fixtures\ScoreBreakdown;
use App\Services\Ppb\Fixtures\SettlementWindow;
use App\Services\Ppb\Judging\FinalScoreJudge;
use App\Services\Ppb\Judging\RecommendationParser;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/** Offline verification: inspect the same cached day, never spend a JBOT request or save a result. */
final class CsdaFixtureReplay extends Command
{
    protected $signature = 'ppb:csda-fixture-replay {sport} {league} {pick} {--date=}';

    protected $description = '唯讀回放最近有完整日快取的賽果及指定玩法';

    public function handle(FixtureIdentity $identity, RecommendationParser $parser, FinalScoreJudge $judge): int
    {
        $sport = $this->argument('sport');
        $league = $this->argument('league');
        $date = $this->option('date');
        if ($date && (! preg_match('/^\d{4}-\d\d-\d\d$/D', $date) || date_parse($date)['warning_count'] || date_parse($date)['error_count'])) {
            return self::INVALID;
        }
        $today = CarbonImmutable::today('Asia/Taipei');
        foreach ($date ? [$date] : array_map(fn ($i) => $today->subDays($i)->toDateString(), range(0, 44)) as $day) {
            $odds = Cache::get("ppb:jbot:v1:$sport:$day")['rows'] ?? Cache::get("ppb:jbot:v1:$sport:$day:stale")['rows'] ?? Cache::get("ppb:substitute:odds:$sport:$day") ?? [];
            $rows = Cache::get("ppb:auto-judge:scores:v1:$sport:$day")['rows'] ?? Cache::get("ppb:substitute:history:$sport:$day") ?? [];
            $games = [];
            foreach ($rows as $row) {
                if (! is_array($row) || ! is_string($row['league'] ?? null) || ! is_string($row['home'] ?? null) || ! is_string($row['away'] ?? null)
                    || FixtureIdentity::league($sport, $row['league']) !== FixtureIdentity::league($sport, $league)) {
                    continue;
                }
                $start = FixtureIdentity::kickoff($row['time'] ?? null, $day);
                if ($start) {
                    $games[] = ['sport' => $sport, 'start' => $start, 'play_type' => 0, 'play_value' => null] + $row;
                }
            }
            foreach ($games as $game) {
                $score = FixtureImport::normalize($game);
                if (! $score || $score['status'] !== 'Final' || count(array_filter($games, fn ($g) => $identity->matches($game, $g))) !== 1) {
                    continue;
                }
                $number = FixtureFeed::number($game['lottery_no'] ?? null);
                if (! $number) {
                    $matches = array_filter($odds, fn ($r) => is_array($r) && is_string($r['league'] ?? null) && is_string($r['away'] ?? null) && is_string($r['home'] ?? null)
                        && ($start = FixtureIdentity::kickoff($r['time'] ?? null, $day)) && $identity->matches($game, ['sport' => $sport, 'start' => $start] + $r));
                    if (count($matches) !== 1) {
                        continue;
                    }
                    $number = FixtureFeed::number(reset($matches)['id'] ?? null);
                }
                if (! $number) {
                    continue;
                }
                $score['eligibility'] = SettlementWindow::state($sport, $game['start'], $score);
                $decision = $judge->judge($parser->parse($game, $this->argument('pick')), $sport, $score);
                $this->line(json_encode(['league' => $game['league'], 'away' => $game['away'], 'home' => $game['home'], 'utc' => $game['start'],
                    'lottery_no' => $number, 'status' => 'finished', 'decision' => $decision] + ScoreBreakdown::split($sport, $score), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

                return self::SUCCESS;
            }
        }
        $this->warn('無唯一且含編號、終場比分的日快取，未驗證。');

        return self::FAILURE;
    }
}
