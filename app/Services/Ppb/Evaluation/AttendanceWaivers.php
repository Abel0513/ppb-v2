<?php
namespace App\Services\Ppb\Evaluation;
use Illuminate\Support\Facades\{DB,Schema};
/** D2 / ADM:621-634: cancel ONE derived absence, without rewriting assignments. */
final class AttendanceWaivers {
 public static function rows(?array $games=null){
  if(!Schema::hasTable('ppb_attendance_waivers'))return collect();
  return DB::table('ppb_attendance_waivers')->when($games!==null,fn($q)=>$q->whereIn('game_id',$games))->get()->map(function($r){$r->waived_submission_id=$r->submission_id;return $r;});
 }
 public static function references(iterable $ids):bool {return Schema::hasTable('ppb_attendance_waivers')&&DB::table('ppb_attendance_waivers')->whereIn('submission_id',collect($ids)->all())->exists();}
}
