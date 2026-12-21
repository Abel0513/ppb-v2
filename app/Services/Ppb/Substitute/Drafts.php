<?php

namespace App\Services\Ppb\Substitute;

use App\Models\PpbGame;
use App\Services\Ppb\GameStartTime;
use App\Services\Ppb\Line\ExpertRecommendConsensus;
use Illuminate\Support\Facades\Cache;

final class Drafts
{
    public function __construct(private GameStartTime $clock) {}

    public function supports(PpbGame $game): bool
    {
        $fixture = $this->clock->fixture($game);
        return $fixture && in_array($this->sport($fixture), ['NBA', 'BSK', 'FTB'], true);
    }

    private function sport(object $f): ?string
    {
        return config('ppb_schedule.jbot_sport_map.leagues', [])[$f->league] ?? config('ppb_schedule.jbot_sport_map.sports', [])[$f->sport] ?? null;
    }

    public function context(PpbGame $game): ?array
    {
        $f = $this->clock->fixture($game);
        $start = $this->clock->actual($game, $f);
        if (! $f || ! $start || $game->status !== 'scheduled') {
            return null;
        }
        $sport = $this->sport($f);
        $away = trim($f->away_team);
        $home = trim($f->home_team);
        if (! in_array($sport, ['NBA', 'BSK', 'FTB'], true) || ! $away || ! $home || $away === $home) {
            return null;
        }
        $awayShort = $this->short($away);
        $homeShort = $this->short($home);
        if (str_contains($awayShort, $homeShort) || str_contains($homeShort, $awayShort)) {
            $awayShort = $away;
            $homeShort = $home;
        }

        $line = ExpertRecommendConsensus::halfWidth(trim((string) $game->play_value));

        return compact('sport', 'away', 'home', 'awayShort', 'homeShort', 'start') + [
            'number' => (string) $game->lotteryNumber(), 'fixture' => $f->id, 'league' => $f->league,
            'type' => $game->play_type, 'line' => is_numeric($line) ? (float) $line : null, 'raw' => $game->play_value, 'market' => $game->market_type];
    }

    private function short(string $team): string
    {
        $special = ['首爾SK騎士' => '首爾SK', '鹿島鹿角' => '鹿島', '町田澤維亞' => '町田'];
        if (isset($special[$team])) {
            return $special[$team];
        }
        if (preg_match('/(76人|獨行俠|灰狼|湖人|活塞|太陽|金塊|拓荒者|馬刺|騎士|老鷹|魔術|勇士|塞爾提克|火箭|公牛|國王|鵜鶘|黃蜂|巫師|尼克|籃網|快艇|雷霆|爵士|暴龍|熱火|溜馬|公鹿|灰熊)$/u', $team, $m)) {
            return $m[1];
        }

        return $team;
    }

    public function vacant(object $p): bool
    {
        if (!in_array($p->kind, ['pick', 'bonus'], true) || !$p->current_analyst_id) return false;
        if ($p->submission_status === 'draft') return true;

        return in_array($p->submission_status, [null, 'legacy_imported', 'submitted'], true)
            && trim((string) $p->recommend_pick) === '' && trim((string) $p->analysis_text) === '';
    }

    public function key(PpbGame $game, array $g, object $p): string
    {
        return 'ppb:substitute:v86:'.$game->id.':'.$p->id.':'.hash('sha256', json_encode([$g, $game->recommended_at, $p->kind, $p->current_analyst_id, $p->original_analyst_id, $p->submission_id], JSON_THROW_ON_ERROR));
    }

    public function read(string $key): ?array
    {
        $draft = Cache::get($key);
        if (!is_array($draft)) return null;
        foreach (['title', 'body', 'label'] as $field) {
            if (!is_string($draft[$field] ?? null) || trim($draft[$field]) === '') return null;
        }
        return $draft;
    }

    // Only mutate the publisher's in-memory rows. Required seats must all be covered.
    public function overlay(PpbGame $game, array $rows, array $required = []): bool
    {
        $missing = array_fill_keys($required, true);
        try {
            $empty = array_filter($rows, $this->vacant(...));
            if (!$empty || !Cache::has('ppb:prepared:'.$game->id)) return !$missing;
            $g = $this->context($game);
            if (!$g) return !$missing;

            foreach ($empty as $p) {
                $draft = $this->read($this->key($game, $g, $p));
                if (!$draft) continue;
                $p->analysis_text = $draft['body'];
                $p->recommend_pick = $draft['title'];
                $p->generatedLabel = $draft['label'];
                unset($missing[$p->id]);
            }
        } catch (\Throwable) {
            // Optional drafts must not block ordinary human-only publications.
            return !$required;
        }
        return !$missing;
    }
}
