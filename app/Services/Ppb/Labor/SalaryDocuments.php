<?php
namespace App\Services\Ppb\Labor;
use App\Models\PpbAnalyst;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{DB,Storage};
use Illuminate\Support\Str;

class SalaryDocuments
{
    public function disk() { return Storage::disk('labor_private'); }
    public function create(int $analyst,int $owner,?string $month=null): ?int
    {
        return $this->generate($analyst,$owner,$month)['id'] ?? null;
    }
    public function generate(int $analyst,int $owner,?string $month=null,bool $refreshUnsigned=false): ?array
    {
        abort_if($analyst === PpbAnalyst::AUTO_WRITER_ID, 422, '自動上稿帳號僅統計節省費用，不產生或發送單據。');
        $month ??= app(SalaryRewardData::class)->previousMonth();
        $existing=$this->forMonth($analyst,$month);
        $report=$refreshUnsigned?$this->reportForMonth($analyst,$month):null;
        $salaryVersion=$existing?[(int)$existing->id,(int)$existing->revision]:null;
        $reportVersion=$report?[(int)$report->id,(int)$report->revision]:null;
        // Signed historical pairs are immutable, even when their original total was zero.
        if ($report?->signed_at && $existing) {
            return ['id'=>$existing->id, 'report'=>['id'=>$report->id, 'created'=>false, 'updated'=>false, 'missing'=>[]]];
        }
        $preserved=$this->shouldPreserve($existing,$report,$refreshUnsigned);
        if($refreshUnsigned&&!$preserved)$this->assertNotSending($existing,$report);
        // Build/render outside the transaction; the final check below wins over this preflight.
        $snapshot=$preserved?json_decode($existing->snapshot_json,true,512,JSON_THROW_ON_ERROR):app(SalaryRewardData::class)->build($analyst,$month);
        abort_unless($snapshot['month']===$month,503,'報酬單資料月份無法核對。');
        $template=app(SalaryRewardTemplate::class);
        if ($template->grandTotal($snapshot['data']) <= 0) {
            return null;
        }
        if (!$preserved && PayrollMonths::ready()) {
            $snapshot['data']['carry']=PayrollMonths::period('analyst',$analyst,$month,$template->laborTotal($snapshot['data']));
        }
        $sameSalary=$existing && !$preserved && $template->render(json_decode($existing->snapshot_json,true,512,JSON_THROW_ON_ERROR)['data'])===$template->render($snapshot['data']);
        // Bind reused PDF bytes to this preflight snapshot, not a later writer's document.
        $pdf=$preserved?null:($sameSalary?file_get_contents($this->file($existing)):app(SalaryRewardPdf::class)->render($snapshot['data']));
        $path='salary/'.Str::uuid().'.pdf'; $stored=false;
        $name=app(SalaryRewardTemplate::class)->safeFileName($snapshot['data']['analyst_name']);
        try { return DB::transaction(function()use($analyst,$owner,$month,$snapshot,$pdf,$path,$name,$refreshUnsigned,$salaryVersion,$reportVersion,&$stored){
            // A stable parent lock also serializes first creation when no document row exists.
            abort_unless(DB::table('ppb_analysts')->where('id',$analyst)->lockForUpdate()->first(),404);
            $existing=$this->forMonth($analyst,$month,true);
            $report=$refreshUnsigned?$this->reportForMonth($analyst,$month,true):null;
            if ($this->shouldPreserve($existing,$report,$refreshUnsigned)) {
                $current=json_decode($existing->snapshot_json,true,512,JSON_THROW_ON_ERROR);
                return $this->withReport((int)$existing->id,$analyst,$owner,$month,$current);
            }
            if($refreshUnsigned){
                $this->assertNotSending($existing,$report);
                abort_unless(($existing?[(int)$existing->id,(int)$existing->revision]:null)===$salaryVersion
                    &&($report?[(int)$report->id,(int)$report->revision]:null)===$reportVersion,409,'文件狀態已變更，請重新整理後再產生。');
            }
            // Compare/update the pending labor document under the same parent lock first.
            // Its semantic result controls revocation, independently of salary-only fee changes.
            $result=$this->withReport($existing?(int)$existing->id:0,$analyst,$owner,$month,$snapshot);
            $laborUnchanged=$result['report']['unchanged']??false;
            if($existing && $laborUnchanged) {
                $oldSnapshot=json_decode($existing->snapshot_json,true,512,JSON_THROW_ON_ERROR);
                $template=app(SalaryRewardTemplate::class);
                // Deterministic printed HTML, not PDF bytes or source row IDs/revisions/timestamps.
                if($template->render($oldSnapshot['data'])===$template->render($snapshot['data']))return $result;
            }
            abort_unless(is_string($pdf),409,'報酬單狀態已變更，請重新整理後再產生。');
            $stored=true;
            abort_unless($this->disk()->put($path,$pdf,['visibility'=>'private']),503,'報酬單無法儲存。');
            $values=['pdf_path'=>$path,'pdf_sha256'=>hash('sha256',$pdf),
                'filename'=>$name.'-'.$snapshot['data']['salary_month'].'-勞務報酬.pdf',
                'snapshot_json'=>json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),
                'revision'=>$existing?(int)$existing->revision+1:1,'updated_at'=>now()];
            if($refreshUnsigned && !$laborUnchanged)$values+=['send_status'=>'not_sent','sent_at'=>null,'token_hash'=>null,'expires_at'=>null,'send_request_id'=>null,'send_started_at'=>null];
            if ($existing) {
                DB::table('ppb_salary_documents')->where('id',$existing->id)->update($values);
                return $result;
            }
            $id=DB::table('ppb_salary_documents')->insertGetId($values+['analyst_id'=>$analyst,'salary_month'=>$month,
                'created_by_account_id'=>$owner,'send_status'=>'not_sent','created_at'=>now()]);
            $result['id']=(int)$id;return $result;
        },3);
        } catch(\Throwable $e) {
            // Keep the file if commit acknowledgement is uncertain; never delete a recorded PDF.
            if ($stored) {
                try { if(!DB::table('ppb_salary_documents')->where('pdf_path',$path)->exists())$this->disk()->delete($path); }
                catch(\Throwable) { /* Private orphan can be reconciled after storage/DB recovery. */ }
            }
            throw $e;
        }
    }
    private function withReport(int $id,int $analyst,int $owner,string $month,array $snapshot): array
    {
        abort_unless(($snapshot['month']??null)===$month,503,'報酬單資料月份無法核對。');
        $amount=app(SalaryRewardTemplate::class)->laborTotal($snapshot['data']);
        $period=$snapshot['data']['carry']??null;
        if ($period) {
            abort_unless(PayrollMonths::period('analyst',$analyst,$month,$amount)==$period,409,'前期累計已變更，請重新產生。');
            PayrollMonths::record('analyst',$analyst,$period);
            $amount=$period['accrued'];
            if ($amount<PayrollMonths::LIMIT) {
                $old=$this->reportForMonth($analyst,$month,true);
                if ($old) {
                    abort_if($old->signed_at || $old->send_request_id,409,'已有簽名或發送中的勞報單，請先核對。');
                    DB::table('ppb_labor_reports')->where('id',$old->id)->update(['token_hash'=>null,'expires_at'=>null]);
                }
                return ['id'=>$id,'report'=>['id'=>null,'created'=>false,'updated'=>false,'unchanged'=>true,'carry'=>$period,'missing'=>[]]];
            }
        }
        $report=app(LaborReports::class)->createWithDefaults($analyst,$owner,$month,$amount);
        return ['id'=>$id,'report'=>$report];
    }
    private function forMonth(int $analyst,string $month,bool $lock=false): ?object
    {
        $rows=DB::table('ppb_salary_documents')->where('analyst_id',$analyst)->where('salary_month',$month)
            ->orderBy('id')->when($lock,fn($q)=>$q->lockForUpdate())->limit(2)->get();
        abort_if($rows->count()>1,409,'同月份報酬單已有多筆紀錄，請核對後再產生。');
        return $rows->first();
    }
    private function reportForMonth(int $analyst,string $month,bool $lock=false): ?object
    {
        $rows=DB::table('ppb_labor_reports')->where('analyst_id',$analyst)->where('salary_month',$month)->orderBy('id')
            ->when($lock,fn($q)=>$q->lockForUpdate())->limit(2)->get();
        abort_if($rows->count()>1,409,'同月份勞報單已有多筆紀錄，請核對後再產生。');return $rows->first();
    }
    private function shouldPreserve(?object $salary,?object $report,bool $refreshUnsigned): bool
    {
        return $salary && ($refreshUnsigned?(bool)$report?->signed_at:!$this->refreshable($salary));
    }
    private function assertNotSending(?object $salary,?object $report): void
    {
        foreach([$salary,$report] as $row)if($row)abort_if($row->send_request_id||$row->send_started_at,409,'文件正在發送或結果尚未確認，請確認後再產生。');
        abort_if($salary&&$salary->send_status==='processing',409,'報酬單正在發送，請稍候再產生。');
    }
    private function refreshable(object $row): bool
    {
        // Automatic creation/repair keeps issued snapshots. Explicit owner regeneration is handled above.
        return $row->send_status==='not_sent' && !$row->sent_at && !$row->token_hash && !$row->expires_at
            && !$row->send_request_id && !$row->send_started_at;
    }
    public function row(int $id): object
    {
        $row=DB::table('ppb_salary_documents')->where('id',$id)->first(); abort_unless($row,404); return $row;
    }
    public function file(object $row): string
    {
        try { abort_unless(hash_equals($row->pdf_sha256,hash('sha256',$this->disk()->get($row->pdf_path))),503); }
        catch(\Throwable){abort(503,'報酬單暫時無法核對。');}
        return $this->disk()->path($row->pdf_path);
    }
    public function send(int $id,int $revision): bool
    {
        return app(LaborCardDelivery::class)->salary($id,$revision);
    }
    public function open(string $token): array
    {
        abort_unless(preg_match('/^[a-f0-9]{64}$/D',$token),404);
        $hash=hash('sha256',$token); $r=DB::table('ppb_salary_documents')->where('token_hash',$hash)->first();
        $this->available($r); return ['id'=>(int)$r->id,'hash'=>$hash];
    }
    private function available(?object $r): void
    {
        abort_unless($r&&$r->sent_at&&$r->send_status==='sent'&&!$r->send_request_id,404,'文件連結無效。');
        abort_if(!$r->expires_at||CarbonImmutable::parse($r->expires_at)->lte(now()),410,'文件連結已過期。');
    }
    public function authorized(array $grant): object
    {
        $r=DB::table('ppb_salary_documents')->where('id',$grant['id']??0)->first();
        abort_unless($r&&is_string($r->token_hash)&&is_string($grant['hash']??null)&&hash_equals($r->token_hash,$grant['hash']),404);
        $this->available($r); return $r;
    }
}
