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
            'id','game_id','original_analyst_id','current_analyst_id','kind','slot_no','status','notes','updated_at',
        ])],JSON_THROW_ON_ERROR));
    }
    public static function game(PpbGame $game,?iterable $assignments=null, bool $lock=false): string
    {
        $assignments ??= $game->relationLoaded('assignments') ? $game->assignments : $game->assignments()->orderBy('id')->get();
        $assignments = collect($assignments);
        $offers = self::offers($assignments->pluck('id')->all(), $lock);
        $children = [];
        foreach ($assignments as $assignment) {
            $children[(int)$assignment->id] = self::assignment($assignment, (bool)($offers[$assignment->id] ?? false));
        }
        ksort($children);
        $rows = $lock
            ? $game->submissions()->orderBy('id')->lockForUpdate()->get()
            : ($game->relationLoaded('submissions') ? $game->submissions : $game->submissions()->get());
        $manuscripts = [];
        foreach ($rows as $row) {
            $manuscripts[(int) $row->id] = self::values($row, [
                'id', 'assignment_id', 'kind', 'submitted_analyst_id', 'status', 'legacy_source_pick_id',
                'recommend_pick', 'analysis_text', 'content_body', 'submitted_at', 'updated_at',
            ]);
        }
        ksort($manuscripts);
        return hash('sha256',json_encode(['game-v2',self::values($game,[
            'id','month_key','game_type','game_number','active_number','sport','league','home_team','away_team',
            'starts_at','recommended_at','status','notes','matchup_mode','matchup_text','fixture_id',
            'play_type','play_value','market_type','reviewer_analyst_id','has_long_article',
            'wp_locked_at','cancelled_at','cancel_reason','updated_at',
        ]),$children,$manuscripts],JSON_THROW_ON_ERROR));
    }
    public static function assert(string $expected,string $current): void
    {
        abort_unless(preg_match('/^[a-f0-9]{64}$/D',$expected)&&hash_equals($current,$expected),409,'排班資料已變更，請重新讀取後操作。');
    }
}
