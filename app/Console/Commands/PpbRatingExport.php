<?php
namespace App\Console\Commands;
use Illuminate\Console\Command;
use App\Services\Ppb\Evaluation\{EvaluationSubjects,EvaluationService};
final class PpbRatingExport extends Command {
 protected $signature='ppb:rating-export {--months=2026-09,2026-10,2026-11}';
 protected $description='SELECT-only rating comparison JSON; numeric ids only';
 public function handle(EvaluationSubjects $subjects,EvaluationService $service):int {
  $months=explode(',',$this->option('months'));foreach($months as $m)if(!preg_match('/^\d{4}-(?:0[1-9]|1[0-2])$/D',$m))return self::FAILURE;
  $rows=[];foreach($subjects->all() as $s){if($s['type']!=='legacy')continue;foreach($months as $month){$r=$service->load($s,$month);$prior=\Carbon\CarbonImmutable::parse($month.'-01')->subMonth()->format('Y-m');$c=$r['current'];$p=$r['history'][$prior];$rows[]=['analyst_id'=>$s['id'],'month'=>$month,'score_current'=>(int)$c['rating']['total_score'],'score_prev'=>(int)$p['rating']['total_score'],'v2_next_level'=>$c['next_rating']['rating_level'],'v2_base'=>$c['level']??$s['rating_level'],'v2_prev_level'=>$p['level']];}}
  $this->line(json_encode($rows,JSON_THROW_ON_ERROR));return self::SUCCESS;
 }
}
