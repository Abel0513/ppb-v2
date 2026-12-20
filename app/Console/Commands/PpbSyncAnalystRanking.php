<?php

namespace App\Console\Commands;

use App\Services\Ppb\PublicPages\WordPressRanking;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Console\Output\OutputInterface;

final class PpbSyncAnalystRanking extends Command
{
    protected $signature = 'ppb:sync-analyst-ranking
        {--month= : YYYY-MM, defaults to yesterday in Taipei}
        {--dry-run : Print local entries without any WordPress calls}';

    protected $description = 'Replace the WordPress analyst ranking from V2 results';

    public function handle(WordPressRanking $ranking): int
    {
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

        try {
            try {
                $entries = $ranking->entries($month);
                $json = json_encode(array_values($entries), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            } catch (\Throwable $error) {
                $this->error('Cannot prepare local ranking ('.get_class($error).'). WordPress untouched.');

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

            $base = $site.'/wp-json/yl/v1/';
            if (! $this->post($base.'delete-analyst-entries', [])) {
                return self::FAILURE;
            }
            $failed = 0;
            foreach ($entries as $id => $entry) {
                if (! $this->post($base.'add-analyst', $entry, $id)) {
                    $failed++;
                }
            }
            $this->info('added='.(count($entries) - $failed)." failed=$failed");

            return $failed ? self::FAILURE : self::SUCCESS;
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
            $ok = ($analystId === null ? $response->ok() : $response->successful())
                && $response->json() !== false && $response->json('success') !== false && $response->json('ok') !== false;
        } catch (\Throwable) {
            // Do not print credentials, payloads, raw exception messages or WP responses.
            $this->error("WP $operation failed: transport error");

            return false;
        }

        if (! $ok) {
            $this->error("WP $operation failed: HTTP ".$response->status());

            return false;
        }
        $this->info("WP $operation OK");

        return true;
    }
}
