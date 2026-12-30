<?php

namespace App\Console\Commands;

use App\Services\Ppb\Evaluation\LegacyScheduleCalculator;
use App\Services\Ppb\ManuscriptStatus;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class RepairEvaluationScores extends Command
{
    protected $signature = 'ppb:repair-evaluation-scores
        {--since= : 已確認的切換時間，台北 YYYY-MM-DD HH:MM:SS}
        {--dry-run : 只預覽（預設）}
        {--apply : 寫入，必須指定 --since}';

    protected $description = '核對短文與 BONUS 自動評分來源，補回缺失的舊站評鑑預設項目';

    public function handle(LegacyScheduleCalculator $calculator): int
    {
        $apply = $this->option('apply');
        $since = $this->option('since');
        if ($apply && ($this->option('dry-run') || ! $since)) {
            $this->error('--apply 必須指定 --since，且不可同時指定 --dry-run。');

            return self::INVALID;
        }
        $cutoff = null;
        if ($since !== null) {
            try {
                $cutoff = CarbonImmutable::createFromFormat('!Y-m-d H:i:s', $since, 'Asia/Taipei');
            } catch (\InvalidArgumentException) {
                $cutoff = null;
            }
            if (! $cutoff || $cutoff->toDateTimeString() !== $since) {
                $this->error('請輸入有效的台北切換時間 YYYY-MM-DD HH:MM:SS。');

                return self::INVALID;
            }
            $cutoff = $cutoff->utc()->toDateTimeString();
        }

        $migrated = Schema::hasColumn('ppb_line_manuscript_states', 'score_defaults_sha256');
        if ($apply && ! $migrated) {
            $this->error('尚未完成評分欄位 migration，只能預覽。');

            return self::FAILURE;
        }
        $this->info($apply ? '寫入模式' : '預覽模式，未寫入'.($cutoff ? '' : '（未指定切換時間，列出所有符合條件的 V2 自動評分）'));
        $counts = ['pick' => 0, 'bonus' => 0];
        $missing = ['pick' => 0, 'bonus' => 0];
        $first = $last = null;
        $query = DB::table('ppb_submissions as s')
            ->join('ppb_assignments as a', 'a.id', '=', 's.assignment_id')
            ->join('ppb_line_manuscript_states as m', 'm.assignment_id', '=', 's.assignment_id')
            ->whereColumn('a.game_id', 's.game_id')->whereColumn('a.kind', 's.kind')
            ->whereColumn('a.current_analyst_id', 's.submitted_analyst_id')
            ->whereIn('s.kind', ['pick', 'bonus'])->whereIn('s.status', ManuscriptStatus::NATIVE)
            ->whereNotNull('s.submitted_at')->when($cutoff, fn ($q) => $q->where('s.submitted_at', '>=', $cutoff))
            ->where(fn ($q) => $q->whereNull('s.legacy_source_pick_id')->orWhereColumn('s.legacy_source_pick_id', 'm.legacy_source_pick_id'))
            ->when($migrated, fn ($q) => $q->whereNull('m.score_defaults_sha256'))
            ->select('s.id', 's.kind', 's.submitted_at', 's.game_id', 's.assignment_id', 's.analysis_text',
                's.legacy_source_pick_id', 'm.content_sha256', 'm.score_typos', 'm.score_tone');

        foreach ($query->lazyById(200, 's.id', 'id') as $candidate) {
            // A missing score is not a zero, nor evidence of a fallback assessment.
            if ($candidate->score_typos === null || $candidate->score_tone === null) {
                $missing[$candidate->kind]++;
                $this->line("game={$candidate->game_id} assignment={$candidate->assignment_id} submission={$candidate->id} {$candidate->kind} 自動評分缺值，未寫入");

                continue;
            }
            $repair = function () use ($apply, $query, $candidate, $calculator, $cutoff) {
                $row = $apply ? (clone $query)->where('s.id', $candidate->id)->lockForUpdate()->first() : $candidate;
                if (! $row || $row->score_typos === null || $row->score_tone === null || trim((string) $row->analysis_text) === ''
                    || hash('sha256', $row->analysis_text) !== $row->content_sha256) {
                    return null;
                }
                foreach (['v2' => $row->id, 'legacy' => $row->legacy_source_pick_id] as $type => $id) {
                    if (! $id) {
                        continue;
                    }
                    $rating = DB::table('ppb_evaluation_ratings')->where('source_type', $type)
                        ->where('source_id', $id)->when($apply, fn ($q) => $q->lockForUpdate())->first();
                    // SnapshotHistory also imports a legacy rating for an empty slot. Only
                    // the replacement V2 manuscript is repaired, never that archive row.
                    if ($rating && ($type === 'v2' || $rating->actor_id !== null
                        || (int) $rating->revision !== 1 || $rating->result_state !== null)) {
                        return null;
                    }
                }
                $events = DB::table('ppb_schedule_events')->where('game_id', $row->game_id)
                    ->where('event', 'line.gpt_score')->when($cutoff, fn ($q) => $q->where('created_at', '>=', $cutoff))
                    ->pluck('detail_json');
                if (! $events->contains(function ($json) use ($row) {
                    $detail = json_decode($json, true);

                    return ($detail['assignment_id'] ?? null) === (int) $row->assignment_id
                        && ($detail['hash'] ?? null) === $row->content_sha256
                        && in_array($detail['source'] ?? null, ['ai', 'fallback'], true);
                })) {
                    return null;
                }
                $old = array_replace(array_fill_keys($calculator::RATING_FIELDS, 0), [
                    'score_typos' => $row->score_typos, 'score_language_appropriateness' => $row->score_tone,
                ]);
                $new = array_replace($old, $calculator::SHORT_DEFAULTS);
                if ($apply) {
                    DB::table('ppb_line_manuscript_states')->where('assignment_id', $row->assignment_id)
                        ->update(['score_defaults_sha256' => $row->content_sha256]);
                }

                $oldTotal = $calculator->monthlyRecordTotal($old);

                return sprintf('game=%d assignment=%d submission=%d %s submitted_at(UTC)=%s 原分數=%s 新分數=%d',
                    $row->game_id, $row->assignment_id, $row->id, $row->kind, $row->submitted_at,
                    $oldTotal === null ? '-' : round($oldTotal / 3), round($calculator->monthlyRecordTotal($new) / 3));
            };
            $line = $apply ? DB::transaction($repair, 3) : $repair();
            if ($line !== null) {
                $this->line($line);
                $counts[$candidate->kind]++;
                $first = min($first ?? $candidate->submitted_at, $candidate->submitted_at);
                $last = max($last ?? $candidate->submitted_at, $candidate->submitted_at);
            }
        }
        if ($first !== null) {
            $this->info("交稿時間 (UTC) {$first} 至 {$last}");
        }
        $this->info("自動評分缺值未寫入：短文={$missing['pick']} BONUS={$missing['bonus']}");
        $this->info("短文={$counts['pick']} BONUS={$counts['bonus']}");

        return self::SUCCESS;
    }
}
