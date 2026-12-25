<?php
namespace App\Services\Ppb\Labor;
use App\Services\Ppb\Line\LineMessaging;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{DB,Storage};
use Illuminate\Support\Str;

class SalaryDocuments
{
    public function disk() { return Storage::disk('labor_private'); }
    public function create(int $analyst,int $owner,?string $month=null): int
    {
        $snapshot=app(SalaryRewardData::class)->build($analyst,$month);
        $pdf=app(SalaryRewardPdf::class)->render($snapshot['data']);
        $path='salary/'.Str::uuid().'.pdf';
        abort_unless($this->disk()->put($path,$pdf,['visibility'=>'private']),503,'報酬單無法儲存。');
        $name=trim($snapshot['data']['analyst_name']);
        $name=preg_replace('/[\/\\\\:*?"<>|]+/u','-',$name);
        $name=preg_replace('/\s+/u','_',$name)?:'salary';
        // Each regeneration is immutable history. No existing signatures/PDFs are overwritten.
        try { return DB::table('ppb_salary_documents')->insertGetId(['analyst_id'=>$analyst,'salary_month'=>$snapshot['month'],
            'created_by_account_id'=>$owner,'pdf_path'=>$path,'pdf_sha256'=>hash('sha256',$pdf),
            'filename'=>$name.'-'.$snapshot['data']['salary_month'].'-勞務報酬.pdf',
            'snapshot_json'=>json_encode($snapshot,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),
            'revision'=>1,'send_status'=>'not_sent','created_at'=>now(),'updated_at'=>now()]);
        } catch(\Throwable $e) {
            // Keep the file if commit acknowledgement is uncertain; never delete a recorded PDF.
            try { if(!DB::table('ppb_salary_documents')->where('pdf_path',$path)->exists())$this->disk()->delete($path); }
            catch(\Throwable) { /* Private orphan can be reconciled after storage/DB recovery. */ }
            throw $e;
        }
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
        $row=$this->row($id);
        abort_unless($row->salary_month===app(SalaryRewardData::class)->previousMonth(),422,'只能發送上個月勞務報酬單，舊月份仍可預覽及下載。');
        $this->file($row);
        $user=app(LaborRecipient::class)->forAnalyst((int)$row->analyst_id);
        $base=parse_url((string)config('app.url'));
        abort_unless(is_array($base)&&($base['scheme']??'')==='https'&&!empty($base['host'])
            &&!isset($base['user'])&&!isset($base['pass'])&&!isset($base['query'])&&!isset($base['fragment']),422,'文件網址必須使用自有 HTTPS 網域。');
        $token=bin2hex(random_bytes(32)); $claim=(string)Str::uuid();
        $snapshot=json_decode($row->snapshot_json,true,512,JSON_THROW_ON_ERROR);
        $url=rtrim(config('app.url'),'/').'/labor-salary#'.$token;
        $notice=app(SalaryRewardData::class)->notice((int)$row->analyst_id,$row->salary_month);
        $message=app(SalaryRewardCard::class)->message($snapshot['data']['analyst_name'],$row->salary_month,$notice,$url);
        DB::transaction(function()use($id,$revision,$claim){
            $r=DB::table('ppb_salary_documents')->where('id',$id)->lockForUpdate()->first(); abort_unless($r,404);
            abort_unless((int)$r->revision===$revision,409,'報酬單狀態已變更，請重新整理。');
            abort_if($r->send_started_at&&CarbonImmutable::parse($r->send_started_at)->gt(now()->subMinutes(2)),409,'正在發送，請稍候再查詢。');
            DB::table('ppb_salary_documents')->where('id',$id)->update(['send_request_id'=>$claim,'send_started_at'=>now(),
                'send_status'=>'processing','token_hash'=>null,'expires_at'=>null,'sent_at'=>null,'revision'=>$revision+1,'updated_at'=>now()]);
        });
        $ok=false;
        try { $ok=app(LineMessaging::class)->pushPrivateFlex($user,$message); }
        finally { DB::table('ppb_salary_documents')->where('id',$id)->where('send_request_id',$claim)->update([
            'send_status'=>$ok?'sent':'unconfirmed','sent_at'=>$ok?now():null,'token_hash'=>$ok?hash('sha256',$token):null,
            'expires_at'=>$ok?now()->addDays(7):null,'send_request_id'=>null,'send_started_at'=>null,'updated_at'=>now()]); }
        return $ok;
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
