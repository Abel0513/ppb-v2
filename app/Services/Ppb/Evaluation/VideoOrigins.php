<?php
namespace App\Services\Ppb\Evaluation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
/** Owner 3b answers §4-4: read-only provenance; no new cutover flag/tombstone. */
final class VideoOrigins {
 public static function snapshotKeys():array {
  $weeks=['第一周'=>1,'第二周'=>2,'第三周'=>3,'第四周'=>4,'第五周'=>5];$keys=[];
  $path=database_path('data/legacy-import-20261126/videos.json');if(!is_file($path))return [];
  foreach(json_decode(file_get_contents($path),true,512,JSON_THROW_ON_ERROR) as $v){
   $keys[CarbonImmutable::parse($v['date'],'Asia/Taipei')->utc()->toDateTimeString().':'.$weeks[$v['week_label']]]=true;
  }return $keys;
 }
 public static function legacy(object $row):bool {
  if(isset(self::snapshotKeys()[$row->scheduled_at.':'.$row->week_no]))return true;
  foreach(DB::table('ppb_schedule_events')->where('game_id',0)->where('event','snapshot.video_link')->get(['detail_json']) as $e){
   $d=json_decode($e->detail_json,true);if((int)($d['target_id']??0)===(int)$row->id)return true;
  }return false;
 }
}
