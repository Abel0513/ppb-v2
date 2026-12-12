<?php
namespace Tests\Unit;
use App\Services\Ppb\Evaluation\{AnalystListScore,EvaluationReport,LegacyScheduleCalculator,LegacyRatingCalculator,LegacyMonthSelector};
use PHPUnit\Framework\TestCase;
final class AnalystListScoreTest extends TestCase {
 private function row(int $id,int $result=1,bool $sub=false,bool $bonus=false):array {
  return array_replace(array_combine(LegacyScheduleCalculator::RATING_FIELDS,[60,60,60,20,20,20,20,10,0]),['id'=>$id,'recommended_time'=>'2026-12-01 11:00:00','_author_key'=>'legacy:2','_absence_key'=>null,'_is_substitution'=>$sub,'_schedule_key'=>'legacy:1','is_long'=>0,'is_bonus'=>(int)$bonus,'is_win'=>$result]);
 }
 private function calculate(array $rows,?float $interaction=40):array {
  $sel=(new LegacyMonthSelector)->select($rows,'legacy:2','2026-12',[]);
  return (new EvaluationReport(new LegacyScheduleCalculator,new LegacyRatingCalculator))->calculate($sel,['score_interaction_avg'=>$interaction,'score_initiative'=>0,'score_extra_adjustment'=>0],[],[],0,null);
 }
 public function test_owner_w4_regular_substitute_and_bonus_use_existing_rating_without_changing_view():void {
  $rows=[];foreach(range(1,16) as $id)$rows[]=$this->row($id,$id<=8||$id>12?1:2,$id>12);
  $r=$this->calculate($rows);self::assertSame(4,$r['view']['score_winrate_bonus']);self::assertSame(2,$r['rating']['score_winrate_bonus']);self::assertSame(69.0,$r['view']['total_score']);
  self::assertSame(67,AnalystListScore::fromReport(['current'=>$r,'has_monthly_evaluation'=>true]));self::assertSame(60,AnalystListScore::fromReport(['current'=>$r,'has_monthly_evaluation'=>false]));
  $bonus=$this->row(17,1,false,true);$bonus['score_delivery_time']=40;
  $with=$this->calculate([...$rows,$bonus]);self::assertSame(13,$with['counts']['rated']);self::assertSame(12,$with['counts']['settled_rating']);self::assertNotSame($r['rating']['score_delivery_time'],$with['rating']['score_delivery_time']);
  foreach([0,3] as $unsettled){$new=$this->calculate([...$rows,$this->row(18,$unsettled)]);self::assertSame($r['rating'],$new['rating']);}
 }
 public function test_owner_w4_absence_penalties_null_components_and_rounding():void {
  $abs=$this->row(90);$abs['_author_key']='legacy:3';$abs['_absence_key']='legacy:2';$abs['_is_substitution']=true;
  $r=$this->calculate([$this->row(1),$abs]);self::assertSame(40.0,$r['rating']['score_delivery_time']);self::assertSame(50.0,$r['rating']['score_compliance']);self::assertSame(45.0,$r['rating']['score_professionalism']);
  self::assertSame(60,AnalystListScore::fromReport(['current'=>$this->calculate([$this->row(1)],null),'has_monthly_evaluation'=>true]));
  self::assertSame(60,AnalystListScore::fromReport(['current'=>$this->calculate([]),'has_monthly_evaluation'=>true]));
  $r=$this->calculate([$this->row(1)],45.5);self::assertSame(66.0,$r['rating']['total_score']);
  $calc=new LegacyScheduleCalculator;$p=$this->row(1);$p['score_delivery_time']=61;
  self::assertSame(71.0,$calc->monthly([$p,$this->row(2)],0,0,0)['score_delivery_time']);
 }
 public function test_owner_w4_all_winrate_thresholds_and_minimum_count():void {
  $calc=new LegacyScheduleCalculator;
  foreach([[5999,10000,0],[6000,10000,1],[6499,10000,1],[6500,10000,2],[6999,10000,2],[7000,10000,3],[7099,10000,3],[7100,10000,4],[11,11,0],[12,12,4]] as [$win,$settled,$want])self::assertSame($want,$calc->winrateBonus($settled,$win,0));
  self::assertSame(1,$calc->winrateBonus(12,8,1),'Absence belongs in denominator');
 }
}
