<?php
namespace App\Http\Controllers\Ppb;

use App\Services\Ppb\Evaluation\RatingMonthCompletion;
use App\Models\PpbAnalyst;
use App\Services\Ppb\Labor\{SalaryDocuments,SalaryRewardData,StaffCardDelivery,RatingIncomplete};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB,Schema};

class SalaryDocumentController
{
    private function ready(): void
    {
        abort_unless(Schema::hasTable('ppb_salary_documents') && Schema::hasColumn('ppb_labor_reports','salary_month'),503,'報酬單資料表尚未建立，請依既有 migration 閘門處理。');
    }
    public function create(Request $request,SalaryDocuments $documents)
    {
        $this->ready(); $input=$request->validate(['analyst_id'=>['required','integer','min:1']]);
        try { $result=$documents->generate((int)$input['analyst_id'],(int)$request->user('ppb')->id,refreshUnsigned:true); }
        catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){throw $e;}
        catch(\Throwable){abort(503,'報酬單無法產生，請確認薪資資料與 PDF 執行環境已就緒。');}
        return redirect()->route('ppb.labor.index')->with('status',"上個月勞務報酬單已產生。\n".app(\App\Services\Ppb\Labor\LaborReports::class)->generationMessage($result['report']));
    }
    public function createAll(Request $request,SalaryDocuments $documents)
    {
        $this->ready(); $request->validate(['confirmed'=>['required','accepted']]);
        $month=app(SalaryRewardData::class)->previousMonth(); $ok=$failed=0;$messages=[];
        foreach(PpbAnalyst::whereIn('user_type',[0,1])->orderBy('sort_id')->orderBy('id')->pluck('id') as $id) {
            try{
                $result=$documents->generate((int)$id,(int)$request->user('ppb')->id,$month,refreshUnsigned:true);$ok++;
                $messages[]=PpbAnalyst::findOrFail($id)->name.'：'.app(\App\Services\Ppb\Labor\LaborReports::class)->generationMessage($result['report']);
            }catch(\Throwable){$failed++;}
        }
        return redirect()->route('ppb.labor.index')->with('status',"批次產生完成：成功 {$ok}，失敗 {$failed}。未發送 LINE。\n".implode("\n",$messages));
    }
    public function send(Request $request,int $document,SalaryDocuments $documents)
    {
        $this->ready(); $input=$request->validate(['revision'=>['required','integer','min:1']]);
        try{$sent=$documents->send($document,(int)$input['revision']);}
        catch(\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e){throw $e;}
        catch(\Throwable){abort(503,'發送結果未確認，請重新整理查詢。');}
        return redirect()->route('ppb.labor.index')->with('status',$sent?'報酬單卡片已發送。':'未發送或發送未獲確認，請核對 LINE 設定及狀態。');
    }
    public function sendAll(Request $request,SalaryDocuments $documents)
    {
        $this->ready(); $request->validate(['confirmed'=>['required','accepted']]);
        $month=app(SalaryRewardData::class)->previousMonth(); $ok=$failed=0;
        $rated = RatingMonthCompletion::allowsSalary($month);
        if ($rated) {
            foreach(PpbAnalyst::whereIn('user_type',[0,1])->orderBy('sort_id')->orderBy('id')->pluck('id') as $id){
                try{
                    $r=DB::table('ppb_salary_documents')->where('analyst_id',$id)->where('salary_month',$month)->orderByDesc('id')->first();
                    if(!$r){$document=$documents->create((int)$id,(int)$request->user('ppb')->id,$month);$r=$documents->row($document);}
                    if($documents->send((int)$r->id,(int)$r->revision))$ok++;else $failed++;
                }catch(\Throwable){$failed++;}
            }
        }
        $unbound = 0;
        if (Schema::hasTable('ppb_staff_pay')) {
            $delivery = app(StaffCardDelivery::class);
            $staff = DB::table('ppb_staff_pay as pay')->join('ppb_staff as s', 's.id', '=', 'pay.staff_id')
                ->where('pay.salary_month', $month)->whereIn('s.category', ['admin', 'temporary'])
                ->distinct()->orderBy('s.id')->pluck('s.id');
            foreach ($staff as $id) {
                try {
                    $sent = $delivery->sendForBatch($id, $month, $request->user('ppb')->id, $request->getHost());
                    match ($sent) {
                        null => $unbound++,
                        true => $ok++,
                        false => $failed++,
                    };
                } catch (\Throwable) {
                    $failed++;
                }
            }
        }
        $notice = $rated ? '' : RatingIncomplete::MESSAGE."。\n";
        return redirect()->route('ppb.labor.index')->with('status',$notice."批次發送完成：成功 {$ok}，未確認／失敗 {$failed}，行政／臨時人員未綁定 LINE 略過 {$unbound} 人。請核對狀態，不會自動重送。");
    }
    public function preview(Request $request,int $document,SalaryDocuments $documents)
    {
        $this->ready(); $r=$documents->row($document);
        return response()->file($documents->file($r),['Content-Type'=>'application/pdf','Content-Disposition'=>'inline; filename="salary-document-'.$r->id.'.pdf"']);
    }
    public function download(Request $request,int $document,SalaryDocuments $documents)
    {
        $this->ready();$r=$documents->row($document);
        return response()->download($documents->file($r),$r->filename,['Content-Type'=>'application/pdf']);
    }
    public function show() { return view('ppb.labor.salary-link'); }
    public function open(Request $request,SalaryDocuments $documents)
    {
        $request->session()->forget('ppb_salary_grant');
        $input=$request->validate(['document_token'=>['required','string','regex:/^[a-f0-9]{64}$/D']]);
        $this->ready();$grant=$documents->open($input['document_token']);
        $request->session()->migrate(true);$request->session()->put('ppb_salary_grant',$grant);
        return response()->json(['ok'=>true]);
    }
    public function document(Request $request,SalaryDocuments $documents)
    {
        $this->ready();$r=$documents->authorized($request->session()->get('ppb_salary_grant',[]));
        return response()->file($documents->file($r),['Content-Type'=>'application/pdf','Content-Disposition'=>'inline; filename="salary-document.pdf"']);
    }
}
