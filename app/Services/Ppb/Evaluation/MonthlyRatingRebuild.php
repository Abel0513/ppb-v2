<?php

namespace App\Services\Ppb\Evaluation;

use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** AnalystRatingController:1032-1055,1066-1145; V2 receipts replace old upserts. */
final class MonthlyRatingRebuild
{
    public function run(string $ratingMonth, int $actor): array
    {
        $month = CarbonImmutable::parse($ratingMonth.'-01', 'Asia/Taipei')->subMonth()->format('Y-m');
        $rows = [];
        $failures = [];
        foreach (app(EvaluationSubjects::class)->all() as $subject) {
            try {
                $report = app(EvaluationService::class)->load($subject, $month);
                $cur = $report['current'];
                $previous = $report['history'][CarbonImmutable::parse($month.'-01')->subMonth()->format('Y-m')];

                $next = $cur['next_rating'];
                $base = $cur['level'] ?? $subject['rating_level'] ?? 2;
                $level = $next['rating_level'];
                $c = (int) $cur['rating']['total_score'];
                $p = (int) $previous['rating']['total_score'];
                $reset = $next['is_reset'];
                // AnalystRatingController:1227,1238,1249,1263,1279,1289,1296-1298,1302-1311.
                $reason = match (true) {
                    $c > 0 && $c < 40 => '單月評分不滿 40 分，可主動解除合作關係，並先降一級',
                    $c > 0 && $c < 50 => '單月評分不滿 50 分，直接降一級',
                    ! $reset && $p >= 68 && $c >= 68 => '連續兩個月績效達 68 分以上，升一級',
                    ! $reset && $p > 0 && $p < 60 && $c > 0 && $c < 60 => '連續兩個月未達 60 分，降一級',
                    $c >= 60 => '每月達 60 分以上，維持原評級',
                    $reset => '前一輪已升降級，本月重新統計，暫時維持',
                    default => '未觸發升降級條件，維持原評級'
                };
                $row = [
                    'analyst_id' => $subject['id'], 'subject_type' => $subject['type'], 'analyst_name' => $subject['label'],
                    'rating_month' => $ratingMonth, 'base_text' => ['C', 'B', 'A', 'S'][$base], 'rating_text' => ['C', 'B', 'A', 'S'][$level],
                    'base_level' => $base, 'rating_level' => $level, 'change_type' => $level > $base ? '升級' : ($level < $base ? '降級' : '維持'),
                    'score_month' => $month, 'score_current' => $c, 'score_prev' => $p,
                    'is_reset' => (int) $reset, 'is_terminate' => (int) $next['is_terminate'], 'reason' => $reason,
                ];
                $result = app(EvaluationWriter::class)->save($subject, $month, 'rebuild', [], (string) Str::uuid(), (int) $report['revision'], $report['source_sha256'], $actor);
                $rows[] = $row + ['save_result' => $result];
            } catch (\Throwable $e) {
                $reason = match (true) {
                    $e instanceof ValidationException => '評鑑資料未通過驗證',
                    $e instanceof HttpExceptionInterface && $e->getStatusCode() === 409 => '評鑑資料已變更，請重新整理後重試',
                    $e instanceof QueryException => '資料庫讀寫失敗',
                    default => '評級計算或儲存失敗，請聯繫管理員',
                };
                Log::error('月評級重算失敗', ['month' => $ratingMonth, 'type' => $subject['type'], 'id' => $subject['id'], 'error' => $e::class]);
                $failures[] = $rows[] = ['analyst_id' => $subject['id'], 'subject_type' => $subject['type'], 'analyst_name' => $subject['label'], 'reason' => $reason, 'save_result' => false];
            }
        }

        return ['rating_month' => $ratingMonth, 'total' => count($rows), 'success' => count($rows) - count($failures), 'fail' => count($failures), 'failures' => $failures, 'rows' => $rows];
    }
}
