<?php

namespace App\Http\Controllers\Ppb;

use App\Services\Ppb\Labor\LaborPdf;
use App\Services\Ppb\Labor\LaborReports;
use App\Services\Ppb\Labor\LaborSettlement;
use App\Services\Ppb\Labor\LaborSignature;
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
        $token = bin2hex(random_bytes(32));
        $root = rtrim(config('app.url'), '/');
        abort_unless(parse_url($root, PHP_URL_SCHEME) === 'https' && parse_url($root, PHP_URL_HOST) === $request->getHost(), 403);
        $url = $root.route('ppb.staff-doc.link', [], false).'#'.$token;
        [$id,$user,$row] = DB::transaction(function () use ($staff, $month, $data, $send, $token, $request) {
            abort_unless(DB::table('ppb_staff')->where('id', $staff)->lockForUpdate()->first(), 404);
            $row = $this->documents->row($staff, $month);
            app(LaborSettlement::class)->build($month, $row['total']);
            $contact = $this->contact($staff);
            abort_unless((bool) $contact === $send, 409, '綁定已變更，請重新整理。');
            $user = null;
            if ($send) {
                $pending = app(LinePendingContacts::class);
                abort_unless($pending->ready() && hash_equals($pending->version($contact), $data['contact_revision']), 409);
                $user = $pending->identity($contact);
                abort_unless($user, 422, '無法核對 LINE 綁定。');
            }
            $key = ['staff_id' => $staff, 'salary_month' => $month];
            DB::table('ppb_staff_document_links')->where($key)->update(['token_hash' => null]);
            $id = DB::table('ppb_staff_document_links')->insertGetId($key + [
                'actor_id' => $request->user('ppb')->id, 'contact_id' => $contact?->id, 'token_hash' => hash('sha256', $token),
                'content_hash' => $this->documents->fingerprint($row, $month), 'expires_at' => now()->addDays(LaborReports::LINK_DAYS),
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return [$id, $user, $row];
        });
        if (! $send) {
            return response()->json(['url' => $url]);
        }

        $actions = [];
        foreach (['reward' => '查看報酬單', 'labor' => '查看勞報單', 'sign' => '勞報簽名'] as $kind => $label) {
            $actions[] = ['type' => 'button', 'action' => ['type' => 'uri', 'label' => $label, 'uri' => $url.'.'.$kind]];
        }
        $card = ['type' => 'flex', 'altText' => '薪資明細通知', 'contents' => ['type' => 'bubble',
            'body' => ['type' => 'box', 'layout' => 'vertical', 'contents' => [
                ['type' => 'text', 'text' => $row['name'].' '.$month.' 報酬單', 'wrap' => true], ...$actions]]]];
        $sent = false;
        try {
            $sent = app(LineMessaging::class)->pushPrivateFlex($user, $card);
        } finally {
            DB::table('ppb_staff_document_links')->where('id', $id)->update($sent ? ['sent_at' => now()] : ['token_hash' => null]);
        }

        return back()->with('status', $sent ? '報酬單卡片已發送。' : '未確認發送成功，連結已失效。');
    }

    private function authorizeLink(int $id, string $hash): array
    {
        $link = DB::table('ppb_staff_document_links')->where('id', $id)->where('expires_at', '>', now())->first();
        abort_unless($link && $link->token_hash && hash_equals($link->token_hash, $hash), 403);
        abort_unless($link->contact_id === $this->contact($link->staff_id)?->id, 403);
        $row = $this->documents->row($link->staff_id, $link->salary_month);
        abort_unless(hash_equals($link->content_hash, $this->documents->fingerprint($row, $link->salary_month)), 403);

        return [$link, $row];
    }

    public function open(Request $request)
    {
        $token = $request->input('token');
        abort_unless(is_string($token) && preg_match('/^[a-f0-9]{64}$/D', $token), 403);
        $hash = hash('sha256', $token);
        $id = DB::table('ppb_staff_document_links')->where('token_hash', $hash)->value('id');
        abort_unless($id, 403);
        [$link,$row] = $this->authorizeLink($id, $hash);
        $request->session()->migrate(true);
        $request->session()->put("staffgrant.$id", $hash);
        $urls = [];
        foreach (['reward', 'labor', 'sign'] as $kind) {
            $urls[$kind] = route('ppb.staff-doc.show', [$id, $kind]);
        }

        return response()->json(['name' => $row['name'], 'month' => $link->salary_month, 'urls' => $urls]);
    }

    public function show(Request $request, int $link, string $kind)
    {
        [$record,$row] = $this->authorizeLink($link, $request->session()->get("staffgrant.$link", ''));
        $month = $record->salary_month;
        if ($kind === 'sign') {
            if ($this->documents->signed($row, $month)) {
                return response('已完成簽名，謝謝。');
            }

            return view('ppb.labor.sign', ['staffSubmit' => route('ppb.staff-doc.sign', $link),
                'staffPreview' => route('ppb.staff-doc.show', [$link, 'labor']), 'staffTitle' => $row['name'].' '.$month]);
        }

        return response($this->documents->bytes($row, $month, $kind), 200, ['Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$kind.'-'.$month.'.pdf"']);
    }

    public function sign(Request $request, int $link)
    {
        abort_if(strlen($request->getContent()) > 131072, 413);
        $hash = $request->session()->get("staffgrant.$link", '');
        [$record] = $this->authorizeLink($link, $hash);
        $png = app(LaborSignature::class)->png($request->validate(['strokes' => 'required|array|max:64'])['strokes']);
        $disk = Storage::disk('labor_private');
        $path = 'staff-signed/'.Str::uuid();
        try {
            DB::transaction(function () use ($link, $record, $hash, $disk, $path, $png) {
                DB::table('ppb_staff')->where('id', $record->staff_id)->lockForUpdate()->first();
                [$current,$row] = $this->authorizeLink($link, $hash);
                $month = $current->salary_month;
                abort_if($this->documents->signed($row, $month), 409, '已完成簽名。');
                abort_unless($disk->put("$path.png", $png, 'private') &&
                    $disk->put("$path.tmp", $this->documents->bytes($row, $month, 'labor'), 'private'), 503);
                $bytes = app(LaborPdf::class)->sign($disk->path("$path.tmp"), $disk->path("$path.png"));
                abort_unless($disk->put("$path.pdf", $bytes, 'private'), 503);
                DB::table('ppb_staff_document_links')->where('id', $link)->update([
                    'signed_at' => now(), 'signed_path' => "$path.pdf", 'updated_at' => now()]);
            });
        } catch (\Throwable $e) {
            $disk->delete("$path.pdf");
            throw $e;
        } finally {
            $disk->delete(["$path.png", "$path.tmp"]);
        }

        return response()->json(['message' => '簽名已完成，謝謝。']);
    }
}
