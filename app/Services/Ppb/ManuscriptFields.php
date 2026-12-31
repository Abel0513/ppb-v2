<?php

namespace App\Services\Ppb;

use App\Models\PpbAssignment;
use Illuminate\Support\Facades\{DB, Schema};

final class ManuscriptFields
{
    private static function digest(array $parts): string
    {
        return substr(hash_hmac('sha256', json_encode($parts, JSON_THROW_ON_ERROR), (string) config('app.key')), 0, 32);
    }

    public static function context(PpbAssignment $assignment, ?object $row): array
    {
        return [
            $assignment->id, $assignment->game_id, $assignment->kind, $assignment->slot_no,
            $assignment->original_analyst_id, $assignment->current_analyst_id, $assignment->status,
            $row->id ?? null, $row->kind ?? null, $row->submitted_analyst_id ?? null, $row->legacy_source_pick_id ?? null,
            $row->status ?? null, $row->reviewed_by_account_id ?? null, $row->reviewed_at ?? null, $row->review_note ?? null,
        ];
    }

    public static function admin(PpbAssignment $assignment, ?object $row): string
    {
        // The assignment lifecycle is independent of autosave. Closing and reopening invalidates old reviews.
        $transition = Schema::hasTable('ppb_auth_audits')
            ? DB::table('ppb_auth_audits')->where('event', 'shift.status#'.$assignment->id)
                ->orderByDesc('id')->when(DB::transactionLevel(), fn ($query) => $query->lockForUpdate())->value('id')
            : null;
        $context = ['editor', self::context($assignment, $row), $transition];
        return self::digest($context).self::token($context, $row);
    }

    public static function token(array $context, ?object $row): string
    {
        $token = '';
        foreach (['recommend_pick', 'analysis_text'] as $field) {
            $token .= self::digest([$context, $field, trim(str_replace("\r\n", "\n", (string) ($row->$field ?? '')))]);
        }
        return $token;
    }

    /** Keep the 64-character portal token. Each half authenticates the same identity and one field. */
    public static function merge(string $before, string $current, string $submitted, ?object $row, string $pick, string $text): array
    {
        abort_unless(strlen($before) === 64, 409, 'LINE_REVISION_STALE');
        $values = [$pick, $text];
        foreach (['recommend_pick', 'analysis_text'] as $i => $field) {
            $original = substr($before, $i * 32, 32);
            if (hash_equals(substr($current, $i * 32, 32), $original)) continue;
            abort_unless(hash_equals(substr($submitted, $i * 32, 32), $original), 409, '稿件或指派已更新，請重新讀取。 LINE_REVISION_STALE');
            $values[$i] = (string) ($row->$field ?? '');
        }
        return $values;
    }
}
