<?php

declare(strict_types=1);

namespace App\Services\Ppb\Evaluation;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class EvaluationRatingLookup
{
    public function __construct(private LocalEvaluationData $data) {}

    public function find(array $subject, string $month, mixed $key): ?array
    {
        if (! is_string($key) || ! preg_match('/^(legacy|v2):([1-9][0-9]*)$/D', $key, $match)) {
            return null;
        }
        $id = (int) $match[2];
        if ((string) $id !== $match[2]) {
            return null;
        }
        $game = $match[1] === 'legacy'
            ? DB::table('ppb_legacy_pick_contents')->where('source_pick_id', $id)->value('game_id')
            : DB::table('ppb_submissions')->where('id', $id)->value('game_id');
        if (! $game) {
            return null;
        }
        $start = CarbonImmutable::createFromFormat('!Y-m', $month, 'Asia/Taipei');
        foreach ($this->data->records($start, $start->addMonth(), gameId: (int) $game) as $pick) {
            if ($pick['_author_key'] !== $subject['type'].':'.$subject['id'] || $key !== $pick['_source_type'].':'.$pick['_source_id']) {
                continue;
            }
            $override = DB::table('ppb_evaluation_ratings')->where('subject_type', $subject['type'])->where('subject_id', $subject['id'])
                ->where('source_type', $match[1])->where('source_id', $id)->first();
            $scores = array_intersect_key($pick, array_flip(LegacyScheduleCalculator::RATING_FIELDS));
            if ($override) {
                foreach ($scores as $field => $_) {
                    $scores[$field] = (int) $override->$field;
                }
            }

            return $scores;
        }

        return null;
    }

    public function months(array $subject, CarbonImmutable $start, CarbonImmutable $end): array
    {
        return $this->data->records($start, $end)->where('_author_key', $subject['type'].':'.$subject['id'])
            ->map(fn ($row) => substr($row['recommended_time'], 0, 7))->unique()->values()->all();
    }
}
