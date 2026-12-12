<?php
namespace App\Services\Ppb\Evaluation;
use Illuminate\Support\Facades\DB;
/** Owner J/F3: latest effective rating <= today, V2 wins ties; no profile writes. */
final class CurrentRating {
 public function resolve(array $subject,array $ratings=[]):?int {
  $month=now('Asia/Taipei')->format('Y-m');$prior=now('Asia/Taipei')->startOfMonth()->subMonth()->format('Y-m');
  $local=DB::table('ppb_evaluations')->where('subject_type',$subject['type'])->where('subject_id',$subject['id'])->where('month','<=',$prior)->whereNotNull('next_rating_level')->orderByDesc('month')->first();
  $old=collect($ratings)->filter(fn($r)=>$r['rating_month']<=$month&&isset($r['rating_level']))->sortByDesc('rating_month')->first();
  if($local&&(!$old||\Carbon\CarbonImmutable::parse($local->month.'-01')->addMonth()->format('Y-m')>=$old['rating_month']))return (int)$local->next_rating_level;
  return $old?(int)$old['rating_level']:(($subject['rating_level']??null)===null?null:(int)$subject['rating_level']);
 }
}
