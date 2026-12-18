<?php

namespace App\Services\Ppb\LegacySnapshot;

use Illuminate\Database\ConnectionInterface;

/** Owner D2 / ADM:468-523,621-636; source is a verified offline SELECT bundle. */
final class SnapshotAttendance
{
    public function __construct(private ConnectionInterface $db) {}

    /** @param array<int,true>|null $snapshotGameIds Complete source ID set, unavailable for partial exports. */
    public function import(array $rows, array $games, ?array $snapshotGameIds): array
    {
        $plan = [];
        $report = ['inserted' => 0, 'skipped' => 0, 'unmapped_game' => 0, 'orphan_game' => 0, 'deleted' => 0, 'existing' => 0, 'duplicates' => 0];
        $tracked = $this->db->getSchemaBuilder()->hasColumn('ppb_evaluation_attendance', 'legacy_record_id');
        $deleted = $tracked ? $this->db->table('ppb_schedule_events')->where('event', 'attendance_deleted')->pluck('detail_json')
            ->map(fn ($json) => json_decode($json, true)['legacy_record_id'] ?? null)->filter()->flip() : collect();
        foreach ($rows as $r) {
            $game = $games[(int) $r['gid']] ?? null;
            if (! $game) {
                $orphan = $snapshotGameIds !== null && ! isset($snapshotGameIds[$r['gid']]);
                $report[$orphan ? 'orphan_game' : 'unmapped_game']++;
                $report['skipped']++;

                continue;
            }
            if ($this->db->getSchemaBuilder()->hasTable('ppb_attendance_deletions') && $this->db->table('ppb_attendance_deletions')->where('legacy_record_id', (int) $r['id'])->whereNotNull('deleted_at')->whereNull('restored_at')->exists()) {
                $report['deleted']++;
                $report['skipped']++;

                continue;
            }
            if ($deleted->has($r['id'])) {
                $report['deleted']++;
                $report['skipped']++;

                continue;
            }
            // Same legacy subject identity as EvaluationSubjects::forNative(mapping[legacy]); never use the V2 PK as legacy id.
            $type = 'legacy';
            $id = (int) $r['uid'];
            $key = $type.':'.$id.':'.$game;
            if (isset($plan[$key])) {
                $report['duplicates']++;

                continue;
            }
            $plan[$key] = ($tracked ? ['legacy_record_id' => $r['id']] : []) + ['subject_type' => $type, 'subject_id' => $id, 'game_id' => $game, 'attendance_status' => (int) $r['attendance_status'], 'revision' => 1, 'created_at' => now(), 'updated_at' => now()];
        }
        if ($report['duplicates']) {
            throw new SnapshotAttendanceConflict($report);
        }
        foreach ($plan as $r) {
            $q = $this->db->table('ppb_evaluation_attendance')->where('subject_type', $r['subject_type'])->where('subject_id', $r['subject_id'])->where('game_id', $r['game_id']);
            if ($old = $q->lockForUpdate()->first()) {
                if ($tracked) {
                    if (($old->legacy_record_id !== null && (int) $old->legacy_record_id !== $r['legacy_record_id']) || (int) $old->attendance_status !== $r['attendance_status']) {
                        throw new \RuntimeException('V2_ATTENDANCE_CONFLICT');
                    }
                    if ($old->legacy_record_id === null) {
                        $q->update(['legacy_record_id' => $r['legacy_record_id']]);
                    }
                }
                $report['existing']++;
                $report['skipped']++;
            } else {
                $this->db->table('ppb_evaluation_attendance')->insert($r);
                $report['inserted']++;
            }
        }

        return $report;
    }
}
