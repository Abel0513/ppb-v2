<?php
namespace Tests\Unit;
use App\Services\Ppb\Evaluation\{LegacyPhp56Sort,LegacyFilesortOrder};
use PHPUnit\Framework\TestCase;
final class LegacyPhp56SortTest extends TestCase
{
 public const EXPECTED=['G1 曠職','G4 一般','G4 BONUS','G5 BONUS','G5 一般','G9 一般','G13 分析文','G13 BONUS','G13 一般','G16 一般','G19 一般','G22 一般','G27 曠職','G29 一般'];
 public function test_owner_verified_fourteen_rows_reproduce_php56_unstable_sort():void {
  // 舊站為 PHP 5.6 不穩定 usort，順序刻意重現舊站，不是 bug。
  // PHP-5.6.40/Zend/zend_qsort.c::zend_qsort_r; ADM:2738–2743.
  $rows=json_decode(file_get_contents(__DIR__.'/../Fixtures/evaluation/php56-order.json'),true);
  $out=LegacyPhp56Sort::usort($rows,fn($a,$b)=>$a['recommended_time']<=>$b['recommended_time']);
  self::assertSame(self::EXPECTED,array_column($out,'case_label'));
  self::assertSame('G4 一般',$rows[0]['case_label'],'Pure function must not change caller input');
 }
 public function test_empty_singleton_reindex_and_distinct_values():void {
  self::assertSame([],LegacyPhp56Sort::usort([],fn($a,$b)=>$a<=>$b));
  self::assertSame([9],LegacyPhp56Sort::usort(['x'=>9],fn($a,$b)=>$a<=>$b));
  foreach([range(1,60),range(60,1),[3,1,2,1,0,-1]] as $a){$expected=$a;sort($expected);self::assertSame($expected,LegacyPhp56Sort::usort($a,fn($x,$y)=>$x<=>$y));}
 }

 public function test_four_owner_observed_mysql_input_orders_match_the_old_public_pages():void {
  $cases=json_decode(file_get_contents(__DIR__.'/../Fixtures/evaluation/php56-filesort-cases.json'),true);
  foreach($cases as $case){
   // These are actual SELECT output orders, not a guessed filesort rule.
   $a=$case['groups'];$input=array_merge($a['A'],$a['B'],$a['C']);
   $out=LegacyPhp56Sort::usort($input,fn($x,$y)=>$x['recommended_time']<=>$y['recommended_time']);
   self::assertSame($case['expected_ids'],array_column($out,'id'),$case['analyst_id'].'/'.$case['month']);
  }
 }
 public function test_id_ascending_control_explains_why_the_proven_rowid_key_is_required():void {
  $case=json_decode(file_get_contents(__DIR__.'/../Fixtures/evaluation/php56-filesort-cases.json'),true)[2];
  $groups=$case['groups'];usort($groups['A'],fn($a,$b)=>[$a['recommended_time'],$a['id']]<=>[$b['recommended_time'],$b['id']]);
  $out=LegacyPhp56Sort::usort(array_merge($groups['A'],$groups['B'],$groups['C']),fn($x,$y)=>$x['recommended_time']<=>$y['recommended_time']);
  self::assertNotSame($case['expected_ids'],array_column($out,'id'));
  $tie=array_values(array_filter($out,fn($p)=>$p['recommended_time']==='2026-11-12 16:00:00'));
  self::assertSame([4094,4099],array_column($tie,'id'));self::assertSame([0,1],array_column($tie,'is_bonus'));
  // Numeric-id control differs; the production rowid key now reproduces the old result.
 }

 public function test_rowid_keys_reconstruct_all_twelve_queries_from_shuffled_fixtures_then_all_four_pages():void {
  $cases=json_decode(file_get_contents(__DIR__.'/../Fixtures/evaluation/php56-filesort-cases.json'),true);
  foreach($cases as $case){$groups=[];
   foreach($case['groups'] as $key=>$observed){
    $shuffled=array_map(fn($p)=>$p+['_source_type'=>'legacy','_source_id'=>$p['id']],array_reverse($observed));
    $groups[$key]=LegacyFilesortOrder::sort($shuffled);
    self::assertSame(array_column($observed,'id'),array_column($groups[$key],'id'),$case['analyst_id'].'/'.$case['month'].' SQL '.$key);
   }
   $out=LegacyPhp56Sort::usort(array_merge($groups['A'],$groups['B'],$groups['C']),fn($a,$b)=>$a['recommended_time']<=>$b['recommended_time']);
   self::assertSame($case['expected_ids'],array_column($out,'id'));
  }
 }
 public function test_native_ids_remain_numeric_and_mixed_source_slots_are_not_given_new_precedence():void {
  $row=fn($id,$type)=>['_source_id'=>$id,'_source_type'=>$type,'recommended_time'=>'2026-12-09 11:00:00'];
  $native=LegacyFilesortOrder::sort([$row(256,'v2'),$row(255,'v2')]);self::assertSame([255,256],array_column($native,'_source_id'));
  $legacy=LegacyFilesortOrder::sort([$row(4607,'legacy'),$row(4609,'legacy')]);self::assertSame([4609,4607],array_column($legacy,'_source_id'));
  $mixed=LegacyFilesortOrder::sort([$row(4607,'legacy'),$row(256,'v2'),$row(4609,'legacy'),$row(255,'v2')]);
  self::assertSame([4609,255,4607,256],array_column($mixed,'_source_id'));self::assertSame(['legacy','v2','legacy','v2'],array_column($mixed,'_source_type'));
 }
}
