<?php

namespace App\Services\Ppb\Line;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** The same byte-only WP operation is used by the DB coordinator and the isolated draft test. */
class LongNumberPublisher
{
    public function __construct(private LongNumberWp $wp, private LongNumberDocument $doc) {}

    public function prepare(array $base, ?string $number, ?string $gameTime = null): array
    {
        $old = $this->doc->number($base['number']);
        $desired = $this->doc->number($number ?? '');
        $before = $this->doc->snapshot($this->wp->post($base['post']['id']), $base['post']['status']);
        $this->doc->clean($before);
        $template = $this->doc->template($this->wp->template());
        if ($template !== $base['template']) {
            throw new LongNumberException('SWAP_MANUAL_LAYOUT');
        }
        $this->doc->content($before, $template);
        $expected = $this->doc->replace($base['post'], $old, $desired, gameTime: $gameTime);
        $noop = $this->doc->matches($before, $expected, false);
        if (! $this->doc->matches($before, $base['post'], false) && ! $noop) {
            throw new LongNumberException('SWAP_MANUAL_CONTENT');
        }
        $after = $this->doc->replace($before, $old, $desired, gameTime: $gameTime);
        $this->doc->verifyNumber($after, $desired);

        return compact('before', 'after', 'base', 'template', 'number', 'noop', 'desired');
    }

    /** WPF:828-844 / LNR:26-48: current verified document, not a V2-only baseline. */
    public function prepareCurrent(int $id, int $author, ?string $link, ?string $oldNumber, ?string $number, ?string $gameTime = null): array
    {
        $before = $this->doc->snapshot($this->wp->post($id));
        if ($before['id'] !== $id || $before['author'] !== $author || ($link !== null && rtrim($before['link'], '/') !== rtrim($link, '/'))) {
            throw new LongNumberException('SWAP_POST_IDENTITY');
        }
        $this->doc->clean($before);
        $template = $this->doc->template($this->wp->template());
        $this->doc->content($before, $template);
        $desired = $this->doc->number($number ?? '');
        $after = $this->doc->replace($before, $oldNumber ?? '', $desired, true, $gameTime);
        $this->doc->verifyNumber($after, $desired);
        $noop = $this->doc->matches($before, $after);
        $base = ['post' => $before, 'template' => $template, 'number' => $this->doc->number($oldNumber ?? '')];

        return compact('before', 'after', 'template', 'desired', 'noop', 'base');
    }

    public function backup(array $prepared): string
    {
        $path = 'long-number-backups/'.now()->format('Ymd-His-u').'-'.Str::uuid().'.json';
        $saved = ['before' => $prepared['before'], 'base' => $prepared['base']];
        if (($prepared['before']['raw'] ?? '') !== '') {
            $saved['expected_raw'] = $prepared['after']['raw'];
            $saved['expected_hash'] = $this->doc->fingerprint($prepared['after']);
        }
        $this->privateFile($path, json_encode($saved, JSON_THROW_ON_ERROR));
        $disk = Storage::disk('local');
        $files = array_values(array_diff($disk->files('long-number-backups'), [$path]));
        sort($files, SORT_STRING);
        foreach (array_slice($files, 0, max(0, count($files) - 29)) as $file) {
            if (! $disk->delete($file)) {
                throw new LongNumberException('SWAP_BACKUP_FAILED');
            }
        }

        if (! $disk->exists($path)) {
            throw new LongNumberException('SWAP_BACKUP_FAILED');
        }

        return $path;
    }

    public function privateFile(string $path, string $bytes): void
    {
        try {
            $disk = Storage::disk('local');
            if (! $disk->put($path, $bytes, ['visibility' => 'private']) || ! hash_equals(hash('sha256', $bytes), hash('sha256', $disk->get($path)))) {
                throw new \RuntimeException;
            }
        } catch (\Throwable $e) {
            throw new LongNumberException('SWAP_BACKUP_FAILED');
        }
    }

    /** Clone may have already mirrored the HTML. Never overwrite an unexpected third version. */
    private function writeDocument(array $before, array $after, array $template, ?callable $beforeSend = null): array
    {
        $id = $after['id'];
        $actual = $before;
        $intermediate = array_replace($after, ['raw' => $before['raw']]);
        if (!$this->doc->matches($before, $intermediate, false)) {
            if ($beforeSend) $beforeSend();
            $this->wp->push($id, $before, $this->doc->content($after, $template), $after['title']);
            $actual = $this->doc->snapshot($this->wp->post($id), $after['status']);
        }
        if ($actual['raw'] !== $after['raw']) {
            if ($before['raw'] === '' || $actual['raw'] !== $before['raw'] ||
                !$this->doc->matches($actual, $intermediate, false)) {
                throw new LongNumberException('SWAP_RAW_CONTENT');
            }
            if ($beforeSend) $beforeSend();
            $this->wp->rawContent($id, $after['raw']);
            $actual = $this->doc->snapshot($this->wp->post($id), $after['status']);
        }

        return $actual;
    }

    public function perform(array $prepared, ?callable $beforeSend = null): array
    {
        if (DB::transactionLevel() !== 0) {
            throw new LongNumberException('SWAP_IN_TRANSACTION');
        }
        ['before' => $before,'after' => $after,'template' => $template] = $prepared;
        $latest = $this->doc->snapshot($this->wp->post($before['id']), $before['status']);
        if (! $this->doc->matches($latest, $before) || $this->doc->template($this->wp->template()) !== $template) {
            throw new LongNumberException('SWAP_PREWRITE_CHANGED');
        }
        if ($prepared['noop']) {
            return ['post' => $latest, 'date_restore_writes' => 0];
        }
        $actual = $this->writeDocument($before, $after, $template, $beforeSend);
        $dateWrites = 0;
        if ([$actual['date'], $actual['date_gmt']] !== [$before['date'], $before['date_gmt']]) {
            try {
                $this->wp->dates($before['id'], $before['date'], $before['date_gmt']);
                $dateWrites++;
                $actual = $this->doc->snapshot($this->wp->post($before['id']), $before['status']);
                if ([$actual['date'], $actual['date_gmt']] !== [$before['date'], $before['date_gmt']]) {
                    throw new \RuntimeException;
                }
            } catch (\Throwable $e) {
                throw new LongNumberException('SWAP_DATE_RESTORE_FAILED');
            }
        }
        $this->doc->clean($actual);
        $this->doc->verifyNumber($actual, $prepared['desired']);
        if (! $this->doc->matches($actual, $after)) {
            throw new LongNumberException('SWAP_VERIFY_FAILED');
        }

        return ['post' => $actual, 'date_restore_writes' => $dateWrites];
    }

    public function restore(string $backup, bool $skipDates = false): bool
    {
        try {
            $saved = json_decode(Storage::disk('local')->get($backup), true, 128, JSON_THROW_ON_ERROR);
            $original = $saved['before'];
            if ($original['raw'] !== '') {
                $current = $this->doc->snapshot($this->wp->post($original['id']), $original['status']);
                if (!in_array($current['raw'], [$original['raw'], $saved['expected_raw']], true)) return false;
                $expected = array_replace($current, ['raw' => $saved['expected_raw']]);
                if (!$this->doc->matches($current, $original, false)
                    && !hash_equals($saved['expected_hash'], $this->doc->fingerprint($expected))) return false;
                $rest = $this->writeDocument($current, $original, $saved['base']['template']);
            } else {
                $this->wp->push($original['id'], $original, $this->doc->content($original, $saved['base']['template']), $original['title']);
                $rest = $this->doc->snapshot($this->wp->post($original['id']), $original['status']);
            }
            if (! $skipDates && [$rest['date'], $rest['date_gmt']] !== [$original['date'], $original['date_gmt']]) {
                $this->wp->dates($original['id'], $original['date'], $original['date_gmt']);
                $rest = $this->doc->snapshot($this->wp->post($original['id']), $original['status']);
            }

            return $this->doc->matches($rest, $original);
        } catch (\Throwable $e) {
            return false;
        }
    }
}
