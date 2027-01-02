<?php
namespace App\Services\Ppb\Labor;

use App\Models\PpbAnalyst;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{DB,Storage};
use Illuminate\Support\Str;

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
        abort_if($analyst === PpbAnalyst::AUTO_WRITER_ID, 422, '自動上稿帳號僅統計節省費用，不產生或發送單據。');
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
            $content=app(LaborContent::class);
            $previous=$old?json_decode($old->settlement_json??'null',true,512,JSON_THROW_ON_ERROR):null;
            $sealed=$previous['content_snapshot_encrypted']??null;
            // Old PDFs have no reliable semantic extraction contract (including images/checkmarks).
            // Missing snapshots regenerate once; never infer their old contents from today's master.
            if(is_string($sealed) && $content->matches($sealed,$snapshot)) {
                return ['id'=>(int)$old->id,'created'=>false,'updated'=>false,'unchanged'=>true,
                    'link_invalidated'=>false,'missing'=>$snapshot['missing']];
            }
            $settlement['content_snapshot_encrypted']=$content->seal($snapshot);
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
        if (isset($result['carry'])) return PayrollMonths::label($result['carry']);
        $message=$result['created']?'勞報單已產生。':($result['updated']?'已依最新勞報資料更新這張勞報單。':(($result['unchanged']??false)?'勞報內容相同，文件與簽名連結維持不變，不需重新發送。':'此筆勞報已簽署，沒有更新。'));
        if($result['updated'] && $result['link_invalidated']) $message.="\n舊簽名連結已失效，請重新發送簽名連結。";
        if($result['created'] || $result['updated']) {
            if($result['missing']) $message.="\n缺少資料：".implode('、',$result['missing']).'。';
            elseif($result['created']) $message.='已導入勞報資料。';
        }
        return $message;
    }
    public function send(int $id, int $revision): bool
    {
        return app(LaborCardDelivery::class)->report($id,$revision);
    }
    public function viewFile(object $row): string
    {
        // Only a current completed signature selects the signed PDF; retained files are history.
        $signed=(bool)$row->signed_at;
        $path=$signed?$row->signed_path:$row->blank_path;
        $sha=$signed?$row->signed_sha256:$row->template_sha256;
        try { abort_unless($path && $sha && hash_equals($sha,hash('sha256',$this->disk()->get($path))),503); }
        catch(\Throwable){abort(503,'勞報單暫時無法核對。');}
        return $this->disk()->path($path);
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
        if (isset($grant['monthly'])) {
            $period=PayrollMonths::authorized($grant['monthly'],$grant['hash']);
            abort_unless($r && $period->kind==='analyst' && $period->sent_at && $period->accrued>=PayrollMonths::LIMIT
                && $period->person_id===$r->analyst_id && $period->salary_month===$r->salary_month,403,'此網址無法簽署該份勞報單。');
            abort_if($r->signed_at || $r->send_request_id || $r->template_sha256!==$grant['version'],409,'勞報單已簽名或內容已更新，請返回重新查看。');
            return $r;
        }
        abort_unless($r && is_string($grant['hash']??null) && is_string($r->token_hash) && hash_equals($r->token_hash,$grant['hash']),404,'簽名連結無效。');
        $this->available($r);
        abort_if(array_key_exists('version', $grant) && $grant['version'] !== $r->template_sha256, 409, '勞報資料已變更，請重新核對。');
        return $r;
    }
    /** Pre-000037 reports have a month but no settlement. Never rebuild from live earnings. */
    private function issuedSettlement(object $report): array
    {
        $month = $report->salary_month;
        $amount = PayrollMonths::ready()
            ? PayrollMonths::person('analyst', $report->analyst_id)->where('salary_month', $month)->value('accrued')
            : null;
        if ($amount === null) {
            $rows = DB::table('ppb_salary_documents')->where('analyst_id', $report->analyst_id)
                ->where('salary_month', $month)->limit(2)->pluck('snapshot_json');
            $error = '無法核對原勞報金額，請聯絡管理人員。';
            abort_unless($rows->count() === 1, 409, $error);
            $snapshot = json_decode($rows->first(), true);
            $data = $snapshot['data'] ?? null;
            abort_unless(($snapshot['month'] ?? null) === $month && !empty($data['sections']) && is_array($data['sections']), 409, $error);
            $amount = $data['carry']['accrued'] ?? app(SalaryRewardTemplate::class)->laborTotal($data);
        }

        return app(LaborSettlement::class)->build($month, $amount);
    }

    /** Only under the person and unsigned report locks. Keep the issued settlement and grants. */
    public function syncProfile(object $report, array $snapshot, bool $allowRefresh): string
    {
        abort_if($report->signed_at || $report->send_request_id || $report->send_started_at, 409, '勞報單已簽署或正在發送。');
        abort_if($snapshot['missing'], 422, '尚缺：'.implode('、', $snapshot['missing']));
        $settlement = json_decode($report->settlement_json ?? 'null', true, 512, JSON_THROW_ON_ERROR)
            ?? $this->issuedSettlement($report);
        $snapshot['settlement'] = $settlement;
        $content = app(LaborContent::class);
        $sealed = $settlement['content_snapshot_encrypted'] ?? null;
        if (is_string($sealed) && $content->matches($sealed, $snapshot)) {
            return $report->template_sha256;
        }
        abort_unless($allowRefresh, 409, '勞報資料已變更，請重新開啟資料並核對後再簽名。');
        $this->viewFile($report);
        $settlement['content_snapshot_encrypted'] = $content->seal($snapshot);
        $bytes = $this->pdf->withDefaults($snapshot);
        $path = 'reports/'.Str::uuid().'.pdf';
        $this->put($path, $bytes);
        $sha = hash('sha256', $bytes);
        DB::table('ppb_labor_reports')->where('id', $report->id)->update([
            'blank_path' => $path, 'template_sha256' => $sha, 'revision' => $report->revision + 1,
            'settlement_json' => json_encode($settlement, JSON_THROW_ON_ERROR), 'updated_at' => now(),
        ]);
        return $sha;
    }

    public function sign(array $grant, array $strokes, ?string $ipAddress=null, ?string $userAgent=null): void
    {
        // A successful signature must never be committed without its event. Rollout requires 000039.
        abort_unless(\Illuminate\Support\Facades\Schema::hasTable('ppb_labor_signature_events'),503,'簽名紀錄資料表尚未建立，請聯絡管理員。');
        $ipAddress=is_string($ipAddress)&&filter_var($ipAddress,FILTER_VALIDATE_IP)?$ipAddress:null;
        $userAgent=$userAgent!==''?$userAgent:null;
        $person = $this->authorized($grant)->analyst_id;
        $png=$this->signature->png($strokes); $paths=[];
        try {
            DB::transaction(function () use ($grant,$png,$ipAddress,$userAgent,&$paths,$person) {
                LaborProfile::Analyst->person($person, lock: true);
                $r=$this->authorized($grant,true); $disk=$this->disk();
                abort_unless(hash_equals($r->template_sha256,hash('sha256',$disk->get($r->blank_path))),503,'範本無法核對，請稍後再試。');
                abort_if($person !== $r->analyst_id || $person === PpbAnalyst::AUTO_WRITER_ID, 403);
                $this->syncProfile($r, app(LaborReportDefaults::class)->capture($person), false);
                $base='signed/'.Str::uuid(); $paths=[$base.'.png',$base.'.pdf'];
                $this->put($paths[0],$png);
                $bytes=$this->pdf->sign($disk->path($r->blank_path),$disk->path($paths[0]));
                $this->put($paths[1],$bytes);
                $signedAt=now();$revision=(int)$r->revision+1;
                $signatureHash=hash('sha256',$png);$signedHash=hash('sha256',$bytes);
                DB::table('ppb_labor_reports')->where('id',$r->id)->update(['signature_path'=>$paths[0],'signed_path'=>$paths[1],
                    'signature_sha256'=>$signatureHash,'signed_sha256'=>$signedHash,'signed_at'=>$signedAt,'revision'=>$revision,'updated_at'=>$signedAt]);
                // Append once under the same report lock/transaction. Re-signing never rewrites older events.
                DB::table('ppb_labor_signature_events')->insert(['labor_report_id'=>$r->id,'report_revision'=>$revision,
                    'signed_at'=>$signedAt,'ip_address'=>$ipAddress,'user_agent'=>$userAgent,
                    'signature_path'=>$paths[0],'signature_sha256'=>$signatureHash,'signed_path'=>$paths[1],
                    'signed_sha256'=>$signedHash,'template_sha256'=>$r->template_sha256]);
            },1);
        } catch (\Throwable $e) {
            // If commit acknowledgement is lost, retain private files rather than delete a possibly signed document.
            $clean = false;
            if ($paths) {
                try { $clean = !DB::table('ppb_labor_reports')->where('signed_path',$paths[1])->exists()
                        && !DB::table('ppb_labor_signature_events')->where('signed_path',$paths[1])->exists(); }
                catch (\Throwable) { /* Reconcile private orphan files; never expose or destroy uncertain output. */ }
            }
            if ($clean) foreach ($paths as $path) { try { $this->disk()->delete($path); } catch (\Throwable) {} }
            throw $e;
        }
    }
}
