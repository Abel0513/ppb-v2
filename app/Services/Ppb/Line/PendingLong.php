<?php

namespace App\Services\Ppb\Line;

use App\Models\{PpbAnalyst, PpbAssignment, PpbGame};
use Illuminate\Support\Facades\DB;

final class PendingLong
{
    public static function inspect(PpbAssignment $a, ?PpbGame $game, ?object $s, ?object $state, ?PpbAnalyst $author): array
    {
        if (!$game || $game->status !== 'scheduled' || $a->game_id != $game->id || $a->status !== 'active'
            || $a->kind !== 'long' || !$s || $s->game_id != $game->id || $s->kind !== 'long'
            || $s->submitted_analyst_id != $a->current_analyst_id || !in_array($s->status, ['submitted', 'changes_requested'], true)) {
            return ['error' => '賽事、指派或投稿狀態不符'];
        }
        if (!$state || $state->wp_status !== 'pending' || $state->wp_post_id !== null || $state->wp_request_id !== null
            || trim((string) $s->recommend_pick) !== '') {
            return ['error' => '非待發布、已有文章或請求，請先對帳'];
        }
        if (!trim((string) $s->analysis_text) || !hash_equals((string) $state->content_sha256, hash('sha256', $s->analysis_text))) {
            return ['error' => '長文空白或內容雜湊不符'];
        }
        if ($error = LongPublishNotice::blocked($author)) return ['error' => $error];

        if ($s->legacy_source_pick_id && (
            DB::table('ppb_legacy_wp_articles')->where('source_pick_id', $s->legacy_source_pick_id)->exists()
            || DB::table('ppb_legacy_pick_contents')->where('source_pick_id', $s->legacy_source_pick_id)
                ->where('recommend_pick', '<>', '')->exists()
        )) {
            return ['error' => '舊站稿件可能已有官網文章，請先對帳'];
        }
        $version = app(ManuscriptArchive::class)->latest('assignment', $a->id);
        if (!$version || $version->kind !== 'long' || $version->analyst_id != $author->id
            || DB::table('ppb_manuscript_versions')->where('subject_type', 'assignment')->where('subject_id', $a->id)
                ->whereNotNull('published_wp_id')->exists()) {
            return ['error' => '稿件封存不符或已有發布版本，請人工核對'];
        }
        $events = DB::table('ppb_schedule_events')->where('game_id', $game->id)
            ->whereIn('event', ['line.reconcile_adopted', 'line.publish_phase', 'line.publish_candidate', 'line.publish_verified', 'line.publish_uncertain', 'line.publish_content_mismatch'])
            ->get(['event', 'detail_json']);
        foreach ($events as $event) {
            $detail = json_decode($event->detail_json, true);
            if (($detail['assignment_id'] ?? null) == $a->id && ($event->event !== 'line.publish_phase'
                || in_array($detail['phase'] ?? null, ['sending', 'verified'], true))) {
                return ['error' => '已有送出紀錄，請先對帳'];
            }
        }

        return ['game' => $game->id, 'submission' => $s->id, 'version' => $version->id,
            'analyst' => $author->id, 'author' => $author->author_id, 'hash' => $state->content_sha256];
    }
}
