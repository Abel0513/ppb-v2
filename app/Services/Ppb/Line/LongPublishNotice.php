<?php

namespace App\Services\Ppb\Line;

use App\Models\{PpbAnalyst, PpbAssignment};
use Illuminate\Support\Facades\{DB, Log};

final class LongPublishNotice
{
    public static function blocked(?object $author): ?string
    {
        if (!$author || $author->status !== 'active') return '分析師帳號未啟用';
        if ((int) $author->author_id <= 0) return '尚未設定 WordPress 作者帳號';
        if (config('ppb_line.mode') !== 'production') return '非正式模式，未開放官網發布';
        $policy = app(LinePolicy::class);
        if (!config('ppb_line.enabled') || !$policy->ready()) return 'LINE 發布環境尚未就緒';
        if (!$policy->allowed((int) $author->id)) return '此分析師未獲發布授權';
        if (!config('ppb_line.wp_publish_enabled')) return '官網發布功能未開啟';
        if (config('ppb_line.wp_site') !== 'https://csdatw.com' || !config('ppb_line.wp_user')
            || !config('ppb_line.wp_app_password')) return 'WordPress 網站或連線帳號設定不完整';
        return null;
    }

    public static function afterUpload(PpbAssignment $assignment, ?string $status): string
    {
        if ($status === 'published') return '上傳成功！';
        if ($status === 'processing') return '長文已儲存，官網發布處理中，請勿重複上傳。';
        $reason = $status === 'uncertain' ? '官網發布結果待核對'
            : (self::blocked(PpbAnalyst::find($assignment->current_analyst_id)) ?? '未完成官網發布，請核對稿件狀態及發布紀錄');
        $details = ['assignment_id' => $assignment->id, 'reason' => $reason];
        if (config('ppb_line.mode') === 'production') {
            Log::warning('長文發布異常', $details);
        }
        try {
            LineAudit::event($assignment->game_id, 'line.publish_blocked', $details);
        } catch (\Throwable) {
            Log::warning('LINE_EFFECT_AUDIT_UNAVAILABLE');
        }
        return "長文已儲存，{$reason}。請聯絡管理員，請勿重複上傳。";
    }
}
