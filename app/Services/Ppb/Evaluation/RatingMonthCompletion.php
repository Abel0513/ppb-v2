<?php

namespace App\Services\Ppb\Evaluation;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class RatingMonthCompletion
{
    public static function record(string $ratingMonth, int $actor): void
    {
        DB::table('ppb_rating_month_completions')->upsert([
            'rating_month' => $ratingMonth, 'completed_at' => now(), 'actor_id' => $actor,
        ], ['rating_month'], ['completed_at', 'actor_id']);
    }

    public static function allowsSalary(string $salaryMonth): bool
    {
        // MonthlyRatingRebuild scores the month preceding the selected rating month.
        $ratingMonth = CarbonImmutable::parse($salaryMonth.'-01', 'Asia/Taipei')->addMonth()->format('Y-m');

        return DB::table('ppb_rating_month_completions')->where('rating_month', $ratingMonth)->exists();
    }
}
