<?php

declare(strict_types=1);

namespace App\Services\Ppb\Judging;

use RuntimeException;

final class PredictionFile
{
    public function check(string $path): void
    {
        $dir = dirname($path);
        if (! str_starts_with($path, '/') || ! str_ends_with($path, '.json') || ! is_dir($dir)
            || (fileperms($dir) & 0077) !== 0 || ! is_writable($dir) || file_exists($path) || is_link($path)) {
            throw new RuntimeException('output');
        }
    }

    /** Write only after the batch finishes. Exclusive create prevents accidental replacement. */
    public function save(string $path, array $batch): string
    {
        $this->check($path);
        $data = json_encode($batch, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)."\n";
        $old = umask(0077);
        try {
            $file = fopen($path, 'xb');
            if (! $file) {
                throw new RuntimeException('output');
            }
            try {
                if (fwrite($file, $data) !== strlen($data) || ! fflush($file)) {
                    throw new RuntimeException('output');
                }
            } finally {
                fclose($file);
            }
            if (! chmod($path, 0400)) {
                throw new RuntimeException('output');
            }
        } finally {
            umask($old);
        }

        return hash('sha256', $data);
    }

    public function load(string $path, string $digest): array
    {
        if (! str_starts_with($path, '/') || ! is_file($path) || is_link($path) || (fileperms($path) & 0377) !== 0) {
            throw new RuntimeException('input');
        }
        $data = file_get_contents($path);
        if (! hash_equals(hash('sha256', $data), $digest)) {
            throw new RuntimeException('digest');
        }
        $batch = json_decode($data, true, 32, JSON_THROW_ON_ERROR);
        if (empty($batch['rows']) || count(array_unique(array_column($batch['rows'], 'gid'))) !== $batch['finished']) {
            throw new RuntimeException('batch');
        }

        return $batch;
    }

    public static function describe(array $row): string
    {
        return sprintf('gid=%d lottery_no=%s pick_id=%d source=%s text_source=%s gpt_status=%s %s %s %s %s %s %s final(away-home)=%s auto=%s (%s)',
            $row['gid'], $row['lottery_no'] ?? '—', $row['pick_id'], $row['source'] ?? 'raw', $row['text_source'] ?? $row['source'] ?? 'raw', $row['gpt_status'] ?? 'not_needed', $row['kind'], $row['period'], $row['market'], $row['side'],
            $row['choice'], $row['line'], $row['score'], $row['auto'] ?? 'abstain', $row['reason']);
    }
}
