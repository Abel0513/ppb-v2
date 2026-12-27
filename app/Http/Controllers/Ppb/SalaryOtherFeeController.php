<?php
namespace App\Http\Controllers\Ppb;

use App\Services\Ppb\Evaluation\EvaluationSubjects;
use App\Services\Ppb\SalaryOtherFees;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class SalaryOtherFeeController
{
    public function index(Request $request,string $type,int $id,EvaluationSubjects $subjects,SalaryOtherFees $fees)
    {
        [$analyst,$month]=$this->scope($request,$type,$id,$subjects,$fees);
        return $this->response($analyst,$month,$fees);
    }
    public function store(Request $request,string $type,int $id,EvaluationSubjects $subjects,SalaryOtherFees $fees)
    {
        [$analyst,$month]=$this->scope($request,$type,$id,$subjects,$fees);$v=$this->values($request);
        DB::table('ppb_salary_other_fees')->insert($v+['analyst_id'=>$analyst,'salary_month'=>$month,'revision'=>1,
            'created_by_account_id'=>$request->user('ppb')->id,'updated_by_account_id'=>$request->user('ppb')->id,'created_at'=>now(),'updated_at'=>now()]);
        return $this->response($analyst,$month,$fees);
    }
    public function update(Request $request,string $type,int $id,int $fee,EvaluationSubjects $subjects,SalaryOtherFees $fees)
    {
        return $this->change($request,$type,$id,$fee,$subjects,$fees,false);
    }
    public function destroy(Request $request,string $type,int $id,int $fee,EvaluationSubjects $subjects,SalaryOtherFees $fees)
    {
        return $this->change($request,$type,$id,$fee,$subjects,$fees,true);
    }
    private function change(Request $request,string $type,int $id,int $fee,EvaluationSubjects $subjects,SalaryOtherFees $fees,bool $delete)
    {
        [$analyst,$month]=$this->scope($request,$type,$id,$subjects,$fees);
        $revision=$request->validate(['revision'=>['required','integer','min:1']])['revision'];
        $values=$delete?[]:$this->values($request);
        DB::transaction(function()use($request,$analyst,$month,$fee,$revision,$values,$delete){
            $q=DB::table('ppb_salary_other_fees')->where('id',$fee)->where('analyst_id',$analyst)->where('salary_month',$month);
            $row=(clone $q)->lockForUpdate()->first();abort_unless($row,404);
            abort_unless((int)$row->revision===(int)$revision,409,'此項目已被修改，請重新開啟明細。');
            if($delete)$q->delete();else $q->update($values+['revision'=>$row->revision+1,'updated_by_account_id'=>$request->user('ppb')->id,'updated_at'=>now()]);
        });
        return $this->response($analyst,$month,$fees);
    }
    private function scope(Request $request,string $type,int $id,EvaluationSubjects $subjects,SalaryOtherFees $fees): array
    {
        $month=$request->validate(['month'=>['required','string','regex:/^20[0-9]{2}-(0[1-9]|1[0-2])$/D']])['month'];
        $subject=$subjects->get($type,$id);abort_unless($subject['native_id']??null,422,'分析師尚未對應 V2 資料。');
        abort_unless($fees->ready(),503,'其他費用資料表尚未建立，請依 migration 閘門處理。');
        return [(int)$subject['native_id'],$month];
    }
    private function values(Request $request): array
    {
        $v=$request->validate(['title'=>['required','string','max:150'],'amount'=>['required','integer','between:-999999999,999999999'],'include_in_labor'=>['sometimes','boolean']]);
        $v['title']=trim($v['title']);abort_if($v['title']==='',422,'請填寫項目名稱。');
        return ['title'=>$v['title'],'amount'=>(int)$v['amount'],'include_in_labor'=>(bool)($v['include_in_labor']??true)];
    }
    private function response(int $analyst,string $month,SalaryOtherFees $fees)
    {
        $rows=$fees->rows($analyst,$month);
        return response()->json(['rows'=>$rows,'total'=>array_sum(array_column($rows,'amount'))],200,['Cache-Control'=>'private, no-store']);
    }
}
