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
        return response()->view('ppb.public.ranking',$page+['analystsUrl'=>route('ppb.public.ranking.rows')])->header('Cache-Control','private, no-store');
    }
    public function rankingMonths(AnalystResults $service)
    {
        try{$months=$service->page(null)['months'];}catch(\RuntimeException $e){return response()->json(['code'=>0,'msg'=>'讀取失敗','data'=>[]],503);}
        return response()->json(['code'=>1,'msg'=>'成功','data'=>$months->map(fn($m)=>['value'=>$m,'label'=>substr($m,0,4).'/'.(int)substr($m,5,2).'月'])->all()],200,['Cache-Control'=>'private, no-store']);
    }
    public function rankingRows(Request $request,AnalystResults $service)
    {
        $data=$request->validate(['month'=>['nullable','date_format:Y-m']]);
        try{$page=$service->page($data['month']??null);}catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){throw $e;}catch(\RuntimeException $e){return response()->json(['code'=>0,'msg'=>'讀取失敗','data'=>[]],503);}
        $rows=collect($page['analysts'])->sort(fn($a,$b)=>[$a['sort'],(int)$a['id']]<=>[$b['sort'],(int)$b['id']])->values()->map(function($row)use($request){
            $json=\App\Services\Ppb\PublicPages\RankingJson::row($row['id'],$row['name'],['month'=>$row['month'],'recent10'=>$row['recent'],'bonus'=>$row['bonus']]);
            if($request->user('ppb')?->hasPpbPermission('evaluations.view'))$json['stats_url']=route('ppb.evaluations.show',['type'=>$row['subject_type'],'id'=>$row['subject_id']]);
            return $json;
        })->all();
        return response()->json(['code'=>1,'msg'=>'獲取成功','data'=>$rows],200,['Cache-Control'=>'private, no-store']);
    }
    public function rotation(Request $request,AnalystRotation $service)
    {
        $data=$request->validate(['r'=>['sometimes','integer','min:1','max:100'],'p'=>['sometimes','integer','min:1','max:1000000'],
            'match_no'=>['nullable','regex:/^[GE][0-9]+$/D'],'match_date'=>['nullable','date_format:Y-m-d']]);
        return response()->view('ppb.public.rotation',$service->page($data))->header('Cache-Control','private, no-store');
    }
}
