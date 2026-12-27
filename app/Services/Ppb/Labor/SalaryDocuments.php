<?php
namespace App\Services\Ppb\Labor;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{DB,Storage};
use Illuminate\Support\Str;

class SalaryDocuments
{
    public function disk() { return Storage::disk('labor_private'); }
    public function create(int $analyst,int $owner,?string $month=null): int
    {
        return $this->generate($analyst,$owner,$month)['id'];
    }
    public function generate(int $analyst,int $owner,?string $month=null): array
    {
        $month ??= app(SalaryRewardData::class)->previousMonth();
        $existing=$this->forMonth($analyst,$month);
        $preserved=$existing && !$this->refreshable($existing);
        // Build/render outside the transaction; the final check below wins over this preflight.
        $snapshot=$preserved?json_decode($existing->snapshot_json,true,512,JSON_THROW_ON_ERROR):app(SalaryRewardData::class)->build($analyst,$month);
        abort_unless($snapshot['month']===$month,503,'報酬單資料月份無法核對。');
        $pdf=$preserved?null:app(SalaryRewardPdf::class)->render($snapshot['data']);
        $path='salary/'.Str::uuid().'.pdf'; $stored=false;
        $name=app(SalaryRewardTemplate::class)->safeFileName($snapshot['data']['analyst_name']);
        try { return DB::transaction(function()use($analyst,$owner,$month,$snapshot,$pdf,$path,$name,&$stored){
            // A stable parent lock also serializes first creation when no document row exists.
            abort_unless(DB::table('ppb_analysts')->where('id',$analyst)->lockForUpdate()->first(),404);
            $existing=$this->forMonth($analyst,$month,true);
            if ($existing && !$this->refreshable($existing)) {
                $current=json_decode($existing->snapshot_json,true,512,JSON_THROW_ON_ERROR);
                return $this->withReport((int)$existing->id,$analyst,$owner,$month,$current);
            }
            abort_unless(is_string($pdf),409,'報酬單狀態已變更，請重新整理後再產生。');
            $stored=true;
            abort_unless($this->disk()->put($path,$pdf,['visibility'=>'private']),503,'報酬單無法儲存。');
            $values=['pdf_path'=>$path,'pdf_sha256'=>hash('sha256',$pdf),
                'filename'=>$name.'-'.$snapshot['data']['salary_month'].'-勞務報酬.pdf',
                'snapshot_json'=>json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),
                'revision'=>$existing?(int)$existing->revision+1:1,'updated_at'=>now()];
            if ($existing) {
                DB::table('ppb_salary_documents')->where('id',$existing->id)->update($values);
                return $this->withReport((int)$existing->id,$analyst,$owner,$month,$snapshot);
            }
            $id=DB::table('ppb_salary_documents')->insertGetId($values+['analyst_id'=>$analyst,'salary_month'=>$month,
                'created_by_account_id'=>$owner,'send_status'=>'not_sent','created_at'=>now()]);
            return $this->withReport((int)$id,$analyst,$owner,$month,$snapshot);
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
        $amount=app(SalaryRewardTemplate::class)->grandTotal($snapshot['data']);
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
    private function refreshable(object $row): bool
    {
        // Processing/unconfirmed delivery may have reached LINE: do not replace its document.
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
