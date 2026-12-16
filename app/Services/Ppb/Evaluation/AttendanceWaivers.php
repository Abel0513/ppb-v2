<?php
namespace App\Services\Ppb\Evaluation;
use Illuminate\Support\Facades\{DB,Schema};
/** D2 / ADM:621-634: cancel ONE derived absence, without rewriting assignments.
 *  C2 (owner 2026-12-16, ADM:621-633): deleting a 曠職 record also clears that pick's is_substitute,
 *  so a waived submission is no longer shown or counted as a substitution. */
final class AttendanceWaivers {
 public static function rows(?array $games=null){
  if(!\App\Support\Ppb\RequestMemo::hasTable('ppb_attendance_waivers'))return collect();
  return DB::table('ppb_attendance_waivers')->when($games!==null,fn($q)=>$q->whereIn('game_id',$games))->get()->map(function($r){$r->waived_submission_id=$r->submission_id;return $r;});
 }
 /** Submission ids whose substitute marker was cleared by an attendance delete (ADM:626-633). */
 public static function clearedSubmissions(?array $games=null):array {return self::rows($games)->pluck('submission_id')->map(fn($id)=>(int)$id)->flip()->all();}
 /** C2 gap: a substitute B without a manuscript row has no submission to waive, so the delete records the
  *  cleared assignment in ppb_schedule_events (ADM:626-633 clears the pick regardless of content).
  *  The record is void once the assignment's substitution history changes again. */
 public const CLEARED_EVENT='attendance.substitute_cleared';
 public static function clearedAssignments(?array $games=null):array {
  if(!\App\Support\Ppb\RequestMemo::hasTable('ppb_schedule_events'))return [];
  $events=DB::table('ppb_schedule_events')->where('event',self::CLEARED_EVENT)->when($games!==null,fn($q)=>$q->whereIn('game_id',$games))->orderBy('id')->get(['detail_json']);
  if($events->isEmpty())return [];
  $marks=[];
  foreach($events as $e){$d=json_decode((string)$e->detail_json,true);if(isset($d['assignment_id']))$marks[(int)$d['assignment_id']]=(int)($d['substitution_id']??0);}
  $ids=array_keys($marks);
  $latest=Schema::hasTable('ppb_substitutions')?DB::table('ppb_substitutions')->whereIn('assignment_id',$ids)->groupBy('assignment_id')->selectRaw('assignment_id, MAX(id) as last_id')->pluck('last_id','assignment_id'):collect();
  $current=DB::table('ppb_assignments')->whereIn('id',$ids)->get(['id','original_analyst_id','current_analyst_id'])->keyBy('id');
  $out=[];
  foreach($marks as $id=>$sub){$a=$current[$id]??null;if($a&&(int)$a->original_analyst_id!==(int)$a->current_analyst_id&&(int)($latest[$id]??0)===$sub)$out[$id]=true;}
  return $out;
 }
 public static function substitutionMark(int $assignment):int {return Schema::hasTable('ppb_substitutions')?(int)DB::table('ppb_substitutions')->where('assignment_id',$assignment)->max('id'):0;}
 public static function references(iterable $ids):bool {return \App\Support\Ppb\RequestMemo::hasTable('ppb_attendance_waivers')&&DB::table('ppb_attendance_waivers')->whereIn('submission_id',collect($ids)->all())->exists();}
}
