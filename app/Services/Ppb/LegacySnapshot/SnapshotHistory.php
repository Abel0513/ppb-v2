<?php

namespace App\Services\Ppb\LegacySnapshot;

use App\Services\Ppb\Evaluation\EvaluationReport;
use App\Services\Ppb\Evaluation\LegacyScheduleCalculator;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;

/** Runs inside SnapshotImporter's transaction, including the isolated preview. */
final class SnapshotHistory
{
    public const FIELDS = ['author_id', 'wp_photo', 'rating_level', 'analyst_level', 'background', 'color', 'sort_id', 'line_id', 'line_name'];

    public function __construct(private ConnectionInterface $db) {}

    public function profiles(array $snapshot, array &$mapping, array &$counts): void
    {
        $names = array_column($snapshot['analysts'], 'name', 'id');
        $profiles = array_column($snapshot['profiles'], null, 'id');
        if (! $profiles || array_diff_key($profiles, $names) || array_diff_key($names, $profiles)) {
            throw new RuntimeException('V2_PROFILE_COVERAGE_INVALID');
        }
        $counts['duplicate_line_ids_skipped'] = 0;
        $counts['duplicate_line_id_analysts'] = [];
        foreach ($profiles as $id => $profile) {
            if ($id < 1 || array_diff([...self::FIELDS, 'user_type'], array_keys($profile))) {
                throw new RuntimeException('V2_PROFILE_FIELDS_INVALID');
            }
            $table = $this->db->table('ppb_analysts');
            if (! isset($mapping[$id])) {
                $name = $names[$id];
                if (! trim((string) $name) || (clone $table)->where('name', $name)->orWhere('display_name', $name)->exists()
                    || $this->db->table('ppb_legacy_pick_contents as p')->join('ppb_submissions as s', 's.legacy_source_pick_id', '=', 'p.source_pick_id')
                        ->where('p.legacy_analyst_id', $id)->whereNotNull('s.submitted_analyst_id')->exists()) {
                    throw new RuntimeException('V2_PROFILE_MAPPING_AMBIGUOUS');
                }
                $mapping[$id] = $table->insertGetId(['name' => $name, 'user_type' => $profile['user_type'], 'created_at' => now(), 'updated_at' => now()]);
                $counts['inserted']++;
            }
            $native = $mapping[$id];
            $old = $table->where('id', $native)->lockForUpdate()->first();
            if (! $old) {
                throw new RuntimeException('V2_PROFILE_TARGET_MISSING');
            }
            $links = $this->db->table('ppb_legacy_analyst_links');
            if (! (clone $links)->where('legacy_analyst_id', $id)->where('analyst_id', $native)->exists()) {
                $links->insert(['legacy_analyst_id' => $id, 'analyst_id' => $native, 'source' => 'cutover', 'created_at' => now(), 'updated_at' => now()]);
            }
            $changes = [];
            foreach (self::FIELDS as $field) {
                $value = $profile[$field];
                if (trim((string) $value) === '') {
                    continue;
                }
                $counts['source_nonempty'][$field] = ($counts['source_nonempty'][$field] ?? 0) + 1;
                if (trim((string) $old->$field) === '') {
                    if ($field === 'line_id' && $this->db->table('ppb_analysts')
                        ->where('line_id', $value)->where('id', '!=', $native)->exists()) {
                        $counts['duplicate_line_ids_skipped']++;
                        $counts['duplicate_line_id_analysts'][] = ['legacy_analyst_id' => $id, 'analyst_id' => $native];

                        continue;
                    }
                    $changes[$field] = $value;
                } elseif ((string) $old->$field !== (string) $value) {
                    $counts['preserved'][$field] = ($counts['preserved'][$field] ?? 0) + 1;
                }
            }
            if ($changes) {
                $table->update($changes + ['updated_at' => now()]);
                $counts['updated']++;
            } else {
                $counts['skipped']++;
            }
        }
    }

    public function import(array $snapshot, array &$counts): void
    {
        $picks = array_column($snapshot['picks'], null, 'id');
        $scores = array_column($snapshot['scores'], null, 'id');
        if (array_diff_key($picks, $scores) || array_diff_key($scores, $picks)) {
            throw new RuntimeException('V2_PICK_SCORE_COVERAGE_INVALID');
        }
        $profiles = array_column($snapshot['profiles'], null, 'id');
        $manual = app(EvaluationReport::class)->defaults('2026-01');
        foreach (['evaluations', 'monthly', 'scores'] as $set) {
            $table = $set === 'evaluations' ? 'ppb_evaluations' : 'ppb_evaluation_ratings';
            $counts[$set] = ['inserted' => 0, 'existing' => 0];
            if ($set !== 'scores') {
                $counts[$set] += ['orphan_profile' => 0, 'skipped' => 0];
            }
            $seen = [];
            foreach ($snapshot[$set] as $row) {
                $month = match ($set) {
                    'evaluations' => $row['eval_month'],
                    'monthly' => $row['rating_month'],
                    'scores' => substr($row['recommended_time'], 0, 7),
                };
                if (! preg_match('/^[12]\d{3}-(0[1-9]|1[0-2])$/D', $month) || $row['analyst_id'] < 1 || $row['id'] < 1) {
                    throw new RuntimeException('V2_HISTORY_KEY_INVALID');
                }
                if (! isset($profiles[$row['analyst_id']])) {
                    if ($set === 'scores') {
                        throw new RuntimeException('V2_HISTORY_PROFILE_MISSING');
                    }
                    // Deleted profiles can leave monthly history without a current analyst.
                    $counts[$set]['orphan_profile']++;
                    $counts[$set]['skipped']++;

                    continue;
                }
                $subject = ['subject_type' => 'legacy', 'subject_id' => $row['analyst_id'], 'month' => $month];
                if ($set === 'evaluations') {
                    $key = $subject;
                    if (array_diff_key($manual, $row)) {
                        throw new RuntimeException('V2_EVALUATION_INCOMPLETE');
                    }
                    $values = array_intersect_key($row, $manual) + ['legacy_evaluation_id' => $row['id'],
                        'legacy_updated_at' => $row['updated_at']];
                    foreach (['score_interaction_feedback', 'score_initiative', 'score_winrate_bonus', 'score_extra_adjustment'] as $field) {
                        $values[$field] ??= 0;
                    }
                } elseif ($set === 'monthly') {
                    if ($row['id'] !== $row['analyst_id'] * 1000000 + (int) str_replace('-', '', $month)
                        || ! in_array($row['rating_level'], [null, 0, 1, 2, 3], true)) {
                        throw new RuntimeException('V2_MONTHLY_INVALID');
                    }
                    $key = ['source_type' => 'monthly', 'source_id' => $row['id']];
                    $values = ['rating_level' => $row['rating_level']];
                } else {
                    if ($row['analyst_id'] !== $picks[$row['id']]['analyst_id'] || array_diff(LegacyScheduleCalculator::RATING_FIELDS, array_keys($row))) {
                        throw new RuntimeException('V2_PICK_SCORE_INVALID');
                    }
                    $key = ['source_type' => 'legacy', 'source_id' => $row['id']];
                    $values = [];
                    foreach (LegacyScheduleCalculator::RATING_FIELDS as $field) {
                        $values[$field] = (int) $row[$field];
                    }
                }
                $identity = json_encode($key, JSON_THROW_ON_ERROR);
                if (isset($seen[$identity])) {
                    throw new RuntimeException('V2_HISTORY_DUPLICATE');
                }
                $seen[$identity] = true;
                $query = $this->db->table($table)->where($key);
                $existing = $query->lockForUpdate()->first();
                if ($existing) {
                    // A prior full snapshot may already have imported this pick's scores.
                    $change = $set === 'scores' ? ($counts['picks_author_changes'][$row['id']] ?? null) : null;
                    if ($change && $existing->subject_type === 'legacy' && (int) $existing->subject_id === $change['from']
                        && $existing->actor_id === null && (int) $existing->revision === 1 && $existing->result_state === null) {
                        $query->update($subject + $values + ['source_sha256' => hash('sha256', json_encode($row, JSON_THROW_ON_ERROR)),
                            'updated_at' => now()]);
                        $counts[$set]['updated'] = ($counts[$set]['updated'] ?? 0) + 1;

                        continue;
                    }
                    foreach ($subject + $values as $field => $value) {
                        if ((string) $existing->$field !== (string) $value && ! (is_numeric($value) && is_numeric($existing->$field) && $value == $existing->$field)) {
                            throw new RuntimeException('V2_HISTORY_CONFLICT');
                        }
                    }
                    $counts[$set]['existing']++;

                    continue;
                }
                $query->insert($key + $subject + $values + ['revision' => 1, 'source_sha256' => hash('sha256', json_encode($row, JSON_THROW_ON_ERROR)),
                    'created_at' => now(), 'updated_at' => now()]);
                $counts[$set]['inserted']++;
            }
        }
    }
}
