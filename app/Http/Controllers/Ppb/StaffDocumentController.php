<?php

namespace App\Http\Controllers\Ppb;

use App\Services\Ppb\Labor\LaborPdf;
use App\Services\Ppb\Labor\LaborReports;
use App\Services\Ppb\Labor\LaborSignature;
use App\Services\Ppb\Labor\PayrollMonths;
use App\Services\Ppb\Labor\SalaryDocuments;
use App\Services\Ppb\Labor\StaffDocuments;
use App\Services\Ppb\Line\LineMessaging;
use App\Services\Ppb\Line\LinePendingContacts;
use App\Services\Ppb\Line\LineWebhook;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class StaffDocumentController
{
    public function __construct(private StaffDocuments $documents) {}

    private function contact(int $staff): ?object
    {
        return DB::table('ppb_line_pending_contacts')->where('realm_hash', app(LineWebhook::class)->realm())
            ->where('staff_id', $staff)->first();
    }

    public function issue(Request $request, int $staff)
    {
        $data = $request->validate(['month' => 'required|date_format:Y-m', 'delivery' => 'required|in:copy,line',
            'contact_revision' => 'required_if:delivery,line|string|size:64', 'confirm' => 'required_if:delivery,line|in:1']);
        $month = $data['month'];
        $send = $data['delivery'] === 'line';
        abort_unless(PayrollMonths::ready(), 503, '請先更新薪資資料表。');
        $root = rtrim(config('app.url'), '/');
        abort_unless(parse_url($root, PHP_URL_SCHEME) === 'https' && parse_url($root, PHP_URL_HOST) === $request->getHost(), 403);

        [$id,$user,$row,$url] = DB::transaction(function () use ($staff, $month, $data, $send, $request) {
            abort_unless(DB::table('ppb_staff')->where('id', $staff)->lockForUpdate()->first(), 404);
            $row = $this->documents->row($staff, $month);
            PayrollMonths::record('staff', $staff, $row['carry']);
            $contact = $this->contact($staff);
            abort_unless((bool) $contact === $send, 409, '綁定已變更，請重新整理。');
            $user = null;
            if ($send) {
                $pending = app(LinePendingContacts::class);
                abort_unless($pending->ready() && hash_equals($pending->version($contact), $data['contact_revision']), 409);
                $user = $pending->identity($contact);
                abort_unless($user, 422, '無法核對 LINE 綁定。');
            }
            [$id,$url] = PayrollMonths::issue('staff', $staff, $month, $request->user('ppb')->id);

            return [$id, $user, $row, $url];
        });
        if (! $send) {
            return response()->json(['url' => $url]);
        }

        $actions = [];
        foreach (['reward' => '查看報酬單', 'labor' => '查看勞報單', 'sign' => '勞報簽名'] as $kind => $label) {
            if ($kind !== 'reward' && $row['carry']['accrued'] < PayrollMonths::LIMIT) {
                continue;
            }
            $actions[] = ['type' => 'button', 'action' => ['type' => 'uri', 'label' => $label, 'uri' => $url.'.'.$kind]];
        }
        $card = ['type' => 'flex', 'altText' => '薪資明細通知', 'contents' => ['type' => 'bubble',
            'body' => ['type' => 'box', 'layout' => 'vertical', 'contents' => [
                ['type' => 'text', 'text' => $row['name'].' '.$month.' 報酬單', 'wrap' => true], ...$actions]]]];
        $sent = app(LineMessaging::class)->pushPrivateFlex($user, $card);
        if ($sent) {
            DB::table('ppb_payroll_months')->where('id', $id)->where('token_hash', hash('sha256', parse_url($url, PHP_URL_FRAGMENT)))->update(['sent_at' => now()]);
        }

        return back()->with('status', $sent ? '報酬單卡片已發送。' : '未確認發送成功，請核對 LINE 狀態。');
    }

    private function resolve(string $link, string $hash): array
    {
        abort_if($hash === '', 403, '本次授權已結束，請重新開啟收到的完整網址。');
        if (str_starts_with($link, 'm')) {
            $record = PayrollMonths::authorized((int) substr($link, 1), $hash);
            if ($record->kind === 'analyst') {
                abort_unless($record->sent_at, 403, '尚未確認發送，請聯絡管理人員。');
                $key = ['analyst_id' => $record->person_id, 'salary_month' => $record->salary_month];
                $salary = DB::table('ppb_salary_documents')->where($key)->sole();
                $snapshot = json_decode($salary->snapshot_json, true, 512, JSON_THROW_ON_ERROR);
                $report = $record->accrued >= PayrollMonths::LIMIT ? DB::table('ppb_labor_reports')->where($key)->sole() : null;

                return [$record, ['name' => $snapshot['data']['analyst_name'], 'salary' => $salary, 'report' => $report, 'due' => (bool) $report]];
            }
            $staff = $record->person_id;
        } else {
            // Previously issued hash-only staff URLs remain readable for their original lifetime.
            $record = DB::table('ppb_staff_document_links')->find($link);
            abort_unless($record && $record->token_hash && hash_equals($record->token_hash, $hash), 403, '連結無效，請確認網址是否完整。');
            abort_if(now()->gte($record->expires_at), 410, '連結已過期，請向管理人員索取新網址。');
            $staff = $record->staff_id;
            abort_unless($record->contact_id === $this->contact($staff)?->id, 403, 'LINE 綁定已變更。');
        }
        $row = $this->documents->row($staff, $record->salary_month);
        $row['due'] = ($row['carry']['accrued'] ?? $row['total']) >= PayrollMonths::LIMIT;

        return [$record, $row];
    }

    private function staffRow(array $row): array
    {
        unset($row['due']);

        return $row;
    }

    public function open(Request $request)
    {
        $token = $request->input('token');
        if ($request->filled('resume')) {
            $link = $request->input('resume');
            abort_unless(is_string($link) && preg_match('/^m?[0-9]+$/D', $link), 403, '連結無效。');
            $hash = $request->session()->get("staffgrant.$link", '');
        } else {
            abort_if(! $token, 422, '網址裡沒有憑證，請開啟完整網址。');
            abort_unless(is_string($token) && preg_match('/^[a-f0-9]{64}$/D', $token), 403, '連結無效，請確認網址是否完整。');
            $hash = hash('sha256', $token);
            $id = PayrollMonths::ready() ? DB::table('ppb_payroll_months')->where('token_hash', $hash)->value('id') : null;
            $link = $id ? 'm'.$id : (string) DB::table('ppb_staff_document_links')->where('token_hash', $hash)->value('id');
            abort_if(! $link, 403, '連結無效或綁定已變更，請向管理人員確認。');
        }
        [$record,$row] = $this->resolve($link, $hash);
        if (! $request->filled('resume')) {
            $request->session()->migrate(true);
            $request->session()->put("staffgrant.$link", $hash);
        }
        $urls = [];
        foreach ($row['due'] ? ['reward', 'labor', 'sign'] : ['reward'] as $kind) {
            $urls[$kind] = route('ppb.staff-doc.show', [$link, $kind]);
        }

        return response()->json(['resume' => $link, 'name' => $row['name'], 'month' => $record->salary_month, 'urls' => $urls]);
    }

    public function show(Request $request, string $link, string $kind)
    {
        [$record,$row] = $this->resolve($link, $request->session()->get("staffgrant.$link", ''));
        $month = $record->salary_month;
        abort_if($kind !== 'reward' && ! $row['due'], 403, '累計未滿 500 元，本月僅提供薪資單。');
        if ($kind === 'sign') {
            $signed = isset($row['salary']) ? $row['report']->signed_at : $this->documents->signed($this->staffRow($row), $month);
            $version = isset($row['salary']) ? $row['report']->template_sha256 : $this->documents->fingerprint($this->staffRow($row), $month);

            return view('ppb.labor.sign', ['staffSubmit' => route('ppb.staff-doc.sign', [$link, 'version' => $version]),
                'alreadySigned' => (bool) $signed, 'staffPreview' => route('ppb.staff-doc.show', [$link, 'labor']), 'staffTitle' => $row['name'].' '.$month]);
        }
        if (isset($row['salary'])) {
            $file = $kind === 'reward' ? app(SalaryDocuments::class)->file($row['salary']) : app(LaborReports::class)->viewFile($row['report']);

            return response()->file($file, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$kind.'.pdf"']);
        }

        return response($this->documents->bytes($this->staffRow($row), $month, $kind), 200, ['Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$kind.'-'.$month.'.pdf"']);
    }

    public function sign(Request $request, string $link)
    {
        abort_if(strlen($request->getContent()) > 131072, 413);
        $hash = $request->session()->get("staffgrant.$link", '');
        [$record,$row] = $this->resolve($link, $hash);
        abort_unless($row['due'], 403, '本月不需簽名。');
        $strokes = $request->validate(['strokes' => 'required|array|max:64'])['strokes'];
        $version = $request->query('version');
        if (isset($row['salary'])) {
            app(LaborReports::class)->sign(['monthly' => $record->id, 'hash' => $hash, 'id' => $row['report']->id,
                'version' => $version], $strokes, $request->ip(), $request->userAgent());
        } else {
            $this->signStaff($link, $hash, $row['id'], $version, app(LaborSignature::class)->png($strokes));
        }

        return response()->json(['message' => '簽名已完成，謝謝。']);
    }

    private function signStaff(string $link, string $hash, int $staff, ?string $version, string $png): void
    {
        $disk = Storage::disk('labor_private');
        $path = 'staff-signed/'.Str::uuid();
        try {
            DB::transaction(function () use ($link, $staff, $version, $hash, $disk, $path, $png) {
                DB::table('ppb_staff')->where('id', $staff)->lockForUpdate()->first();
                [$current,$row] = $this->resolve($link, $hash);
                $month = $current->salary_month;
                abort_unless($row['due'], 403, '本月不需簽名。');
                $row = $this->staffRow($row);
                $content = $this->documents->fingerprint($row, $month);
                abort_if($this->documents->signed($row, $month), 409, '已完成簽名。');
                abort_unless($version === $content, 409, '薪資內容已變更，請返回重新查看後再簽名。');
                abort_unless($disk->put("$path.png", $png, 'private') && $disk->put("$path.tmp", $this->documents->bytes($row, $month, 'labor'), 'private'), 503);
                $bytes = app(LaborPdf::class)->sign($disk->path("$path.tmp"), $disk->path("$path.png"));
                abort_unless($disk->put("$path.pdf", $bytes, 'private'), 503);
                DB::table('ppb_staff_document_links')->insert(['staff_id' => $staff, 'salary_month' => $month,
                    'actor_id' => $current->actor_id, 'content_hash' => $content, 'expires_at' => $current->expires_at,
                    'signed_at' => now(), 'signed_path' => "$path.pdf", 'created_at' => now(), 'updated_at' => now()]);
            });
        } finally {
            $disk->delete(["$path.png", "$path.tmp"]);
        }
    }
}
