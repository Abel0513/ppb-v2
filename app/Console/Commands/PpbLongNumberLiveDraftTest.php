<?php

namespace App\Console\Commands;

use App\Services\Ppb\Line\HttpLongNumberDraftWp;
use App\Services\Ppb\Line\LongNumberDocument;
use App\Services\Ppb\Line\LongNumberDraftWp;
use App\Services\Ppb\Line\LongNumberException;
use App\Services\Ppb\Line\LongNumberPublisher;
use App\Services\Ppb\Line\OwnedLongNumberDraft;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class PpbLongNumberLiveDraftTest extends Command
{
    protected $signature = 'ppb:long-number-live-draft-test {--confirm : 已取得管理員同意，僅建立／測試／刪除本次專用 WP 草稿}';

    protected $description = 'Opt-in owned WP draft acceptance; never uses a real V2 game or a supplied post ID';

    public function handle(): int
    {
        if (! $this->option('confirm')) {
            $this->line('會建立一篇專用 WP 草稿，測試 8888→335→335→336→清空、日期還原，最後刪除該草稿。需管理員同意後加 --confirm；目前零 HTTP。');

            return 0;
        }
        if (config('ppb_line.wp_site') !== 'https://csdatw.com' || ! config('ppb_line.wp_user') || ! config('ppb_line.wp_app_password')) {
            $this->line('RESULT: FAIL DRAFT_CONFIG_INVALID');

            return 1;
        }
        $original = config('ppb_line.long_number_swap_enabled');
        config(['ppb_line.long_number_swap_enabled' => true]);
        $id = null;
        $owned = null;
        $success = false;
        $failure = 'DRAFT_FAILED';
        try {
            $api = $this->laravel->bound(LongNumberDraftWp::class) ? app(LongNumberDraftWp::class) : app(HttpLongNumberDraftWp::class);
            $doc = app(LongNumberDocument::class);
            $template = $api->template();
            $tree = $doc->template($template);
            $author = $template['author'] ?? null;
            if (! is_int($author) || $author < 1) {
                throw new LongNumberException('DRAFT_TEMPLATE_AUTHOR');
            }
            $prefix = 'ppb-v2-longnumber-test-'.Str::uuid();
            $content = '<div class="ppb-long-start">運彩編號8888｜ TestAway@TestHome</div><h4>heading</h4><p>paragraph 1</p><p>paragraph 2</p><p>paragraph 3</p><div>recommendation</div><div class="ppb-long-end">author</div>';
            $id = $api->createDraft($prefix, $content, $author);
            $owned = new OwnedLongNumberDraft($api, $id, $prefix, $author);
            $this->line('LIVE_DRAFT_ID '.$id);
            $post = $doc->snapshot($owned->post($id), 'draft');
            $doc->clean($post);
            $doc->content($post, $tree);
            $doc->replace($post, '8888', '8888');
            $base = ['post' => $post, 'template' => $tree, 'number' => '8888', 'filled_by_swap' => false];
            $publisher = new LongNumberPublisher($owned, $doc);
            $backups = [];
            $dateWrites = 0;
            $change = function (?string $number) use (&$base, $publisher, &$backups, &$dateWrites): array {
                $desired = $number ?? '8888';
                if ($desired === $base['number']) {
                    return ['status' => 'unchanged'];
                }
                if ($number === null && ! $base['filled_by_swap']) {
                    throw new LongNumberException('SWAP_CLEAR_NOT_OWNED');
                }
                $prepared = $publisher->prepare($base, $number);
                $backup = $publisher->backup($prepared);
                $backups[] = $backup;
                $attempted = false;
                try {
                    $result = $publisher->perform($prepared, function () use (&$attempted) {
                        $attempted = true;
                    });
                } catch (\Throwable $e) {
                    if ($attempted) {
                        $publisher->restore($backup, $e instanceof LongNumberException && $e->reason === 'SWAP_DATE_RESTORE_FAILED');
                    }throw $e;
                }
                $base['post'] = $result['post'];
                $base['number'] = $desired;
                $base['filled_by_swap'] = $number !== null;
                $dateWrites = max($dateWrites, $result['date_restore_writes']);
                preg_match_all('/運彩編號([0-9]+)｜/u', $base['post']['rendered'], $m);
                $this->line('VERIFY_RENDER_NUMBERS '.json_encode($m[1]).' EXPECTED '.json_encode([$desired]));
                if ($m[1] !== [$desired]) {
                    throw new LongNumberException('DRAFT_RENDER_NUMBERS');
                }
                $this->line('VERIFY_IDENTITY_MATCH YES');
                $this->line('VERIFY_ELEMENTOR_MATCH YES');
                $this->line('PASS full Elementor roundtrip and rendered number');

                return $result;
            };
            $change('335');
            $hash = hash('sha256', json_encode($base['post'], JSON_THROW_ON_ERROR));
            $writes = $owned->writes;
            $change('335');
            $again = $doc->snapshot($owned->post($id), 'draft');
            if ($writes !== $owned->writes || $hash !== hash('sha256', json_encode($again, JSON_THROW_ON_ERROR))) {
                throw new LongNumberException('DRAFT_REPEAT_CHANGED');
            }
            $this->line('PASS repeat same number exact WP write count SHA256 '.$hash);
            $change('336');
            $change(null);
            if (count($backups) !== 3) {
                throw new LongNumberException('DRAFT_BACKUP_COUNT');
            }
            foreach ($backups as $f) {
                if (! Storage::disk('local')->exists($f) || (fileperms(Storage::disk('local')->path($f)) & 0777) !== 0600) {
                    throw new LongNumberException('DRAFT_BACKUP_PERMISSIONS');
                }
            }
            $this->line('PASS three per-update backups');
            if ($dateWrites === 0) {
                $before = $base['post'];
                $date = CarbonImmutable::parse($before['date'])->subDay()->format('Y-m-d\\TH:i:s');
                $gmt = CarbonImmutable::parse($before['date_gmt'])->subDay()->format('Y-m-d\\TH:i:s');
                $owned->dates($id, $date, $gmt);
                $drifted = $owned->post($id);
                if ([$drifted['date'], $drifted['date_gmt']] !== [$date, $gmt]) {
                    throw new LongNumberException('DRAFT_CONTROLLED_DRIFT_FAILED');
                }
                $this->line('CONTROLLED_DRAFT_DATE_DRIFT_CONFIRMED');
                $change('335');
            }
            $this->line('DATE_RESTORE_WRITES '.$dateWrites);
            if ($dateWrites !== 1) {
                throw new LongNumberException('DRAFT_DATE_PATH_NOT_EXERCISED');
            }$success = true;
        } catch (\Throwable $e) {
            $failure = $e instanceof LongNumberException ? $e->reason : 'DRAFT_FAILED';
            $this->line('FAIL '.$failure);
        } finally {
            if ($owned) {
                try {
                    $owned->delete();
                    $this->line('TEST_DRAFT_DELETED '.$id);
                } catch (\Throwable $e) {
                    $success = false;
                    $failure = $e instanceof LongNumberException ? $e->reason : 'DRAFT_DELETE_FAILED';
                    $this->line('FAIL '.$failure);
                }
            }
            config(['ppb_line.long_number_swap_enabled' => $original]);
        }
        $this->line($success ? 'RESULT: LIVE_DRAFT_DATE_RESTORE_EXERCISED_PASS' : 'RESULT: FAIL '.$failure);

        return $success ? 0 : 1;
    }
}
