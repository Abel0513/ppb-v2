<?php

namespace App\Services\Ppb\Labor;

use App\Services\Ppb\Line\LineWebhook;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class PayrollMonths
{
    public const FIRST_MONTH = '2026-12';

    public const ZERO_NOTICE = '本月金額為 0，不產生單據';

    public const LIMIT = 500;

    public const ZERO_PAY_FROM = '2026-12';

    public static function analystAmount(string $month, int $amount): int
    {
        return $month >= self::ZERO_PAY_FROM ? max(0, $amount) : $amount;
    }

    public static function ready(): bool
    {
        return Schema::hasTable('ppb_payroll_months');
    }

    public static function person(string $kind, int $id)
    {
        return DB::table('ppb_payroll_months')->where(['kind' => $kind, 'person_id' => $id]);
    }

    public static function period(string $kind, int $id, string $month, int $amount): array
    {
        $previous = self::person($kind, $id)
            ->where('salary_month', '>=', self::FIRST_MONTH)
            ->where('salary_month', '<', $month)->orderByDesc('salary_month')->first();
        $carry = $previous && $previous->accrued < self::LIMIT;
        if ($kind === 'analyst' && $month >= self::ZERO_PAY_FROM) {
            $amount = self::analystAmount($month, $amount);
            $carry = $carry && $previous->accrued >= 0;
        }

        return ['first_month' => $carry ? $previous->first_month : $month, 'salary_month' => $month,
            'amount' => $amount, 'accrued' => $amount + ($carry ? $previous->accrued : 0)];
    }

    public static function besideName(array|object|null $period): string
    {
        $p = (object) $period;
        if (($p->salary_month ?? '') < self::FIRST_MONTH || $p->accrued <= 0) {
            return '';
        }

        return ' (累計 '.number_format($p->accrued)
            .($p->accrued < self::LIMIT ? '，未滿 500 元，結轉下月)' : '，本期結清)');
    }

    public static function label(array|object $period): string
    {
        $p = (object) $period;
        if ($p->salary_month < self::FIRST_MONTH) {
            return '';
        }

        return "勞報累計 {$p->first_month} 至 {$p->salary_month}，共 ".number_format($p->accrued).' 元'
            .($p->accrued < self::LIMIT ? '，未滿 500 元，結轉下月' : '，本期結清');
    }

    // Call with the parent analyst or staff row locked. Never rotate a link during a pay edit.
    public static function record(string $kind, int $id, array $period): void
    {
        $key = ['kind' => $kind, 'person_id' => $id, 'salary_month' => $period['salary_month']];
        $old = DB::table('ppb_payroll_months')->where($key)->first();
        if ($old && $old->amount == $period['amount'] && $old->first_month === $period['first_month'] && $old->accrued == $period['accrued']) {
            return;
        }
        DB::table('ppb_payroll_months')->updateOrInsert($key, $period + ['updated_at' => now(), 'created_at' => $old?->created_at ?? now()]);
    }

    public static function recipient(string $kind, int $id): string
    {
        $realm = app(LineWebhook::class)->realm();
        $identity = $kind === 'analyst' ? app(LaborRecipient::class)->forAnalyst($id) :
            DB::table('ppb_line_pending_contacts')->where('realm_hash', $realm)->where('staff_id', $id)->value('user_hash');

        return hash_hmac('sha256', $realm.'|'.$kind.'|'.$id.'|'.$identity, config('app.key'));
    }

    public static function issue(string $kind, int $id, string $month, int $actor): array
    {
        $row = self::person($kind, $id)->where('salary_month', $month)->lockForUpdate()->first();
        abort_unless($row, 409, '請先產生當月報酬單。');
        $recipient = self::recipient($kind, $id);
        if ($row->token_hash && $row->recipient_hash === $recipient && now()->lt($row->expires_at)) {
            $token = Crypt::decryptString($row->encrypted_token);
            abort_unless(hash_equals($row->token_hash, hash('sha256', $token)), 503, '憑證無法核對，請聯絡管理人員。');
        } else {
            $token = bin2hex(random_bytes(32));
            DB::table('ppb_payroll_months')->where('id', $row->id)->update([
                'actor_id' => $actor, 'recipient_hash' => $recipient, 'token_hash' => hash('sha256', $token),
                'encrypted_token' => Crypt::encryptString($token), 'expires_at' => now()->addDays(LaborReports::LINK_DAYS),
                'sent_at' => null, 'updated_at' => now()]);
        }

        return [$row->id, rtrim(config('app.url'), '/').route('ppb.staff-doc.link', [], false).'#'.$token];
    }

    public static function revoke(string $kind, int $id): void
    {
        if (self::ready()) {
            self::person($kind, $id)->update(['token_hash' => null, 'encrypted_token' => null]);
        }
    }

    public static function authorized(int $id, string $hash): object
    {
        $record = DB::table('ppb_payroll_months')->find($id);
        abort_unless($record && $record->token_hash && hash_equals($record->token_hash, $hash), 403, '連結無效或授權已變更，請重新開啟本人收到的網址。');
        abort_if(now()->gte($record->expires_at), 410, '連結已過期，請向管理人員索取新網址。');
        abort_unless(hash_equals($record->recipient_hash,self::recipient($record->kind,$record->person_id)),403,'LINE 綁定已變更，請聯絡管理人員。');

        return $record;
    }
}
