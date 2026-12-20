<?php
namespace App\Http\Controllers\Ppb;
use Illuminate\Http\Request;
use App\Services\Ppb\PublicPages\{AnalystResults,AnalystRotation};
class PublicAnalystController
{
    public function directory()
    {
        $names = \Illuminate\Support\Facades\DB::table('ppb_analysts')
            ->whereIn('user_type', [0, 1])->where('status', 'active')
            ->orderBy('sort_id')->orderBy('id')->get(['name', 'display_name'])
            ->map(fn ($analyst) => $analyst->display_name ?: $analyst->name);

        return view('ppb.public.analysts', compact('names'));
    }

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
        // shiftPublic:1000-1024: preserve raw search strings (including leading spaces), not TrimStrings output.
        parse_str((string)$request->server('QUERY_STRING',''),$raw);
        $notFound=fn()=>response(file_get_contents(resource_path('views/ppb/public/rotation-old-404.html')),404,['Content-Type'=>'text/html','Cache-Control'=>'private, no-store']);
        foreach(['p','r','match_no','match_date'] as $key)if(isset($raw[$key])&&!is_scalar($raw[$key]))return $notFound();
        // CTRL:1000-1001,1078-1117; owner-confirmed negative LIMIT probes, no artificial upper bound.
        $page=(int)($raw['p']??1);$size=(int)($raw['r']??10);
        if($page!==1&&($size<0||($page-2)*$size<0))return $notFound();
        // Keep the original r string in links (abc, 1.5); only the query size is cast to int.
        $data=['p'=>$page,'r'=>$raw['r']??10,'match_no'=>(string)($raw['match_no']??''),'match_date'=>(string)($raw['match_date']??'')];
        return response()->view('ppb.public.rotation',$service->page($data))->header('Cache-Control','private, no-store');
    }
}
