<?php
namespace App\Http\Controllers\Ppb;

use App\Services\Ppb\Evaluation\{EvaluationSubjects,EvaluationService,LocalEvaluationData};
use App\Services\Ppb\RatingPayDetails;
use Illuminate\Http\Request;

final class RatingDetailController
{
    public function __invoke(Request $request,EvaluationSubjects $subjects,EvaluationService $service,LocalEvaluationData $data,RatingPayDetails $details)
    {
        $json=fn($body)=>response()->json($body,200,['Cache-Control'=>'private, no-store']);
        $identity=$request->query('analyst_id');
        if(!is_string($identity)||!preg_match('/^(legacy|v2):([1-9][0-9]*)$/D',$identity,$key)||(string)(int)$key[2]!==$key[2])return $json(['code'=>0,'msg'=>'缺少分析師 ID']);
        $month=$request->query('month');
        if(!is_string($month)||!preg_match('/^20[0-9]{2}-(0[1-9]|1[0-2])$/D',$month))return $json(['code'=>0,'msg'=>'月份格式錯誤']);
        try{$subject=$subjects->get($key[1],(int)$key[2]);}catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){return $json(['code'=>0,'msg'=>'找不到分析師']);}
        try{
            // Same original summary/cache path as the table. Never load other subjects' reports.
            $summary=app(LegacyAdminController::class)->summary($request,$key[1],(int)$key[2],$subjects,$data,$service);
            if($summary->getStatusCode()!==200)throw new \RuntimeException();
            $report=$subject['type']==='legacy'?$service->load($subject,$month,true):$service->loadLocal($subject,$month,null,true);
            if($summary->getData(true)['salary']!==$report['current']['salary'])throw new \RuntimeException('STALE_PAY_DETAILS');
            return $json($details->build($report,$request->route()->defaults['detail_kind'],$month,$subject['label']));
        }catch(\Throwable $e){return $json(['code'=>0,'msg'=>'讀取失敗']);}
    }
}
