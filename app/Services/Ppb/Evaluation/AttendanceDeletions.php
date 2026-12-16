<?php

declare(strict_types=1);

namespace App\Services\Ppb\Evaluation;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class AttendanceDeletions
{
    public const TABLE = 'ppb_attendance_deletions';

    public function deletedLegacyIds(?int $subjectId = null): array
    {
        if (!\App\Support\Ppb\RequestMemo::hasTable(self::TABLE)) {
            return [];
        }

        return DB::table(self::TABLE)->whereNull('restored_at')
            ->when($subjectId !== null, fn ($query) => $query->where('subject_type', 'legacy')->where('subject_id', $subjectId))
            ->orderBy('legacy_record_id')->pluck('legacy_record_id')->map(fn ($id) => (string) $id)->all();
    }

    public function filterLegacyRows(array $rows, array $deletedIds, string $idField): array
    {
        $deleted = array_fill_keys($deletedIds, true);

        return array_values(array_filter($rows, fn ($row) => !isset($deleted[$row[$idField]])));
    }

    public function filterSnapshot(array $snapshot, int $subjectId): array
    {
        $ids = $this->deletedLegacyIds($subjectId);
        if ($ids) {
            $snapshot['attendance'] = $this->filterLegacyRows($snapshot['attendance'], $ids, 'id');
            $snapshot['source_sha256'] = hash('sha256', json_encode([$snapshot['source_sha256'], $ids], JSON_THROW_ON_ERROR));
        }

        return $snapshot;
    }

    public function reportCacheVersion(): string
    {
        // Capture the version before reading or computing a summary, so a
        // concurrent deletion cannot publish old values into the new namespace.
        $lastDelete = Schema::hasTable('ppb_auth_audits')
            ? DB::table('ppb_auth_audits')->where('event', 'like', 'attendance.deleted#%')->max('id')
            : null;

        // Stored 勝負切換 results change every legacy summary; old analyststats recomputed on each request.
        $results = Schema::hasTable('ppb_pick_results')
            ? DB::table('ppb_pick_results')->selectRaw('COUNT(*) AS n, COALESCE(SUM(revision), 0) AS r, COALESCE(MAX(updated_at), \'\') AS u')->first()
            : null;

        return hash('sha256', json_encode([$lastDelete, $this->deletedLegacyIds(), $results ? [(int) $results->n, (int) $results->r, (string) $results->u] : null], JSON_THROW_ON_ERROR));
    }
}
