<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\{DB, Http};
use Symfony\Component\Console\Output\OutputInterface;

final class MapWpAuthors extends Command
{
    protected $signature = 'ppb:map-wp-authors {--analyst= : 僅此 V2 分析師 ID}
        {--profiles= : 舊站唯讀匯出的 JSON 陣列，每筆含 id、author_id} {--dry-run} {--apply}';

    protected $description = '核對舊站與 WordPress 作者，僅補 V2 缺少的作者 ID';

    public function handle(): int
    {
        $only = $this->option('analyst');
        $apply = $this->option('apply');
        if (($apply && $this->option('dry-run')) || ($only !== null && !preg_match('/^[1-9][0-9]*$/D', $only))) {
            return self::INVALID;
        }
        try {
            $legacy = $this->profiles();
            $users = $this->authors();
        } catch (\Throwable) {
            $this->error('舊站 JSON 或 WP 作者清單無法完整核對，未寫入。請確認檔案、WP 設定及列出使用者權限。');
            return self::FAILURE;
        }

        $this->info($apply ? '套用至 V2' : '預覽，不寫入');
        $lines = DB::transaction(function () use ($apply, $only, $legacy, $users) {
            $people = DB::table('ppb_analysts')->orderBy('id')->when($apply, fn ($q) => $q->lockForUpdate())->get();
            $links = $legacy ? DB::table('ppb_legacy_analyst_links')->when($apply, fn ($q) => $q->lockForUpdate())->get() : collect();
            $names = $owners = [];
            foreach ($people as $person) {
                foreach ([$person->name, $person->display_name] as $name) {
                    $key = $this->nameKey((string) $name);
                    if ($key !== '') $names[$key][$person->id] = true;
                }
                if ($person->author_id > 0) $owners[$person->author_id][] = $person->id;
            }
            $proposals = [];
            foreach ($people as $person) {
                if ($person->status !== 'active' || $person->author_id > 0) continue;
                $ids = $links->where('analyst_id', $person->id)->pluck('legacy_analyst_id');
                $old = $legacy[$ids->first()] ?? null;
                $matches = [];
                $slugs = [];
                foreach ($users as $id => $user) {
                    if (isset($names[$user['name']][$person->id])) $matches[] = $id;
                    if (isset($names[$user['slug']][$person->id])) $slugs[] = $id;
                }
                $id = $old ?: (count($matches) === 1 ? $matches[0] : null);
                $reason = $old ? '舊站 pay_analyst_profiles.id='.$ids->first().' 的 author_id，WP 作者存在' : 'WP 顯示名稱與 V2 姓名或顯示名稱唯一相符（忽略空白、英文字母大小寫與括號全半形）';
                if ($id && count(array_keys($legacy, $id, true)) > ($old ? 1 : 0)) {
                    $reason = "WP 作者 $id 已對應其他舊站人員";
                    $id = null;
                } elseif ($ids->count() > 1 || ($ids->count() && $links->where('legacy_analyst_id', $ids->first())->count() !== 1)) {
                    $reason = '舊站身分對照有歧義';
                    $id = null;
                } elseif ($old && (!isset($users[$old]) || array_diff($matches, [$old]))) {
                    $reason = "舊站作者 $old 不在 WP 作者清單或與姓名比對衝突";
                    $id = null;
                } elseif (!$id || array_diff($slugs, [$id])) {
                    // A URL slug alone is not proof of identity, even when unique.
                    $candidates = array_unique(array_merge($matches, $slugs, $old ? [$old] : []));
                    $reason = !$candidates ? '無明確對應' : ((!$matches && !$old ? '僅 slug 相符' : 'WP 同名或對照衝突')
                        .'，請人工核對 WP ID '.implode(',', $candidates));
                    $id = null;
                } elseif (array_diff_key(($names[$users[$id]['name']] ?? []) + ($names[$users[$id]['slug']] ?? []), [$person->id => true])) {
                    $reason = "WP 作者 $id 與其他分析師同名";
                    $id = null;
                }
                if ($id) $owners[$id][] = $person->id;
                $proposals[] = [$person, $id, $reason];
            }
            $lines = [];
            foreach ($proposals as [$person, $id, $reason]) {
                if ($only !== null && (string) $person->id !== $only) continue;
                if ($id && count($owners[$id]) !== 1) {
                    $reason = "WP 作者 $id 已綁定或多人共用";
                    $id = null;
                }
                if ($apply && $id) {
                    DB::table('ppb_analysts')->where('id', $person->id)
                        ->where(fn ($q) => $q->whereNull('author_id')->orWhere('author_id', '<=', 0))
                        ->update(['author_id' => $id]);
                }
                $lines[] = "$person->id $person->name WP=".($id ?: '略過')." $reason";
            }
            return $lines;
        });
        $this->output->writeln($lines ?: ['沒有符合條件的待補分析師。'], OutputInterface::OUTPUT_RAW);
        return self::SUCCESS;
    }

    private function profiles(): array
    {
        $file = $this->option('profiles');
        if ($file === null) return [];
        if (!stream_is_local($file) || !is_file($file)) throw new \RuntimeException;
        $rows = json_decode(file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
        if (!array_is_list($rows) || !$rows) throw new \RuntimeException;
        $out = [];
        foreach ($rows as $row) {
            if (!is_int($row['id'] ?? null) || $row['id'] < 1 || array_key_exists($row['id'], $out)
                || !array_key_exists('author_id', $row) || ($row['author_id'] !== null &&
                    (!is_int($row['author_id']) || $row['author_id'] < 0))) throw new \RuntimeException;
            $out[$row['id']] = $row['author_id'];
        }
        return $out;
    }

    private function nameKey(string $name): string
    {
        $name = strtr($name, ['（' => '(', '）' => ')']);
        return strtolower(preg_replace('/[\s\p{Z}]+/u', '', $name));
    }

    private function authors(): array
    {
        if (config('ppb_line.wp_site') !== 'https://csdatw.com' || !config('ppb_line.wp_user')
            || !config('ppb_line.wp_app_password')) throw new \RuntimeException;
        $users = [];
        for ($page = 1; ; $page++) {
            $res = Http::withBasicAuth(config('ppb_line.wp_user'), config('ppb_line.wp_app_password'))
                ->withoutRedirecting()->timeout(15)->get('https://csdatw.com/wp-json/wp/v2/users', [
                    'context' => 'edit', 'who' => 'authors', '_fields' => 'id,name,slug',
                    'orderby' => 'id', 'order' => 'asc', 'per_page' => 100, 'page' => $page,
                ]);
            $total ??= (int) $res->header('X-WP-Total');
            $rows = $res->json();
            if (!$res->ok() || !$rows || !array_is_list($rows) || $total !== (int) $res->header('X-WP-Total')
                || (int) $res->header('X-WP-TotalPages') !== (int) ceil($total / 100)) throw new \RuntimeException;
            foreach ($rows as $row) {
                $id = $row['id'] ?? null;
                if (!is_int($id) || $id < 1 || isset($users[$id]) || !is_string($row['name'] ?? null)) throw new \RuntimeException;
                $users[$id] = [
                    'name' => $this->nameKey($row['name']),
                    'slug' => $this->nameKey(rawurldecode($row['slug'] ?? '')),
                ];
            }
            if ($page >= ceil($total / 100)) break;
        }
        if (count($users) !== $total) throw new \RuntimeException;
        return $users;
    }
}
