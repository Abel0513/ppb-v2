<?php

namespace App\Services\Ppb\Labor;

use App\Services\Ppb\Line\LineMessaging;
use App\Services\Ppb\Line\LinePendingContacts;
use App\Services\Ppb\Line\LineWebhook;
use Illuminate\Support\Facades\DB;

final class StaffCardDelivery
{
    public function __construct(private StaffDocuments $documents) {}

    public function contact(int $staff): ?object
    {
        return DB::table('ppb_line_pending_contacts')->where('realm_hash', app(LineWebhook::class)->realm())
            ->where('staff_id', $staff)->first();
    }

    public function sendForBatch(int $staff, string $month, int $actor, string $host): ?bool
    {
        $contact = $this->contact($staff);
        if (! $contact) {
            return null;
        }

        return $this->issue($staff, $month, $actor, $host, app(LinePendingContacts::class)->version($contact));
    }

    public function issue(int $staff, string $month, int $actor, string $host, ?string $contactRevision): string|bool
    {
        $send = $contactRevision !== null;
        abort_unless(PayrollMonths::ready(), 503, '請先更新薪資資料表。');
        $root = rtrim(config('app.url'), '/');
        abort_unless(parse_url($root, PHP_URL_SCHEME) === 'https' && parse_url($root, PHP_URL_HOST) === $host, 403);

        [$id,$user,$row,$url] = DB::transaction(function () use ($staff, $month, $contactRevision, $send, $actor) {
            abort_unless(DB::table('ppb_staff')->where('id', $staff)->lockForUpdate()->first(), 404);
            $row = $this->documents->row($staff, $month);
            abort_if($row['total'] <= 0, 422, PayrollMonths::ZERO_NOTICE);
            PayrollMonths::record('staff', $staff, $row['carry']);
            $contact = $this->contact($staff);
            abort_unless((bool) $contact === $send, 409, '綁定已變更，請重新整理。');
            $user = null;
            if ($send) {
                $pending = app(LinePendingContacts::class);
                abort_unless($pending->ready() && hash_equals($pending->version($contact), $contactRevision), 409);
                $user = $pending->identity($contact);
                abort_unless($user, 422, '無法核對 LINE 綁定。');
            }
            [$id,$url] = PayrollMonths::issue('staff', $staff, $month, $actor);

            return [$id, $user, $row, $url];
        });
        if (! $send) {
            return $url;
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

        return $sent;
    }
}
