<?php

namespace App\Http\Controllers\Ppb;

use App\Services\Ppb\Labor\{LaborProfile, LaborProfileEditor, LaborReportDefaults};
use App\Services\Ppb\Labor\LaborPdf;
use App\Services\Ppb\Labor\LaborReports;
use App\Services\Ppb\Labor\LaborSignature;
use App\Services\Ppb\Labor\PayrollMonths;
use App\Services\Ppb\Labor\SalaryDocuments;
use App\Services\Ppb\Labor\StaffDocuments;
use App\Services\Ppb\Labor\StaffCardDelivery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class StaffDocumentController
{
    public function __construct(private StaffDocuments $documents, private StaffCardDelivery $delivery) {}

    public function issue(Request $request, int $staff)
    {
        $data = $request->validate(['month' => 'required|date_format:Y-m', 'delivery' => 'required|in:copy,line',
            'contact_revision' => 'required_if:delivery,line|string|size:64', 'confirm' => 'required_if:delivery,line|in:1']);
        $month = $data['month'];
        $send = $data['delivery'] === 'line';
        $result = $this->delivery->issue($staff, $month, $request->user('ppb')->id, $request->getHost(),
            $send ? $data['contact_revision'] : null);
        if (! $send) {
            return response()->json(['url' => $result]);
        }

        return back()->with('status', $result ? '報酬單卡片已發送。' : '未確認發送成功，請核對 LINE 狀態。');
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
            abort_unless($record->contact_id === $this->delivery->contact($staff)?->id, 403, 'LINE 綁定已變更。');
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
            $version = isset($row['salary']) ? $row['report']->template_sha256 : $this->documents->signingVersion($this->staffRow($row), $month);

            return view('ppb.labor.sign', ['profileUrl' => route('ppb.staff-doc.profile', [$link]), 'staffSubmit' => route('ppb.staff-doc.sign', [$link, 'version' => $version]),
                'alreadySigned' => (bool) $signed, 'staffPreview' => route('ppb.staff-doc.show', [$link, 'labor']), 'staffTitle' => $row['name'].' '.$month]);
        }
        if (isset($row['salary'])) {
            $file = $kind === 'reward' ? app(SalaryDocuments::class)->file($row['salary']) : app(LaborReports::class)->viewFile($row['report']);

            return response()->file($file, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$kind.'.pdf"']);
        }

        return response($this->documents->bytes($this->staffRow($row), $month, $kind), 200, ['Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$kind.'-'.$month.'.pdf"']);
    }

    /** A signing grant, never an id in the form or a read-only document grant, selects the profile. */
    private function signer(Request $request, string $link, bool $lock): array
    {
        if (str_starts_with($link, 's')) {
            $report = app(LaborReports::class)->authorized($request->session()->get('ppb_labor_grant', []), $lock);
            abort_unless($link === 's'.$report->id, 403);
            return [LaborProfile::Analyst, $report->analyst_id, $report, null, $report->salary_month];
        }

        [$record, $row] = $this->resolve($link, $request->session()->get("staffgrant.$link", ''));
        abort_unless($row['due'], 403);
        if (isset($row['salary'])) {
            $report = app(LaborReports::class)->authorized(['monthly' => $record->id,
                'hash' => $record->token_hash, 'id' => $row['report']->id, 'version' => $row['report']->template_sha256], $lock);
            return [LaborProfile::Analyst, $report->analyst_id, $report, null, $record->salary_month];
        }

        $row = $this->staffRow($row);
        abort_if($this->documents->signed($row, $record->salary_month), 409, '已完成簽名。');
        return [LaborProfile::Staff, $row['id'], null, $row, $record->salary_month];
    }

    public function profile(Request $request, string $link, ?string $side = null)
    {
        [$type, $id] = $this->signer($request, $link, false);
        abort_if($type === LaborProfile::Analyst && $id === \App\Models\PpbAnalyst::AUTO_WRITER_ID, 403);
        $editor = app(LaborProfileEditor::class);
        if ($side && $request->isMethod('get')) {
            return $editor->image($request, $type, $id, $side);
        }
        abort_unless($request->expectsJson(), 406);
        return DB::transaction(function () use ($request, $type, $id, $link, $editor, $side) {
            $person = $type->person($id, lock: true);
            [$current, $owner, $report, $staff, $month] = $this->signer($request, $link, true);
            abort_unless($current === $type && $owner === $id, 403);
            if ($side) {
                return $editor->upload($request, $type, $id, $side);
            }
            $write = $request->isMethod('post');
            if ($write && $request->input('action') !== 'check') {
                $revision = $request->validate(['front'=>'prohibited', 'back'=>'prohibited', 'revision' => 'required|string|size:64'])['revision'];
                $editor->save($request, $type, $id, $revision);
            }
            $defaults = app(LaborReportDefaults::class);
            $snapshot = $report ? $defaults->capture($id) : $defaults->captureStaff($id, '');
            $result = ['missing' => array_map(fn ($label) => $label === '身分證' ? '身分證字號' : $label, $snapshot['missing'])];
            if (!$write) {
                $result['details'] = $snapshot['fields'];
                if ($result['details']['name'] === '') $result['details']['name'] = $person->name;
                $result['images'] = array_keys($snapshot['images']);
                $result['revision'] = LaborProfileEditor::revision($type->details($id));
            } elseif (!$snapshot['missing']) {
                $version = $report ? app(LaborReports::class)->syncProfile($report, $snapshot, true)
                    : $this->documents->signingVersion($staff, $month);
                $result['submit'] = str_starts_with($link, 's')
                    ? route('ppb.labor-sign.submit', ['report' => $report->id, 'version' => $version])
                    : route('ppb.staff-doc.sign', [$link, 'version' => $version]);
            }
            return response()->json($result);
        });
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
                abort_unless($version === $this->documents->signingVersion($row, $month), 409, '薪資或勞報資料已變更，請返回重新查看後再簽名。');
                $missing = app(LaborReportDefaults::class)->captureStaff($staff, '')['missing'];
                abort_if($missing, 422, '尚缺：'.implode('、', $missing));
                abort_unless($disk->put("$path.png", $png, 'private') && $disk->put("$path.tmp", $this->documents->bytes($row, $month, 'labor'), 'private'), 503);
                $bytes = app(LaborPdf::class)->sign($disk->path("$path.tmp"), $disk->path("$path.png"));
                $missing = app(LaborReportDefaults::class)->captureStaff($staff, '')['missing'];
                abort_if($missing, 422, '尚缺：'.implode('、', $missing));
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
