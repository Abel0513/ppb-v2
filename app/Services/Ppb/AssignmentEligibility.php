<?php

namespace App\Services\Ppb;

use App\Models\PpbAnalyst;

final class AssignmentEligibility
{
    public const WRITERS = [0, 1];
    public const REVIEWERS = [1, 2];

    public static function canWrite(int $id): bool
    {
        return PpbAnalyst::whereKey($id)->where('status', 'active')->whereIn('user_type', self::WRITERS)->exists();
    }

    public static function roster(array $slots): array
    {
        return [...($slots['short'] ?? []), $slots['bonus'] ?? null, $slots['long'] ?? null];
    }

    /** Call inside the game transaction. Lock outgoing people too, but allow replacing ineligible staff. */
    public static function lock(array $writers, ?int $reviewer = null, array $outgoing = []): void
    {
        $writers = array_unique(array_map('intval', array_filter($writers)));
        $ids = array_unique(array_filter([...$writers, $reviewer, ...$outgoing]));
        if (!$ids) return;

        sort($ids, SORT_NUMERIC);
        $people = PpbAnalyst::whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        foreach ($writers as $id) {
            $writer = $people->get($id);
            abort_unless($writer?->status === 'active' && in_array($writer->user_type, self::WRITERS, true),
                422, '撰稿與代班人員必須是啟用中的分析師或核稿＋分析師，請重新選擇。');
        }
        if ($reviewer !== null) {
            $person = $people->get($reviewer);
            abort_unless($person?->status === 'active' && in_array($person->user_type, self::REVIEWERS, true),
                422, '核稿人員必須是啟用中的核稿或核稿＋分析師，請重新選擇。');
        }
    }
}
