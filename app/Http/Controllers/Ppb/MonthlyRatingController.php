<?php
namespace App\Http\Controllers\Ppb;
use Illuminate\Http\Request;
use App\Services\Ppb\Evaluation\MonthlyRatingRebuild;
final class MonthlyRatingController {
 public function __invoke(Request $request,MonthlyRatingRebuild $rebuild){
  $month=$request->input('month',now('Asia/Taipei')->format('Y-m'));
  if(!is_string($month)||!preg_match('/^\d{4}-(?:0[1-9]|1[0-2])$/D',$month))return response()->json(['code'=>0,'msg'=>'月份格式錯誤，格式必須是 YYYY-MM']);
  return response()->json(['code'=>1,'msg'=>'重新計算評級完成','data'=>$rebuild->run($month,(int)$request->user('ppb')->id)],200,['Cache-Control'=>'private, no-store']);
 }
}
