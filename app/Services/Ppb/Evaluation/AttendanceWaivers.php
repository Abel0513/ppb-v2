<?php
namespace App\Services\Ppb\Evaluation;
use Illuminate\Support\Facades\{DB,Schema};
/** D2 / ADM:621-634: cancel ONE derived absence, without rewriting assignments.
 *  C2 (owner 2026-12-16, ADM:621-633): deleting a 曠職 record also clears that pick's is_substitute,
 *  so a waived submission is no longer shown or counted as a substitution. */
final class AttendanceWaivers {
 public static function rows(?array $games=null){
  if(!Schema::hasTable('ppb_attendance_waivers'))return collect();
  return DB::table('ppb_attendance_waivers')->when($games!==null,fn($q)=>$q->whereIn('game_id',$games))->get()->map(function($r){$r->waived_submission_id=$r->submission_id;return $r;});
 }
 /** Submission ids whose substitute marker was cleared by an attendance delete (ADM:626-633). */
 public static function clearedSubmissions(?array $games=null):array {return self::rows($games)->pluck('submission_id')->map(fn($id)=>(int)$id)->flip()->all();}
 public static function references(iterable $ids):bool {return Schema::hasTable('ppb_attendance_waivers')&&DB::table('ppb_attendance_waivers')->whereIn('submission_id',collect($ids)->all())->exists();}
}
