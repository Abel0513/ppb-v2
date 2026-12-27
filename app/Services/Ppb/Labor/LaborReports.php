<?php
namespace App\Services\Ppb\Labor;

use App\Models\PpbAnalyst;
use App\Services\Ppb\Line\LineMessaging;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{DB,Storage};
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LaborReports
{
    public const LINK_DAYS = 7;
    public function __construct(private LaborPdf $pdf, private LaborSignature $signature) {}
    public function disk() { return Storage::disk('labor_private'); }
    private function put(string $path, string $bytes): void
    {
        if (!$this->disk()->put($path,$bytes,['visibility'=>'private'])) throw new \RuntimeException('LABOR_STORAGE_FAILED');
    }
    public function create(int $analyst, int $owner): int
    {
        return $this->createWithDefaults($analyst,$owner)['id'];
    }
    public function createWithDefaults(int $analyst,int $owner,?string $month=null,int $amount=0): array
    {
        $month ??= app(SalaryRewardData::class)->previousMonth();
        $settlement=app(LaborSettlement::class)->build($month,$amount);
        $this->pdf->template(); // Verify the packaged source without rewriting existing report files.
        $createdPath=null;
        try { return DB::transaction(function () use ($analyst,$owner,$month,$settlement,&$createdPath) {
            $a=PpbAnalyst::whereKey($analyst)->lockForUpdate()->first();
            abort_unless($a && $a->status==='active',422,'請選擇啟用中的分析師。');
            // One row per analyst and salary month. Only currently unsigned documents may be refreshed.
            $rows=DB::table('ppb_labor_reports')->where('analyst_id',$analyst)->where('salary_month',$month)->orderBy('id')->lockForUpdate()->limit(2)->get();
            abort_if($rows->count()>1,409,'此分析師同月已有多筆簽署紀錄，請核對後再產生。');
            $old=$rows->first();
            if ($old && $old->signed_at) return ['id'=>(int)$old->id,'created'=>false,'updated'=>false,'link_invalidated'=>false,'missing'=>[]];
            if ($old) {
                // A send has an external phase after its claim. Do not race its finalizer.
                abort_if($old->send_request_id || $old->send_started_at,409,'簽名連結正在發送或結果尚未確認，請確認發送狀態後再更新。');
                if (!hash_equals($old->template_sha256,hash('sha256',$this->disk()->get($old->blank_path)))) throw new \RuntimeException('LABOR_TEMPLATE_INVALID');
            }
            $snapshot=app(LaborReportDefaults::class)->capture($analyst);
            $snapshot['settlement']=$settlement;
            $bytes=$this->pdf->withDefaults($snapshot); $sha=hash('sha256',$bytes);
            $path=$createdPath='reports/'.Str::uuid().'.pdf';
            $this->put($path,$bytes);
            if ($old) {
                DB::table('ppb_labor_reports')->where('id',$old->id)->update([
                    'blank_path'=>$path,'template_sha256'=>$sha,'revision'=>$old->revision+1,
                    'settlement_json'=>json_encode($settlement,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),
                    'token_hash'=>null,'expires_at'=>null,'sent_at'=>null,'updated_at'=>now(),
                ]);
                // Keep created_at and all retained signed PDF/PNG paths and hashes intact.
                return ['id'=>(int)$old->id,'created'=>false,'updated'=>true,
                    'link_invalidated'=>is_string($old->token_hash)&&$old->token_hash!=='','missing'=>$snapshot['missing']];
            }
            $id=DB::table('ppb_labor_reports')->insertGetId(['analyst_id'=>$analyst,'salary_month'=>$month,'settlement_json'=>json_encode($settlement,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),'created_by_account_id'=>$owner,
                'blank_path'=>$path,'template_sha256'=>$sha,'revision'=>1,'created_at'=>\Carbon\CarbonImmutable::now('Asia/Taipei')->subMonthNoOverflow()->utc(),'updated_at'=>now()]);
            return ['id'=>(int)$id,'created'=>true,'updated'=>false,'link_invalidated'=>false,'missing'=>$snapshot['missing']];
        },1); } catch (\Throwable $e) {
            if ($createdPath) {
                try { if (!DB::table('ppb_labor_reports')->where('blank_path',$createdPath)->exists()) $this->disk()->delete($createdPath); }
                catch (\Throwable) { /* Keep uncertain output private for reconciliation. */ }
            }
            throw $e;
        }
    }
    public function generationMessage(array $result): string
    {
        $message=$result['created']?'勞報單已產生。':($result['updated']?'已依最新勞報資料更新這張勞報單。':'此筆勞報已簽署，沒有更新。');
        if($result['updated'] && $result['link_invalidated']) $message.="\n舊簽名連結已失效，請重新發送簽名連結。";
        if($result['created'] || $result['updated']) {
            if($result['missing']) $message.="\n缺少資料：".implode('、',$result['missing']).'。';
            elseif($result['created']) $message.='已導入勞報資料。';
        }
        return $message;
    }
    public function send(int $id, int $revision): bool
    {
        $row=DB::table('ppb_labor_reports')->where('id',$id)->first(); abort_unless($row,404);
        $user=app(LaborRecipient::class)->forAnalyst((int)$row->analyst_id);
        $base=parse_url((string)config('app.url'));
        abort_unless(is_array($base) && ($base['scheme']??'')==='https' && !empty($base['host'])
            && !isset($base['user']) && !isset($base['pass']) && !isset($base['query']) && !isset($base['fragment']),422,'簽名網址必須使用自有 HTTPS 網域。');
        $token=bin2hex(random_bytes(32)); $request=(string)Str::uuid();
        DB::transaction(function () use ($id,$revision,$token,$request,$row) {
            // Resend always rotates the clicked row, never creates/reuses another row.
            // Keep the analyst-first lock order shared with create().
            DB::table('ppb_analysts')->where('id',$row->analyst_id)->lockForUpdate()->first();
            $r=DB::table('ppb_labor_reports')->where('id',$id)->lockForUpdate()->first(); abort_unless($r,404);
            abort_unless((int)$r->revision===$revision,409,'簽名狀態已變更，請重新整理。');
            abort_if($r->send_started_at && CarbonImmutable::parse($r->send_started_at)->gt(now()->subMinutes(2)),409,'正在發送，請稍候再查詢。');
            DB::table('ppb_labor_reports')->where('id',$id)->update(['token_hash'=>hash('sha256',$token),
                'expires_at'=>now()->addDays(self::LINK_DAYS),'sent_at'=>null,'send_request_id'=>$request,
                'send_started_at'=>now(),'revision'=>$revision+1,'updated_at'=>now()]);
        },3);
        // Fragment is never sent in HTTP URLs/access logs. Exchange via a CSRF-protected POST.
        $url=rtrim((string)config('app.url'),'/').'/labor-sign#'.$token;
        $ok=false;
        try { $ok=app(LineMessaging::class)->pushPrivateLink($user,"請使用手機完成勞報簽名。連結七天內有效，簽名完成後即失效。\n".$url); }
        finally {
            DB::table('ppb_labor_reports')->where('id',$id)->where('send_request_id',$request)->update([
                'sent_at'=>$ok?now():null,'token_hash'=>$ok?hash('sha256',$token):null,'expires_at'=>$ok?now()->addDays(self::LINK_DAYS):null,
                'send_request_id'=>null,'send_started_at'=>null,'updated_at'=>now(),
                // Only confirmed delivery reopens signing; retain the previous private PDF/PNG.
                ...($ok?['signed_at'=>null]:[])]);
        }
        return $ok;
    }
    public function open(string $token): array
    {
        abort_unless(preg_match('/^[a-f0-9]{64}$/D',$token),404,'簽名連結無效。');
        $hash=hash('sha256',$token); $r=DB::table('ppb_labor_reports')->where('token_hash',$hash)->first();
        $this->available($r);
        return ['id'=>(int)$r->id,'hash'=>$hash];
    }
    private function available(?object $r): void
    {
        abort_unless($r && $r->sent_at && !$r->send_request_id,404,'簽名連結無效。');
        abort_if($r->signed_at || !$r->expires_at || CarbonImmutable::parse($r->expires_at)->lte(now()),410,'簽名連結已使用或過期，請聯繫管理員。');
    }
    public function authorized(array $grant, bool $lock=false): object
    {
        $r=DB::table('ppb_labor_reports')->where('id',$grant['id']??0)->when($lock,fn($q)=>$q->lockForUpdate())->first();
        abort_unless($r && is_string($grant['hash']??null) && is_string($r->token_hash) && hash_equals($r->token_hash,$grant['hash']),404,'簽名連結無效。');
        $this->available($r); return $r;
    }
    public function sign(array $grant, array $strokes): void
    {
        $png=$this->signature->png($strokes); $paths=[];
        try {
            DB::transaction(function () use ($grant,$png,&$paths) {
                $r=$this->authorized($grant,true); $disk=$this->disk();
                abort_unless(hash_equals($r->template_sha256,hash('sha256',$disk->get($r->blank_path))),503,'範本無法核對，請稍後再試。');
                $base='signed/'.Str::uuid(); $paths=[$base.'.png',$base.'.pdf'];
                $this->put($paths[0],$png);
                $bytes=$this->pdf->sign($disk->path($r->blank_path),$disk->path($paths[0]));
                $this->put($paths[1],$bytes);
                DB::table('ppb_labor_reports')->where('id',$r->id)->update(['signature_path'=>$paths[0],'signed_path'=>$paths[1],
                    'signature_sha256'=>hash('sha256',$png),'signed_sha256'=>hash('sha256',$bytes),'signed_at'=>now(),'revision'=>$r->revision+1,'updated_at'=>now()]);
            },1);
        } catch (\Throwable $e) {
            // If commit acknowledgement is lost, retain private files rather than delete a possibly signed document.
            $clean = false;
            if ($paths) {
                try { $clean = !DB::table('ppb_labor_reports')->where('signed_path',$paths[1])->exists(); }
                catch (\Throwable) { /* Reconcile private orphan files; never expose or destroy uncertain output. */ }
            }
            if ($clean) foreach ($paths as $path) { try { $this->disk()->delete($path); } catch (\Throwable) {} }
            throw $e;
        }
    }
}
