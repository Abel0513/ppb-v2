<?php
namespace App\Services\Ppb\Evaluation;
/** ADM:3164–3285, owner W4: reuse ARC-equivalent rating, never the single-page view. */
final class AnalystListScore {
 public static function fromReport(array $report):int {return ($report['has_monthly_evaluation']??false)?(int)$report['current']['rating']['total_score']:60;}
}
