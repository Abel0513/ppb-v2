<?php
namespace App\Services\Ppb;

use App\Models\PpbAssignment;
use App\Models\PpbGame;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class FormManuscripts
{
    /** Browser form submissions normalize textarea line endings. Preserve the original bytes on a no-op. */
    private function normalized(string $text): string
    {
        return str_replace(["\r\n", "\r"], "\n", $text);
    }

    /** @return array{array, ?array} Changed fields and optional archive defaults. */
    public function changes(PpbAssignment $a, ?object $row, array $fields): array
    {
        $imported = $row?->status === 'legacy_imported' && $row->legacy_source_pick_id !== null;
        $archive = $imported ? DB::table('ppb_legacy_pick_contents')->where('source_pick_id', $row->legacy_source_pick_id)
            ->where('game_id', $a->game_id)->where('kind', $a->kind)->first() : null;
        $original = [
            'recommend_pick' => (string) ($archive?->recommend_pick ?? $row?->recommend_pick),
            'analysis_text' => (string) ($archive?->short_analysis ?? $row?->analysis_text),
        ];
        $values = [];
        foreach (['recommend' => 'recommend_pick', 'analysis' => 'analysis_text'] as $field => $column) {
            $input = (string) ($fields[$field] ?? $original[$column]);
            // A single-line input strips line breaks from an imported recommendation.
            if ($column === 'recommend_pick' && $input === str_replace(["\r", "\n"], '', $original[$column])) continue;
            if ($this->normalized($input) !== $this->normalized($original[$column])) {
                $values[$column] = $input;
            }
        }
        return [$values, $imported ? $original : null];
    }

    public function apply(PpbGame $game, array $patch): void
    {
        foreach ($game->assignments()->where('status', 'active')->whereIn('kind', ['pick', 'bonus'])->lockForUpdate()->get() as $a) {
            $key = $a->kind === 'bonus' ? 'b' : (string) $a->slot_no;
            if (!isset($patch[$key])) continue;
            $rows = DB::table('ppb_submissions')->where('assignment_id', $a->id)->lockForUpdate()->get();
            if ($rows->count() > 1) throw ValidationException::withMessages(['schedule' => '稿件資料重複，請先核對。']);
            $row = $rows->first();
            [$values, $archive] = $this->changes($a, $row, $patch[$key]);
            $bodyChanged = isset($values['analysis_text']);
            $imported = $archive !== null;
            $query = DB::table('ppb_line_manuscript_states')->where('assignment_id', $a->id);
            $state = $imported || $bodyChanged ? $query->lockForUpdate()->first() : null;
            // Reassigning an import must materialize the archive under the new author for evaluations.
            $reassigned = $imported && $state?->source_analyst_id !== null
                && (int) $state->source_analyst_id !== (int) $a->current_analyst_id;
            if (!$values && !$reassigned) continue;
            if ($imported) {
                app(PickResults::class)->inheritManual($game->id, $a->id, $row->legacy_source_pick_id);
                $values += $archive + ['status' => 'submitted', 'submitted_at' => $row->submitted_at ?? now()];
            }
            $values['updated_at'] = now();
            if ($row) {
                DB::table('ppb_submissions')->where('id', $row->id)->update($values);
            } else {
                DB::table('ppb_submissions')->insert($values + ['assignment_id' => $a->id, 'game_id' => $game->id,
                    'kind' => $a->kind, 'submitted_analyst_id' => $a->current_analyst_id,
                    'status' => 'submitted', 'submitted_at' => now(), 'created_at' => now()]);
            }

            if (!$bodyChanged && !$imported) continue;
            $metadata = ['updated_at' => now()];
            if ($bodyChanged || !$state?->content_sha256) {
                $metadata['content_sha256'] = hash('sha256', $values['analysis_text']);
            }
            if (isset($metadata['content_sha256'])) {
                $metadata['score_defaults_sha256'] = trim((string) $values['analysis_text']) === '' ? null : $metadata['content_sha256'];
            }
            if ($bodyChanged) $metadata += ['score_typos' => null, 'score_tone' => null];
            if ($imported) {
                $metadata += ['legacy_source_pick_id' => $row->legacy_source_pick_id,
                    'source_analyst_id' => $state?->source_analyst_id ?? $row->submitted_analyst_id];
            }
            if ($state) $query->update($metadata);
            else DB::table('ppb_line_manuscript_states')->insert($metadata + ['assignment_id' => $a->id, 'created_at' => now()]);
        }
    }
}
