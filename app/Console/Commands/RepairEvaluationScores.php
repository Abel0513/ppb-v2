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

    protected $description = '核對短文、BONUS 與長文稿件，補回缺失的舊站評鑑預設項目';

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
        $this->info($apply ? '寫入模式' : '預覽模式，未寫入'.($cutoff ? '' : '（未指定切換時間，列出所有符合條件的 V2 稿件）'));
        $counts = ['pick' => 0, 'bonus' => 0, 'long' => 0];
        $reasons = [];
        $gapStart = CarbonImmutable::parse('2026-12-22 00:00:00', 'Asia/Taipei')->utc()->toDateTimeString();
        $first = $last = null;
        $query = DB::table('ppb_submissions as s')
            ->join('ppb_assignments as a', 'a.id', '=', 's.assignment_id')
            ->leftJoin('ppb_line_manuscript_states as m', 'm.assignment_id', '=', 's.assignment_id')
            ->whereColumn('a.game_id', 's.game_id')->whereColumn('a.kind', 's.kind')
            ->whereColumn('a.current_analyst_id', 's.submitted_analyst_id')
            ->whereIn('s.kind', ['pick', 'bonus', 'long'])->whereIn('s.status', ManuscriptStatus::NATIVE)
            ->whereNotNull('s.submitted_at')->when($cutoff, fn ($q) => $q->where('s.submitted_at', '>=', $cutoff))
            ->when($migrated, fn ($q) => $q->where(fn ($q) => $q
                ->whereNull('m.score_defaults_sha256')->orWhereColumn('m.score_defaults_sha256', '<>', 'm.content_sha256')))
            ->select('s.id', 's.kind', 's.submitted_at', 's.game_id', 's.assignment_id', 's.analysis_text',
                's.recommend_pick', 's.legacy_source_pick_id', 'm.assignment_id as state_id',
                'm.legacy_source_pick_id as state_pick', 'm.content_sha256', 'm.score_typos', 'm.score_tone')
            ->when($migrated, fn ($q) => $q->addSelect('m.score_defaults_sha256'));

        foreach ($query->lazyById(200, 's.id', 'id') as $candidate) {
            $repair = function () use ($apply, $query, $candidate, $calculator, $cutoff, $gapStart) {
                $row = $apply ? (clone $query)->where('s.id', $candidate->id)->lockForUpdate()->first() : $candidate;
                if (! $row) {
                    return ['已異動', null];
                }
                if (! $row->state_id) {
                    return ['缺稿件狀態', null];
                }
                if ($row->legacy_source_pick_id && $row->legacy_source_pick_id != $row->state_pick) {
                    return ['匯入來源不符', null];
                }
                if (trim((string) $row->analysis_text) === '') {
                    return ['無正文', null];
                }
                if (hash('sha256', $row->analysis_text) !== $row->content_sha256) {
                    return ['內容雜湊不符', null];
                }
                if (isset($row->score_defaults_sha256)) {
                    return ['評分標記屬於其他版本', null];
                }
                $missing = $row->score_typos === null && $row->score_tone === null;
                if ($missing) {
                    if ($row->submitted_at < $gapStart) {
                        return ['早於缺分回補起點', null];
                    }
                    if ($row->kind !== 'long' && trim((string) $row->recommend_pick) === '') {
                        return ['未完整交稿', null];
                    }
                } elseif ($row->kind === 'long' || $row->score_typos === null || $row->score_tone === null) {
                    return ['長文已有分數或短稿僅單欄有分', null];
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
                        return ['人工或既有評鑑', null];
                    }
                }
                $events = DB::table('ppb_schedule_events')->where('game_id', $row->game_id)
                    ->where('event', 'line.gpt_score')->when($cutoff, fn ($q) => $q->where('created_at', '>=', $cutoff))
                    ->pluck('detail_json');
                $scored = $events->contains(function ($json) use ($row) {
                    $detail = json_decode($json, true);

                    return ($detail['assignment_id'] ?? null) === (int) $row->assignment_id
                        && ($detail['hash'] ?? null) === $row->content_sha256
                        && in_array($detail['source'] ?? null, ['ai', 'fallback'], true);
                });
                if (! $missing && ! $scored) {
                    return ['有分數但缺相符評分事件', null];
                }
                $reason = match (true) {
                    ! $missing => '自動評分',
                    $row->kind === 'long' => '長文預設',
                    $scored => '評分事件存在但兩欄缺值',
                    default => '雙空值且無相符評分事件',
                };
                $old = array_replace(array_fill_keys($calculator::RATING_FIELDS, 0), [
                    'score_typos' => $row->score_typos, 'score_language_appropriateness' => $row->score_tone,
                ]);
                $new = $missing ? $calculator::MANUSCRIPT_DEFAULTS : array_replace($old, $calculator::SHORT_DEFAULTS);
                if ($apply) {
                    DB::table('ppb_line_manuscript_states')->where('assignment_id', $row->assignment_id)
                        ->update(['score_defaults_sha256' => $row->content_sha256]);
                }

                $oldTotal = $calculator->monthlyRecordTotal($old);

                return [$reason, sprintf('原分數=%s 新分數=%d',
                    $oldTotal === null ? '-' : round($oldTotal / 3), round($calculator->monthlyRecordTotal($new) / 3))];
            };
            [$reason, $line] = $apply ? DB::transaction($repair, 3) : $repair();
            $key = $candidate->kind.' '.$reason;
            $reasons[$key] = ($reasons[$key] ?? 0) + 1;
            $origin = $candidate->legacy_source_pick_id ? '匯入後重傳' : '原生';
            $this->line("game={$candidate->game_id} assignment={$candidate->assignment_id} submission={$candidate->id} "
                ."submitted_at(UTC)={$candidate->submitted_at} {$origin} {$key} ".($line ?? '略過'));
            if ($line !== null) {
                $counts[$candidate->kind]++;
                $first = min($first ?? $candidate->submitted_at, $candidate->submitted_at);
                $last = max($last ?? $candidate->submitted_at, $candidate->submitted_at);
            }
        }
        if ($first !== null) {
            $this->info("交稿時間 (UTC) {$first} 至 {$last}");
        }
        foreach ($reasons as $key => $count) {
            $this->info("{$key}={$count}");
        }
        $this->info("長文={$counts['long']}");
        $this->info("短文={$counts['pick']} BONUS={$counts['bonus']}");

        return self::SUCCESS;
    }
}
