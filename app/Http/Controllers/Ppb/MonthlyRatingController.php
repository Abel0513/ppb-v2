<?php

namespace App\Http\Controllers\Ppb;

use App\Services\Ppb\Evaluation\RatingMonthCompletion;
use App\Services\Ppb\Evaluation\MonthlyRatingRebuild;
use Illuminate\Http\Request;

final class MonthlyRatingController
{
    public function __invoke(Request $request, MonthlyRatingRebuild $rebuild)
    {
        $month = $request->input('month', now('Asia/Taipei')->format('Y-m'));
        if (! is_string($month) || ! preg_match('/^\d{4}-(?:0[1-9]|1[0-2])$/D', $month)) {
            return response()->json(['code' => 0, 'msg' => '月份格式錯誤，格式必須是 YYYY-MM']);
        }
        $actor = (int) $request->user('ppb')->id;
        $data = $rebuild->run($month, $actor);
        if ($data['fail'] === 0 && $data['success'] > 0) {
            RatingMonthCompletion::record($month, $actor);
        }
        [$code,$status,$title] = match (true) {
            ! $data['total'] => [0, 422, '沒有可更新的分析師'],
            ! $data['fail'] => [1, 200, '重新計算評級完成'],
            ! $data['success'] => [0, 500, '評級更新全部失敗'],
            default => [2, 207, '評級更新部分成功'],
        };
        $msg = $title."（成功 {$data['success']} 筆，失敗 {$data['fail']} 筆）";
        foreach ($data['failures'] as $failure) {
            $msg .= "\n{$failure['analyst_name']}（#{$failure['analyst_id']}）：{$failure['reason']}";
        }

        return response()->json(compact('code', 'msg', 'data'), $status, ['Cache-Control' => 'private, no-store']);
    }
}
