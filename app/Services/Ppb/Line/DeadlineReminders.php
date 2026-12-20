<?php

namespace App\Services\Ppb\Line;

use App\Models\PpbAnalyst;
use Illuminate\Support\Facades\Cache;

final class DeadlineReminders
{
    public function __construct(private LineMessaging $messaging) {}

    /**
     * @param  array<int, array{heading:string, analysts:array<int,true>}>  $games
     * @return list<string> Non-sensitive failures for the cron operator.
     */
    public function deliver(array $games, string $batchKey, string $message): array
    {
        $ids = [];
        foreach ($games as $gameId => $game) {
            $ids += $game['analysts'];
        }
        $profiles = PpbAnalyst::whereKey(array_keys($ids))->get(['id', 'name', 'analyst_level'])->keyBy('id');
        $failures = $sections = [];
        foreach ($games as $gameId => $game) {
            $lines = [];
            foreach ($game['analysts'] as $id => $_) {
                $profile = $profiles->get($id);
                $level = $profile?->analyst_level ?? 0;
                if (! $profile || ! in_array($level, [0, 1], true) || trim($profile->name) === '') {
                    $failures['profile'] = '分析師資料無效';

                    continue;
                }
                $lines["level_$level"][] = '推薦+短文 '.trim($profile->name);
            }
            foreach ($lines as $level => $names) {
                $sections[$level][$gameId] = $game['heading']."\n".implode("\n", $names);
            }
        }

        $groups = [
            'level_0' => trim((string) config('ppb_line.reminder_groups.level_0')),
            'level_1' => trim((string) config('ppb_line.reminder_groups.level_1')),
        ];
        foreach ($sections as $level => $blocks) {
            $group = $groups[$level];
            if (! LineMessaging::isGroupId($group) || $groups['level_0'] === $groups['level_1']) {
                $failures[] = "$level 群組設定無效";

                continue;
            }

            $key = $batchKey.'line:'.$level;
            try {
                $error = Cache::lock($key.':lock', 60)->get(function () use ($key, $group, $blocks, $message) {
                    $sent = Cache::get($key, []);
                    if ($sent === true) {
                        return null;
                    } // Previous release used a batch-wide marker.
                    $pending = array_diff_key($blocks, $sent);
                    if (! $pending) {
                        return null;
                    }
                    $text = implode("\n\n", $pending)."\n\n提醒您，以上人員尚未上傳!\n".$message;
                    if (! $this->messaging->pushReminder($group, $text)) {
                        return '發送未獲受理';
                    }

                    return Cache::put($key, $sent + array_fill_keys(array_keys($pending), true), 86400) ? null : '發送紀錄寫入失敗';
                });
                if ($error !== null) {
                    $failures[] = $level.' '.($error === false ? '發送中，請稍後補跑' : $error);
                }
            } catch (\Throwable) {
                $failures[] = "$level 發送失敗";
            }
        }

        return array_values($failures);
    }
}
