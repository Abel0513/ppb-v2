<?php

namespace App\Services\Ppb\Evaluation;

use App\Models\PpbAnalyst;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/** Owner L1: one durable namespace. Legacy ids are reserved INCLUDING non-roster profiles. */
final class PublicAnalystIdentity
{
    private bool $conflict = false;

    public function hasConflict(): bool
    {
        return $this->conflict;
    }

    public function reservations(): array
    {
        $ids = array_keys(app(EvaluationSubjects::class)->mappings());
        if (Schema::hasTable('ppb_public_analyst_ids')) {
            $ids = array_merge($ids, DB::table('ppb_public_analyst_ids')->where('subject_type', 'legacy')->pluck('public_id')->all());
        }

        return array_map(fn ($id) => ['id' => (int) $id], array_values(array_unique($ids)));
    }

    public function allocate(array $profiles): array
    {
        if (! array_is_list($profiles)) {
            throw new \RuntimeException('PUBLIC_ANALYST_SOURCE_INVALID');
        }
        $seen = [];
        foreach ($profiles as $p) {
            $id = $p['id'] ?? null;
            if ((! is_int($id) && (! is_string($id) || ! ctype_digit($id))) || (int) $id < 1 || (int) $id >= PHP_INT_MAX || isset($seen[(int) $id])) {
                throw new \RuntimeException('PUBLIC_ANALYST_SOURCE_INVALID');
            }$seen[(int) $id] = true;
        }
        $max = max([0, ...array_keys($seen)]);

        return DB::transaction(function () use ($profiles, $max) {
            DB::table('ppb_public_analyst_id_scopes')->insertOrIgnore(['id' => 1, 'next_id' => $max + 1]);
            $scope = DB::table('ppb_public_analyst_id_scopes')->where('id', 1)->lockForUpdate()->first();
            $table = DB::table('ppb_public_analyst_ids');
            foreach ($profiles as $p) {
                $id = (int) $p['id'];
                $old = (clone $table)->where('public_id', $id)->first();
                if ($old && ($old->subject_type !== 'legacy' || (int) $old->subject_id !== $id)) {
                    throw new \RuntimeException('PUBLIC_ANALYST_ID_CONFLICT');
                }$table->insertOrIgnore(['public_id' => $id, 'subject_type' => 'legacy', 'subject_id' => $id]);
            }
            $next = max($max + 1, (int) $scope->next_id, 1 + (int) (clone $table)->max('public_id'));
            $count = 0;
            $mapping = app(EvaluationSubjects::class)->mappings();
            $subjects = PpbAnalyst::whereIn('user_type', [0, 1])->orderBy('id')->get(['id'])->reject(fn ($a) => in_array((int) $a->id, $mapping, true))->map(fn ($a) => ['type' => 'v2', 'id' => (int) $a->id]);
            foreach ($subjects as $s) {
                if ($s['type'] !== 'v2' || (clone $table)->where('subject_type', 'v2')->where('subject_id', $s['id'])->exists()) {
                    continue;
                }
                $table->insert(['public_id' => $next++, 'subject_type' => 'v2', 'subject_id' => $s['id']]);
                $count++;
            }
            DB::table('ppb_public_analyst_id_scopes')->where('id', 1)->update(['next_id' => $next]);

            return ['allocated' => $count, 'legacy_max' => $max];
        });
    }

    public function id(array $subject): ?int
    {
        if ($subject['type'] === 'legacy') {
            return (int) $subject['id'];
        }
        if (! Schema::hasTable('ppb_public_analyst_ids')) {
            return null;
        }
        $id = DB::table('ppb_public_analyst_ids')->where('subject_type', $subject['type'])->where('subject_id', $subject['id'])->value('public_id');

        return $id === null ? null : (int) $id;
    }

    public function resolve(int $id): ?array
    {
        $this->conflict = false;
        $subjects = app(EvaluationSubjects::class)->all();
        $legacy = collect($subjects)->first(fn ($s) => $s['type'] === 'legacy' && $s['id'] === $id);
        $reserved = collect($this->reservations())->contains(fn ($p) => (int) $p['id'] === $id);
        $row = Schema::hasTable('ppb_public_analyst_ids') ? DB::table('ppb_public_analyst_ids')->where('public_id', $id)->first() : null;
        if ($row && $reserved && ($row->subject_type !== 'legacy' || (int) $row->subject_id !== $id)) {
            $this->conflict = true;
            Log::warning('PUBLIC_ANALYST_ID_CONFLICT');

            return null;
        }
        if ($legacy) {
            return $legacy;
        }
        if (! $row || $reserved) {
            return null;
        }

        return collect($subjects)->first(fn ($s) => $s['type'] === $row->subject_type && (int) $s['id'] === (int) $row->subject_id);
    }
}
