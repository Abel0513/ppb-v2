<?php

namespace App\Services\Ppb;

use App\Models\PpbGame;
use App\Services\Ppb\Line\AssignmentManuscripts;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Crypt;

/** A signed, field-level baseline for the game edit form; never a permission grant. */
final class GameEditRevision
{
    public function fields(PpbGame $game, ?array $selected = null, ?array $slotContent = null): array
    {
        $manual = $game->matchup_mode === 'manual';
        $notes = json_decode((string) $game->notes, true);
        $fields = [
            'game_type' => $game->game_type,
            'match_date' => $game->recommended_at?->timezone('Asia/Taipei')->format('Y-m-d'),
            'match_time' => $game->recommended_at?->timezone('Asia/Taipei')->format('H:i'),
            'starts_local' => $game->starts_at?->timezone('Asia/Taipei')->format('Y-m-d\TH:i'),
            'matchup_mode' => $game->matchup_mode, 'fixture_id' => $game->fixture_id,
            'manual_league' => $manual ? $game->league : '',
            'manual_matchup' => $manual ? (($game->away_team === '—' ? '' : $game->away_team).'@'.($game->home_team === '—' ? '' : $game->home_team)) : '',
            'play_type' => $game->play_type,
            'play_value' => in_array($game->play_type, [1, 2, 3], true) ? $game->play_value : '',
            'special_play' => $game->play_type === 4 ? $game->play_value : '',
            'manual_play' => $game->play_type === 5 ? $game->play_value : '',
            'market_type' => $game->market_type, 'reviewer_analyst_id' => $game->reviewer_analyst_id,
            'has_long_article' => (int) $game->has_long_article,
            'lottery_no' => $game->lotteryNumber(),
            'notes' => is_array($notes) ? ($notes['notes'] ?? '') : $game->notes,
            'bonus_id' => '', 'long_id' => '',
            '_matchup' => [$game->matchup_mode, $game->fixture_id, $game->league, $game->away_team, $game->home_team, $game->matchup_text],
        ];
        foreach (range(1, 5) as $n) $fields['short.'.$n] = '';
        $active = $selected === null ? $game->assignments()->where('status', 'active')->pluck('id')->all() : [];
        $slotContent ??= app(AssignmentManuscripts::class)->forGame($game->id);
        foreach ($slotContent as $key => $slot) {
            [$kind, $n] = explode(':', $key);
            $field = $kind === 'pick' ? 'short.'.$n : $kind.'_id';
            if ($selected === null && in_array($slot['assignment_id'], $active, true)) $fields[$field] = $slot['analyst_id'];
            if ($kind === 'long') continue;
            $suffix = $kind === 'bonus' ? 'b' : $n;
            $fields['recommend_pick'.$suffix] = $slot['recommend'];
            $fields['short_analysis'.$suffix] = $slot['analysis'];
        }
        if ($selected !== null) {
            foreach (range(1, 5) as $n) $fields['short.'.$n] = $selected['short'][$n] ?? '';
            $fields['bonus_id'] = $selected['bonus'] ?? '';
            $fields['long_id'] = $selected['long'] ?? '';
        }
        foreach (['1', '2', '3', '4', '5', 'b'] as $n) {
            $fields += ['recommend_pick'.$n => '', 'short_analysis'.$n => ''];
        }
        return $fields;
    }

    private function fingerprint(string $key, mixed $value): string
    {
        // Match browser input/textarea transport, not timestamps or unrelated notes metadata.
        if (str_starts_with($key, 'recommend_pick')) $value = str_replace(["\r", "\n"], '', (string) $value);
        elseif (str_starts_with($key, 'short_analysis')) $value = str_replace(["\r\n", "\r"], "\n", (string) $value);
        elseif (is_scalar($value) || $value === null) $value = trim((string) $value);
        return hash('sha256', json_encode($value, JSON_THROW_ON_ERROR));
    }

    public function token(PpbGame $game, string $revision, ?array $selected = null, ?array $slotContent = null): string
    {
        $hashes = [];
        foreach ($this->fields($game, $selected, $slotContent) as $key => $value) $hashes[$key] = $this->fingerprint($key, $value);
        return Crypt::encryptString(json_encode(['game' => $game->id, 'revision' => $revision, 'fields' => $hashes], JSON_THROW_ON_ERROR));
    }

    /** Preserve exact stored values when only a derived/hidden form prefill was submitted. */
    public function preserveUnedited(Request $request, PpbGame $game, array $data): array
    {
        $changed = $request->attributes->get('game_edit_changed');
        if (!is_array($changed)) return $data;
        $match = ['matchup_mode', 'fixture_id', 'manual_league', 'manual_matchup'];
        $dependencies = [
            'month_key' => ['match_date'], 'game_type' => ['game_type'],
            'recommended_at' => ['match_date', 'match_time'],
            'starts_at' => ['starts_local', 'fixture_id', 'matchup_mode'],
            'matchup_mode' => ['matchup_mode'], 'fixture_id' => ['fixture_id', 'matchup_mode'],
            'matchup_text' => $match, 'league' => ['matchup_mode', 'fixture_id', 'manual_league'],
            'sport' => ['matchup_mode', 'fixture_id'],
            'away_team' => ['matchup_mode', 'fixture_id', 'manual_matchup'],
            'home_team' => ['matchup_mode', 'fixture_id', 'manual_matchup'],
            'play_type' => ['play_type'], 'play_value' => ['play_type', 'play_value', 'special_play', 'manual_play'],
            'market_type' => ['play_type', 'market_type'], 'reviewer_analyst_id' => ['reviewer_analyst_id'],
            'has_long_article' => ['has_long_article'], 'notes' => ['notes', 'lottery_no'],
        ];
        foreach ($dependencies as $column => $inputs) {
            if (array_key_exists($column, $data) && !array_intersect($inputs, array_keys($changed))) {
                $value = $game->getAttribute($column);
                $data[$column] = $value instanceof \DateTimeInterface ? $value->format('Y-m-d H:i:s') : $value;
            }
        }
        return $data;
    }

    /** Caller holds the scope/game/assignment/manuscript locks until ordinary saving commits. */
    public function merge(Request $request, PpbGame $game): Request
    {
        try {
            $baseline = json_decode(Crypt::decryptString((string) $request->input('edit_baseline')), true, 512, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException $e) {
            abort(409, '排班資料已變更，請重新讀取後操作。');
        }
        abort_unless(($baseline['game'] ?? null) === $game->id
            && ($baseline['revision'] ?? null) === $request->input('revision_token')
            && is_array($baseline['fields'] ?? null), 409, '排班資料已變更，請重新讀取後操作。');
        $current = $this->fields($game);
        $input = $request->all();
        if ($request->has('has_long_article_present') && !$request->has('has_long_article')) $input['has_long_article'] = 0;
        $changed = [];
        foreach ($current as $key => $value) {
            if (!Arr::has($input, $key)) continue; // Disabled or omitted is never an instruction to overwrite.
            $hash = $this->fingerprint($key, Arr::get($input, $key));
            $before = $baseline['fields'][$key] ?? null;
            abort_unless(is_string($before), 409);
            if (!hash_equals($before, $hash)) {
                // Only a field actually edited by this user can conflict.
                abort_unless(hash_equals($before, $this->fingerprint($key, $value)), 409, '排班資料已變更，請重新讀取後操作。');
                $changed[$key] = true;
            } elseif (str_starts_with($key, 'recommend_pick') || str_starts_with($key, 'short_analysis')) {
                Arr::forget($input, $key); // Never write a stale/no-op manuscript back.
            } else {
                Arr::set($input, $key, $value);
            }
        }
        // Changing mode replaces values represented by different controls on the form.
        // Protect those same logical columns too (e.g. play_value vs manual_play).
        $dependencies = [];
        if (isset($changed['play_type'])) $dependencies = [...$dependencies, 'play_type', 'play_value', 'manual_play', 'special_play', 'market_type'];
        if (array_intersect(['play_value', 'manual_play', 'special_play'], array_keys($changed))) $dependencies[] = 'play_type';
        if (isset($changed['matchup_mode']) || isset($changed['fixture_id'])) $dependencies = [...$dependencies, '_matchup', 'starts_local'];
        if (isset($changed['manual_league']) || isset($changed['manual_matchup'])) $dependencies = [...$dependencies, 'matchup_mode', 'fixture_id'];
        foreach (array_unique($dependencies) as $key) {
            abort_unless(hash_equals($baseline['fields'][$key], $this->fingerprint($key, $current[$key])), 409, '排班資料已變更，請重新讀取後操作。');
        }
        // A content edit must not silently move to a replacement author/seat.
        foreach (['1', '2', '3', '4', '5', 'b'] as $n) {
            if (!isset($changed['recommend_pick'.$n]) && !isset($changed['short_analysis'.$n])) continue;
            $key = $n === 'b' ? 'bonus_id' : 'short.'.$n;
            abort_unless(hash_equals($baseline['fields'][$key], $this->fingerprint($key, $current[$key])), 409, '排班資料已變更，請重新讀取後操作。');
        }
        $input['revision_token'] = ScheduleVersion::game($game);
        $merged = $request->duplicate();
        // Symfony clones form bags, but Laravel's decoded JSON bag is otherwise shared.
        // Keep the original intent intact across transaction retries.
        if ($request->isJson()) $merged->setJson(new \Symfony\Component\HttpFoundation\InputBag($input));
        else $merged->replace($input);
        $merged->attributes->set('game_edit_changed', $changed);
        if (isset($changed['lottery_no'])) {
            $watch = [];
            foreach (['1','2','3','4','5','b'] as $slot) {
                if (isset($changed['recommend_pick'.$slot])) $watch[$slot]['recommend'] = true;
                if (isset($changed['short_analysis'.$slot])) $watch[$slot]['analysis'] = true;
            }
            $merged->attributes->set('number_revision', count($changed) === 1
                ? ScheduleVersion::number($game) : ScheduleVersion::game($game, content: $watch));
        }
        return $merged;
    }
}
