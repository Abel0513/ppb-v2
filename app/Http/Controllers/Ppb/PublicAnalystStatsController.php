<?php
namespace App\Http\Controllers\Ppb;
use Illuminate\Http\Request;
use App\Services\Ppb\Evaluation\{PublicAnalystIdentity,EvaluationService,LegacyEvaluationPage,LegacyEvaluationLongRows};
/** ADM:3467-3612,2847-2887; public GET never ensures/writes evaluation rows. */
final class PublicAnalystStatsController {
 private function subject(Request $request,PublicAnalystIdentity $ids,string $key='id'):?array {
  $v=$request->query($key, $request->query($key==='id'?'analyst_id':'id'));
  $subject=is_string($v)&&ctype_digit($v)&&(int)$v>0?$ids->resolve((int)$v):null;
  $own=$request->attributes->get('stats_subject');
  if($own && $subject && ($subject['type']!==$own['type'] || $subject['id']!==$own['id']))return null;
  return $subject;
 }
 public function show(Request $request,PublicAnalystIdentity $ids,EvaluationService $service,LegacyEvaluationPage $page,LegacyEvaluationLongRows $longs){
  if(!$request->query('id') && !$request->query('analyst_id'))return response('缺少分析師ID',400,['Content-Type'=>'text/plain; charset=UTF-8']);
  $subject=$this->subject($request,$ids);if(!$subject)return response($ids->hasConflict()?'找不到分析師':'找不到該分析師',404,['Content-Type'=>'text/plain; charset=UTF-8']);
  $v=$request->validate(['month'=>'nullable|date_format:Y-m|after_or_equal:1000-01|before_or_equal:2999-12']);$report=$service->load($subject,$v['month']??now('Asia/Taipei')->format('Y-m'));
  $data=$page->data($report,$longs->read($report));$data['analyst']['id']=$ids->id($subject);
  return response()->view('ppb.line.stats-legacy',$data)->withHeaders(['Cache-Control'=>'private, no-store','X-Robots-Tag'=>'noindex']);
 }
 public function months(Request $request,PublicAnalystIdentity $ids,EvaluationLegacyController $controller){
  $subject=$this->subject($request,$ids,'analyst_id');if(!$subject)return response()->json(['code'=>0,'msg'=>'無可用月份','data'=>[]],200,['Cache-Control'=>'private, no-store']);
  return $controller->months($request,$subject['type'],$subject['id']);
 }
}
