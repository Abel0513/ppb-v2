<?php

namespace App\Services\Ppb\Line;

use App\Models\PpbAnalyst;
use Illuminate\Support\Facades\Cache;

final class DeadlineReminders
{
    private const LIMIT = 4800;

    private function units(string $text): int
    {
        // LINE counts supplementary characters (including emoji) as two UTF-16 units.
        return intdiv(strlen(mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')), 2);
    }

    /** Keep games together. Only split a single oversized game if it cannot fit even by itself. */
    private function chunks(array $blocks, string $footer): iterable
    {
        $limit = self::LIMIT - $this->units($footer);
        if ($limit < 2) throw new \LengthException('提醒文字過長。');
        $chunk = [];
        $used = 0;
        foreach ($blocks as $id => $block) {
            $size = $this->units($block);
            if ($chunk && $used + 2 + $size > $limit) {
                yield $chunk;
                $chunk = [];
                $used = 0;
            }
            if ($size > $limit) {
                // At most two units per Unicode code point. Stable keys allow partial retries.
                foreach (mb_str_split($block, intdiv($limit, 2), 'UTF-8') as $part => $text) {
                    yield ["$id:$part" => $text];
                }
                continue;
            }
            $used += ($chunk ? 2 : 0) + $size;
            $chunk[$id] = $block;
        }
        if ($chunk) yield $chunk;
    }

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
                $error = Cache::lock($key.':lock', 1800)->get(function () use ($key, $group, $blocks, $message) {
                    $sent = Cache::get($key, []);
                    if ($sent === true) {
                        return null;
                    } // Previous release used a batch-wide marker.
                    $footer = "\n\n提醒您，以上人員尚未上傳!\n".$message;
                    foreach ($this->chunks($blocks, $footer) as $chunk) {
                        $pending = array_diff_key($chunk, $sent);
                        if (! $pending) continue;
                        if (! $this->messaging->pushReminder($group, implode("\n\n", $pending).$footer)) {
                            return '發送未獲受理';
                        }
                        $sent += array_fill_keys(array_keys($pending), true);
                        if (! Cache::put($key, $sent, 86400)) return '發送紀錄寫入失敗';
                    }

                    return null;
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
