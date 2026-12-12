<?php
namespace App\Http\Controllers\Ppb;

use App\Services\Ppb\Evaluation\{EvaluationSubjects,EvaluationService,EvaluationWriter,LegacyReader,LegacyScheduleCalculator,EvaluationRatingLookup};
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/** ADM:2158–2261,2847–2998. JSON compatibility only; all writes use the existing V2 writer. */
final class EvaluationLegacyController
{
    public function __construct(private EvaluationSubjects $subjects,private EvaluationService $service,private EvaluationWriter $writer,private EvaluationRatingLookup $lookup){}
    private function json(array $data,int $status=200){return response()->json($data,$status,['Cache-Control'=>'private, no-store']);}
    private function month(Request $request):string
    {
        $month=$request->input('month',$request->input('eval_month',now('Asia/Taipei')->format('Y-m')));
        validator(['month'=>$month],['month'=>'required|date_format:Y-m|after_or_equal:1000-01|before_or_equal:2999-12'])->validate();
        return $month;
    }
    private function report(Request $request,string $type,int $id):array
    {
        $month=$this->month($request);
        return $this->service->load($this->subjects->get($type,$id),$month);
    }
    public function months(Request $request,string $type,int $id)
    {
        try{return $this->monthsData($request,$type,$id);}catch(\Throwable $e){return $this->json(['code'=>0,'msg'=>'讀取失敗','data'=>[]]);}
    }
    private function monthsData(Request $request,string $type,int $id)
    {
        $subject=$this->subjects->get($type,$id);$months=$type==='legacy'?app(LegacyReader::class)->availableMonths($id):[];
        $clock=CarbonImmutable::now('Asia/Taipei');$now=$clock->startOfMonth();$start=$clock->subMonthsWithOverflow(6)->startOfMonth();
        // Preserve the same overflow-derived window; only read authored timestamps.
        $months=array_merge($months,$this->lookup->nativeMonths($subject,$start,$now->addMonth()));
        $months=array_unique($months);rsort($months);$months=array_slice($months,0,6);
        return $this->json(['code'=>$months?1:0,'msg'=>$months?'成功':'無可用月份','data'=>array_map(fn($m)=>['value'=>$m,'label'=>CarbonImmutable::parse($m.'-01')->format('Y/n').'月'],$months)]);
    }
    private function pick(array $report,mixed $key):?array
    {
        if(!is_string($key)||!preg_match('/^(legacy|v2):[1-9][0-9]*$/D',$key))return null;
        return collect($report['current']['selected']['records'])->first(fn($p)=>$p['_source_type'].':'.$p['_source_id']===$key);
    }
    public function rating(Request $request,string $type,int $id)
    {
        try{return $this->ratingData($request,$type,$id);}catch(\Throwable $e){return $this->json(['code'=>0,'msg'=>'讀取失敗']);}
    }
    private function ratingData(Request $request,string $type,int $id)
    {
        if(!$request->query('pick_id'))return $this->json(['code'=>0,'msg'=>'缺少 pick_id']);
        $month=$this->month($request);$subject=$this->subjects->get($type,$id);
        $pick=$this->lookup->find($subject,$month,$request->query('pick_id'));
        if(!$pick)return $this->json(['code'=>0,'msg'=>'找不到該資料']);
        $data=array_intersect_key($pick,array_flip(LegacyScheduleCalculator::RATING_FIELDS));
        return $this->json(array_filter($data,fn($v)=>(float)$v!==0.0)?['code'=>1,'msg'=>'取得成功','data'=>$data]:['code'=>0,'msg'=>'尚無評鑑資料']);
    }
    public function saveRating(Request $request,string $type,int $id){return $this->save($request,$type,$id,'rate');}
    public function saveEvaluation(Request $request,string $type,int $id){return $this->save($request,$type,$id,'manual');}
    private function save(Request $request,string $type,int $id,string $operation)
    {
        if(!$request->user('ppb')->hasPpbPermission('evaluations.manage'))return $this->json(['code'=>0,'msg'=>'沒有評鑑儲存權限']);
        try{
            $report=$this->report($request,$type,$id);
            $base=$request->validate(['request_id'=>'required|uuid','revision'=>'required|integer|min:0','source_sha256'=>'required|regex:/^[a-f0-9]{64}$/D']);
            if($operation==='rate'){
                if(!$request->input('pick_id'))return $this->json(['code'=>0,'msg'=>'缺少 pick_id']);
                $pick=$this->pick($report,$request->input('pick_id'));if(!$pick)return $this->json(['code'=>0,'msg'=>'找不到該資料']);
                $rules=array_fill_keys(LegacyScheduleCalculator::RATING_FIELDS,'required|integer|between:-32768,32767');$rules['score_professional_bonus']='required|integer|between:-10,10';
                $payload=$request->validate($rules)+['source_type'=>$pick['_source_type'],'source_id'=>$pick['_source_id']];
            }else{
                // Owner U5: literal "null" from an absent W5 becomes 0, matching ADM:2937 floatval.
                if($request->input('score_interaction_w5')==='null')$request->merge(['score_interaction_w5'=>0]);
                $rules=[];foreach(range(1,5) as $w)$rules['score_interaction_w'.$w]='present|nullable|numeric|decimal:0,2|between:-999999.99,999999.99';
                $rules+=['score_interaction_feedback'=>'required|integer|between:-32768,32767','score_initiative'=>'required|integer|between:-2147483648,2147483647','score_extra_adjustment'=>'required|integer|between:-2147483648,2147483647'];$payload=$request->validate($rules);
            }
            $this->writer->save($report['subject'],$report['month'],$operation,$payload,$base['request_id'],(int)$base['revision'],$base['source_sha256'],(int)$request->user('ppb')->id);
            return $this->json(['code'=>1,'msg'=>$operation==='rate'?'儲存成功':'保存成功']);
        }catch(ValidationException $e){return $this->json(['code'=>0,'msg'=>'資料格式錯誤'],422);}
        catch(HttpExceptionInterface $e){if($e->getStatusCode()===409)return $this->json(['code'=>0,'msg'=>'資料已被更新，請重新整理後再試'],409);return $this->json(['code'=>0,'msg'=>'儲存失敗'],$e->getStatusCode());}
        catch(\Throwable $e){return $this->json(['code'=>0,'msg'=>'儲存失敗'],500);}
    }
}
