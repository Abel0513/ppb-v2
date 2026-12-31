<?php
namespace App\Services\Ppb;

use App\Models\PpbAssignment;
use App\Models\PpbGame;
use Illuminate\Support\Facades\DB;
use App\Support\Ppb\RequestMemo;

/** Optimistic state tokens, not authentication or a substitute for row locks. */
final class ScheduleVersion
{
    private static function values($model,array $fields): array
    {
        return array_map(static fn($field)=>$model->getRawOriginal($field) === null ? null : (string)$model->getRawOriginal($field),$fields);
    }
    private static function offers(array $ids, bool $lock): array
    {
        if (!$ids || !RequestMemo::hasTable('ppb_line_manuscript_states')) return [];
        return DB::table('ppb_line_manuscript_states')->whereIn('assignment_id', $ids)
            ->orderBy('assignment_id')->when($lock, fn ($q) => $q->lockForUpdate())
            ->pluck('open_substitute', 'assignment_id')->all();
    }

    public static function assignment(PpbAssignment $assignment, ?bool $open = null, bool $lock = false): string
    {
        return hash('sha256',json_encode(['assignment-v2',
            $open ?? (bool)(self::offers([$assignment->id], $lock)[$assignment->id] ?? false), self::values($assignment,[
            'id','game_id','original_analyst_id','current_analyst_id','kind','slot_no','status',
        ])],JSON_THROW_ON_ERROR));
    }
    /** Number discovery only depends on the match identity, time and current number. */
    public static function number(PpbGame $game): string
    {
        return hash('sha256', json_encode(['number', $game->lotteryNumber(), self::values($game, [
            'id','month_key','game_type','status','sport','league','home_team','away_team',
            'starts_at','recommended_at','matchup_mode','matchup_text','fixture_id','has_long_article',
        ])], JSON_THROW_ON_ERROR));
    }

    /** The schedule and roster shown in the confirmation, not the live lottery feed or draft editor. */
    public static function roster(PpbGame $game, ?iterable $assignments = null, bool $lock = false): string
    {
        $notes = json_decode((string) $game->notes, true);
        if (!is_array($notes)) $notes = ['notes' => $game->notes];
        unset($notes['lottery_no']);
        if (($notes['notes'] ?? '') === '') unset($notes['notes']);
        return self::game($game, $assignments, $lock, [], $notes);
    }

    /** Null means a legacy full form without a signed field baseline. */
    public static function game(PpbGame $game,?iterable $assignments=null, bool $lock=false, ?array $content=null, ?array $rosterNotes=null): string
    {
        $assignments ??= $game->relationLoaded('assignments') ? $game->assignments : $game->assignments()->orderBy('id')->get();
        $assignments = collect($assignments);
        $offers = self::offers($assignments->pluck('id')->all(), $lock);
        $children = [];
        foreach ($assignments as $assignment) {
            $children[(int)$assignment->id] = self::assignment($assignment, (bool)($offers[$assignment->id] ?? false));
        }
        ksort($children);
        $rows = $content === [] ? [] : ($lock
            ? $game->submissions()->orderBy('id')->lockForUpdate()->get()
            : ($game->relationLoaded('submissions') ? $game->submissions : $game->submissions()->get()));
        $manuscripts = [];
        $byId = $assignments->keyBy('id');
        foreach ($rows as $row) {
            if ($content !== null) {
                $seat = $byId->get($row->assignment_id);
                $key = $seat?->kind === 'bonus' ? 'b' : (string) $seat?->slot_no;
                if ($seat && (!in_array($seat->kind, ['pick', 'bonus'], true) || !isset($content[$key]))) continue;
                $fields = ['id', 'assignment_id', 'kind', 'submitted_analyst_id', 'legacy_source_pick_id'];
                if (!$seat || array_key_exists('recommend', $content[$key])) $fields[] = 'recommend_pick';
                if (!$seat || array_key_exists('analysis', $content[$key])) $fields[] = 'analysis_text';
                $manuscripts[(int) $row->id] = self::values($row, $fields);
                continue;
            }
            $manuscripts[(int) $row->id] = self::values($row, [
                'id', 'assignment_id', 'kind', 'submitted_analyst_id', 'status', 'legacy_source_pick_id',
                'recommend_pick', 'analysis_text', 'content_body',
            ]);
        }
        ksort($manuscripts);
        return hash('sha256',json_encode(['game-v3', $rosterNotes ?? $game->getRawOriginal('notes'), self::values($game,[
            'id','month_key','game_type','game_number','active_number','sport','league','home_team','away_team',
            'starts_at','recommended_at','status','matchup_mode','matchup_text','fixture_id',
            'play_type','play_value','market_type','reviewer_analyst_id','has_long_article',
            'wp_locked_at','cancelled_at','cancel_reason',
        ]),$children,$manuscripts],JSON_THROW_ON_ERROR));
    }
    public static function assertRoster(string $expected, PpbGame $game, iterable $children): void
    {
        if (!hash_equals(self::roster($game, $children, true), $expected)) {
            // Older forms and internal callers may still supply a full revision.
            self::assert($expected, self::game($game, $children, true));
        }
    }

    public static function assert(string $expected,string $current): void
    {
        abort_unless(preg_match('/^[a-f0-9]{64}$/D',$expected)&&hash_equals($current,$expected),409,'排班資料已變更，請重新讀取後操作。');
    }
}
