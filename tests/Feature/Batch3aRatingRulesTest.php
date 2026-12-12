<?php
namespace Tests\Feature;
use App\Services\Ppb\Evaluation\LegacyRatingCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
final class Batch3aRatingRulesTest extends TestCase {
 public static function boundaries():array {
  $out=[];foreach([0,1,2,3] as $base)foreach([null,$base,($base+1)%4] as $prevBase)foreach([0,39,40,49,50,59,60,67,68] as $score)foreach([0,59,60,67,68] as $prev){$out[]=[$base,$prevBase,$score,$prev];}return $out;
 }
 public function test_old_1224_1311_oracle_all_level_reset_and_score_boundaries():void {
 foreach(self::boundaries() as [$base,$pb,$cur,$prev]){
  // Verbatim rule branches of supplied verify_rating_update.py::old_rule.
  $level=$base;$terminate=false;$reset=$pb!==null&&$pb!==$base;
  if(0<$cur&&$cur<40){$level=max(0,$base-1);$terminate=true;}
  elseif(0<$cur&&$cur<50)$level=max(0,$base-1);
  elseif(!$reset&&$prev>=68&&$cur>=68)$level=min(3,$base+1);
  elseif(!$reset&&0<$prev&&$prev<60&&0<$cur&&$cur<60)$level=max(0,$base-1);
  self::assertSame(['rating_level'=>$level,'is_reset'=>$reset,'is_terminate'=>$terminate],(new LegacyRatingCalculator)->rating($base,$pb,$cur,$prev));
 }}
 public function test_owner_p5_fixture_exact_roster_and_missing_history_fallback():void {
  $lines=explode("\n",file_get_contents(base_path('tests/Fixtures/rating-update/r19p-p5.tsv')));$rows=[];
  foreach(array_slice($lines,2) as $line){$c=explode("\t",$line);if(count($c)===9)$rows[$c[0]]=$c;}
  self::assertCount(33,$rows);foreach([52,53,54,55] as $id){self::assertSame('NULL',$rows[$id][4]);self::assertSame('NULL',$rows[$id][5]);self::assertSame('1',$rows[$id][3]);}
 }

 public function test_calculator_matches_the_actual_owner_supplied_python_old_rule():void {
  $cases=[];$actual=[];foreach(self::boundaries() as [$base,$previous,$cur,$prev]){$cases[]=[$base,$previous!==null&&$previous!==$base,$cur,$prev];$r=(new LegacyRatingCalculator)->rating($base,$previous,$cur,$prev);$actual[]=[$r['rating_level'],(int)$r['is_terminate']];}
  $python="import json,runpy,sys; m=runpy.run_path('scripts/legacy/verify_rating_update.py'); print(json.dumps([m['old_rule'](*c) for c in json.load(sys.stdin)]))";
  $p=new \Symfony\Component\Process\Process(['python3','-c',$python],base_path());$p->setInput(json_encode($cases));$p->run();self::assertTrue($p->isSuccessful(),$p->getErrorOutput());self::assertSame($actual,json_decode($p->getOutput(),true,512,JSON_THROW_ON_ERROR));
 }
}
