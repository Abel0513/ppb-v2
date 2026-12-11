<?php
namespace App\Http\Controllers\Ppb;
use Illuminate\Http\Request;
use App\Services\Ppb\PublicPages\{AnalystResults,AnalystRotation};
class PublicAnalystController
{
    public function ranking(Request $request,AnalystResults $service)
    {
        $data=$request->validate(['month'=>['nullable','date_format:Y-m']]);
        try{$page=$service->page($data['month']??null);}catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){throw $e;}catch(\RuntimeException $e){abort(503,'分析師資料暫時無法讀取');}
        return response()->view('ppb.public.ranking',$page)->header('Cache-Control','private, no-store');
    }
    public function rotation(Request $request,AnalystRotation $service)
    {
        $data=$request->validate(['r'=>['sometimes','integer','min:1','max:100'],'p'=>['sometimes','integer','min:1','max:1000000'],
            'match_no'=>['nullable','regex:/^[GE][0-9]+$/D'],'match_date'=>['nullable','date_format:Y-m-d']]);
        return response()->view('ppb.public.rotation',$service->page($data))->header('Cache-Control','private, no-store');
    }
}
