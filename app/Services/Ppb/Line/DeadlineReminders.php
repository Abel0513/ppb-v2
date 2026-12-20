<?php

namespace App\Services\Ppb\Line;

use App\Models\PpbAnalyst;
use Illuminate\Support\Facades\Cache;

final class DeadlineReminders
{
    public function __construct(private LineMessaging $messaging) {}

    /**
     * @param array<int, array{heading:string, analysts:array<int,true>}> $games
     * @return list<string> Non-sensitive failures for the cron operator.
     */
    public function deliver(array $games, string $batchKey, string $message): array
    {
        $ids = [];
        foreach ($games as $game) {
            $ids += $game['analysts'];
        }
        $profiles = PpbAnalyst::whereKey(array_keys($ids))->get(['id', 'name', 'analyst_level'])->keyBy('id');
        $failures = $sections = [];
        foreach ($games as $game) {
            $lines = [];
            foreach ($game['analysts'] as $id => $_) {
                $profile = $profiles->get($id);
                $level = $profile?->analyst_level ?? 0;
                if (!$profile || !in_array($level, [0, 1], true) || trim($profile->name) === '') {
                    $failures['profile'] = 'invalid analyst profile';
                    continue;
                }
                $lines["level_$level"][] = '推薦+短文 '.trim($profile->name);
            }
            foreach ($lines as $level => $names) {
                $sections[$level][] = $game['heading']."\n".implode("\n", $names);
            }
        }

        $groups = [
            'level_0' => trim((string) config('ppb_line.reminder_groups.level_0')),
            'level_1' => trim((string) config('ppb_line.reminder_groups.level_1')),
        ];
        foreach ($sections as $level => $blocks) {
            $group = $groups[$level];
            if (!LineMessaging::isGroupId($group) || $groups['level_0'] === $groups['level_1']) {
                $failures[] = "$level invalid group configuration";
                continue;
            }

            $key = $batchKey.'line:'.$level;
            $text = implode("\n\n", $blocks)."\n\n提醒您，以上人員尚未上傳!\n".$message;
            try {
                // The in-flight lock is released on failure. Only a 2xx response earns a sent marker.
                $error = Cache::lock($key.':lock', 60)->get(function () use ($key, $group, $text) {
                    if (Cache::has($key)) return null;
                    if (!$this->messaging->pushReminder($group, $text)) return 'not accepted';
                    return Cache::put($key, true, 3600) ? null : 'receipt unavailable';
                });
                if (is_string($error)) {
                    $failures[] = "$level $error";
                }
            } catch (\Throwable) {
                $failures[] = "$level delivery error";
            }
        }

        return array_values($failures);
    }
}
