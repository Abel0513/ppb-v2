<?php

namespace App\Console\Commands;

use App\Services\Ppb\PublicPages\RankingSnapshots;
use App\Services\Ppb\PublicPages\WordPressRanking;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Console\Output\OutputInterface;

final class PpbSyncAnalystRanking extends Command
{
    protected $signature = 'ppb:sync-analyst-ranking
        {--month= : YYYY-MM, defaults to yesterday in Taipei}
        {--restore= : Replay last-success, previous or pending}
        {--dry-run : Print local entries without any WordPress calls}';

    protected $description = 'Replace the WordPress analyst ranking from V2 results';

    public function handle(WordPressRanking $ranking, RankingSnapshots $snapshots): int
    {
        $restore = $this->option('restore');
        if ($restore !== null && ($this->option('month') !== null || ! in_array($restore, ['last-success', 'previous', 'pending'], true))) {
            $this->error('Use --restore=last-success|previous|pending without --month.');

            return self::INVALID;
        }
        $month = $this->option('month') ?? now('Asia/Taipei')->subDay()->format('Y-m');
        if (! preg_match('/^[1-9][0-9]{3}-(0[1-9]|1[0-2])$/D', $month)) {
            $this->error('Invalid --month. Expected YYYY-MM.');

            return self::INVALID;
        }

        $dry = $this->option('dry-run');
        $site = rtrim((string) config('ppb_line.wp_site'), '/');
        if (! $dry && (! app()->environment('production') || config('app.env') !== 'production'
            || config('ppb_line.mode') !== 'production' || ! config('ppb_line.wp_publish_enabled')
            || $site !== 'https://csdatw.com' || trim((string) config('ppb_line.wp_user')) === ''
            || trim((string) config('ppb_line.wp_app_password')) === '')) {
            $this->error('WP ranking blocked: check production environment, publish settings, site and credentials.');

            return self::FAILURE;
        }

        // Every month replaces the same remote list, so the lock must span all months.
        $lock = $dry ? null : Cache::lock('ppb:wp:analyst-ranking', 3600);
        if ($lock && ! $lock->get()) {
            $this->error('WP ranking sync already running.');

            return self::FAILURE;
        }

        $stage = 'prepare';
        try {
            try {
                $copies = ($restore || ! $dry) ? $snapshots->read() : [];
                if ($restore) {
                    if (! isset($copies[$restore])) {
                        $this->error("Snapshot $restore unavailable. WordPress untouched.");

                        return self::FAILURE;
                    }
                    $month = $copies[$restore]['month'];
                    $entries = $copies[$restore]['entries'];
                } else {
                    $entries = $ranking->entries($month);
                }
                $json = json_encode(array_values($entries), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            } catch (\Throwable $error) {
                $this->error('Cannot prepare local ranking or read snapshots ('.get_class($error).'). WordPress untouched.');

                return self::FAILURE;
            }
            if (! $entries) {
                $this->error('Empty analyst roster. WordPress untouched.');

                return self::FAILURE;
            }
            $this->info("month=$month entries=".count($entries));
            if ($dry) {
                $this->output->writeln($json, OutputInterface::OUTPUT_RAW);

                return self::SUCCESS;
            }

            $candidate = ['month' => $month, 'entries' => $entries, 'count' => count($entries)];
            // Restoring an older success must not discard a failed batch awaiting recovery.
            if (! $restore) {
                $copies['pending'] = $candidate;
            }
            $stage = 'save-before-delete';
            $snapshots->save($copies);
            $stage = 'replace-remote';
            $base = $site.'/wp-json/yl/v1/';
            if (! $this->post($base.'delete-analyst-entries', [])) {
                return self::FAILURE;
            }
            $added = $failed = 0;
            foreach ($entries as $id => $entry) {
                if ($this->post($base.'add-analyst', $entry, $id)) {
                    $added++;
                } else {
                    $failed++;
                    break;
                }
            }
            $this->info("added=$added failed=$failed");
            $expected = $candidate['count'];
            if ($failed || $added !== $expected) {
                $this->error("WP ranking incomplete: expected=$expected confirmed=$added. Check --restore=last-success or --restore=pending.");

                return self::FAILURE;
            }
            if (isset($copies['last-success']) && $copies['last-success'] !== $candidate) {
                $copies['previous'] = $copies['last-success'];
            }
            $stage = 'save-after-replacement';
            $copies['last-success'] = $candidate;
            $snapshots->save($copies);

            return self::SUCCESS;
        } catch (\Throwable $error) {
            $this->error('WP ranking failed at '.$stage.' ('.get_class($error).'). Check storage and remote state.');

            return self::FAILURE;
        } finally {
            $lock?->release();
        }
    }

    private function post(string $url, array $payload, ?int $analystId = null): bool
    {
        $operation = $analystId === null ? 'delete' : "add analyst_id=$analystId";
        try {
            $response = Http::withBasicAuth(config('ppb_line.wp_user'), config('ppb_line.wp_app_password'))
                ->asJson()->withoutRedirecting()->connectTimeout(5)->timeout(20)->post($url, $payload);
            $body = $response->json();
            $deleting = $analystId === null;
            $ok = ($response->ok() || (! $deleting && $response->created()))
                && $this->confirmed($body, $deleting);
        } catch (\Throwable) {
            // Do not print credentials, payloads, raw exception messages or WP responses.
            $this->error("WP $operation failed: transport error");

            return false;
        }

        if (! $ok) {
            $detail = $response->successful() ? '（未確認操作成功，已停止同步）' : '';
            $this->error("WP $operation failed: HTTP ".$response->status().$detail);

            return false;
        }
        $this->info("WP $operation OK");

        return true;
    }

    private function confirmed(mixed $body, bool $deleting): bool
    {
        if (! is_array($body)) return false;
        foreach (['error', 'errors'] as $field) {
            if (! in_array($body[$field] ?? null, [null, false, '', []], true)) return false;
        }

        // Every supplied indicator must agree. Never coerce strings such as "false".
        $confirmed = false;
        foreach (['success', 'ok', 'status'] as $field) {
            if (! array_key_exists($field, $body)) continue;
            $allowed = $field === 'status' ? ['ok', 'success'] : [true];
            if (! in_array($body[$field], $allowed, true)) return false;
            $confirmed = true;
        }

        if ($confirmed) return true;

        // The yl plugin also reports success through the operation-specific result alone.
        if ($deleting) {
            return is_int($body['deleted'] ?? null) && $body['deleted'] >= 0;
        }

        $id = $body['entry_id'] ?? null;

        return (is_int($id) && $id > 0)
            || (is_string($id) && preg_match('/^0*[1-9][0-9]*$/D', $id) === 1);
    }
}
