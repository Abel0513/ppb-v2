<?php

namespace App\Services\Ppb\Line;

use App\Models\PpbAnalyst;
use App\Models\PpbAssignment;
use App\Models\PpbGame;
use App\Services\Ppb\ScheduleManager;
use App\Services\Ppb\VerifiedWpRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Guarded number-only saga: local claim -> one WP write -> verified finalize or one compensation. */
class LongNumberSwap
{
    public function __construct(private LongNumberWp $wp, private LongNumberDocument $doc) {}

    private function ready(): bool
    {
        return config('ppb_line.long_number_swap_enabled') && config('ppb_line.enabled') && config('ppb_line.mode') === 'production'
            && config('ppb_line.wp_publish_enabled') && app(LinePolicy::class)->ready();
    }

    private function path(int $id): string
    {
        return 'long-number-baselines/'.$id.'.json';
    }

    private function read(int $id): array
    {
        try {
            $r = json_decode(Storage::disk('local')->get($this->path($id)), true, 128, JSON_THROW_ON_ERROR);
            $data = $r['data'];
            if (! hash_equals(hash_hmac('sha256', json_encode($data, JSON_THROW_ON_ERROR), (string) config('app.key')), $r['mac'])) {
                throw new \RuntimeException;
            }

            return $data;
        } catch (\Throwable $e) {
            throw new LongNumberException('SWAP_BASELINE_MISSING');
        }
    }

    private function save(array $data): void
    {
        $json = json_encode(['data' => $data, 'mac' => hash_hmac('sha256', json_encode($data, JSON_THROW_ON_ERROR), (string) config('app.key'))], JSON_THROW_ON_ERROR);
        $this->file($this->path($data['post']['id']), $json);
    }

    private function file(string $path, string $bytes): void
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

    /** Called only with this adapter's just-verified original publication, never a user-supplied post. */
    public function remember(PpbGame $game, int $assignment, array $verified, string $content, string $title): void
    {
        if (! $this->ready()) {
            return;
        }
        try {
            if (DB::transactionLevel() !== 0) {
                throw new LongNumberException('SWAP_IN_TRANSACTION');
            }
            $post = $this->doc->snapshot($verified);
            $tree = $this->doc->template($this->wp->template());
            $this->doc->clean($post);
            $a = PpbAssignment::findOrFail($assignment);
            $state = DB::table('ppb_line_manuscript_states')->where('assignment_id', $assignment)->first();
            if ($a->kind !== 'long' || (int) $a->game_id !== $game->id || $state?->wp_status !== 'published' || (int) $state?->wp_post_id !== $post['id']
                || $title !== $post['title'] || $this->doc->content($post, $tree) !== $content) {
                throw new LongNumberException('SWAP_BASELINE_UNPROVEN');
            }
            $this->save(['game_id' => $game->id, 'assignment_id' => $assignment, 'post' => $post, 'template' => $tree, 'number' => $game->lotteryNumber() ?? '8888', 'filled_by_swap' => false]);
        } catch (\Throwable $e) {
            LineAudit::event($game->id, 'line.number_baseline_blocked', ['code' => $e instanceof LongNumberException ? $e->reason : 'SWAP_BASELINE_UNPROVEN']);
        }
    }

    public function canClear(PpbGame $game): bool
    {
        if (! $this->ready() || $game->status !== 'scheduled' || $game->lotteryNumber() === null || $game->hasUnresolvedWp()) {
            return false;
        }
        try {
            $states = DB::table('ppb_line_manuscript_states as s')->join('ppb_assignments as a', 'a.id', '=', 's.assignment_id')->where('a.game_id', $game->id)->where('a.kind', 'long')->where('s.wp_status', 'published')->whereNotNull('s.wp_post_id')->get(['s.wp_post_id', 's.assignment_id']);
            if ($states->count() !== 1) {
                return false;
            }
            $base = $this->read((int) $states[0]->wp_post_id);

            return $base['game_id'] === $game->id && $base['assignment_id'] === (int) $states[0]->assignment_id && $base['filled_by_swap'] === true && $base['number'] === $game->lotteryNumber();
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function reject(string $code): never
    {
        $messages = ['SWAP_BASELINE_MISSING' => '缺少可信的上次發布版面基線，請先人工核對。', 'SWAP_RAW_CONTENT' => 'WP 文章有非 Elementor 原始內容，禁止替換編號。',
            'SWAP_MANUAL_LAYOUT' => 'WP 版面或模板已變更，禁止替換編號。', 'SWAP_MANUAL_CONTENT' => 'WP 內容與上次發布雜湊不同，禁止替換編號。',
            'SWAP_NUMBER_INVALID' => '編號須為最多255位數字，不能含空白、HTML 或 8888。', 'SWAP_RESTORE_UNCERTAIN' => '更新結果待人工核對，已封鎖自動重送。'];
        throw ValidationException::withMessages(['lottery_no' => ($messages[$code] ?? '編號更新已封鎖，請人工核對。').' ['.$code.']']);
    }

    public function change(PpbGame $hint, ?string $number, array $fields, array $slots, string $version): array
    {
        $old = $hint->lotteryNumber();
        if ($number === $old) {
            return ['status' => 'unchanged'];
        }
        $job = null;
        $base = null;
        $before = null;
        $attempted = false;
        $dateFailed = false;
        $backup = null;
        try {
            if (! $this->ready()) {
                throw new LongNumberException('SWAP_UNAVAILABLE');
            }
            if (DB::transactionLevel() !== 0) {
                throw new LongNumberException('SWAP_IN_TRANSACTION');
            }
            $this->doc->number($number);
            if (DB::table('ppb_line_manuscript_states as s')->join('ppb_assignments as a', 'a.id', '=', 's.assignment_id')->where('a.game_id', $hint->id)->whereIn('s.wp_status', ['processing', 'uncertain'])->exists()) {
                throw new LongNumberException('SWAP_PUBLICATION_BUSY');
            }
            if ($number !== null && ! app(LineOperations::class)->canFillLotteryNumber($hint)) {
                throw new LongNumberException('SWAP_NUMBER_NOT_PLACEHOLDER');
            }
            if ($number === null && ! $this->canClear($hint)) {
                throw new LongNumberException('SWAP_CLEAR_NOT_OWNED');
            }
            $states = DB::table('ppb_line_manuscript_states as s')->join('ppb_assignments as a', 'a.id', '=', 's.assignment_id')->where('a.game_id', $hint->id)->where('a.kind', 'long')->where('a.status', 'active')->get(['s.*']);
            if ($states->count() !== 1 || $states[0]->wp_status !== 'published' || ! $states[0]->wp_post_id) {
                throw new LongNumberException('SWAP_PUBLICATION_BUSY');
            }
            $state = $states[0];
            $base = $this->read((int) $state->wp_post_id);
            if ($base['game_id'] !== $hint->id || $base['assignment_id'] !== (int) $state->assignment_id || $base['number'] !== ($old ?? '8888')) {
                throw new LongNumberException('SWAP_NUMBER_MISMATCH');
            }
            $before = $this->doc->snapshot($this->wp->post((int) $state->wp_post_id));
            $this->doc->clean($before);
            $template = $this->doc->template($this->wp->template());
            if ($template !== $base['template']) {
                throw new LongNumberException('SWAP_MANUAL_LAYOUT');
            }
            $this->doc->content($before, $template);
            if (! hash_equals($this->doc->fingerprint($base['post']), $this->doc->fingerprint($before))) {
                throw new LongNumberException('SWAP_MANUAL_CONTENT');
            }
            $after = $this->doc->replace($before, $old ?? '8888', $number ?? '8888');
            $content = $this->doc->content($after, $template);
            $backup = 'long-number-backups/'.now()->format('Ymd-His-u').'-'.Str::uuid().'.json';
            $this->file($backup, json_encode(['before' => $before, 'base' => $base], JSON_THROW_ON_ERROR));
            $this->prune();
            $job = DB::transaction(function () use ($hint, $fields, $slots, $version, $number, $state, $base) {
                app(ScheduleManager::class)->update($hint, array_replace($fields, ['lottery_no' => $number]), $slots, $version, true);
                $a = PpbAssignment::whereKey($state->assignment_id)->lockForUpdate()->firstOrFail();
                $s = DB::table('ppb_line_manuscript_states')->where('assignment_id', $a->id)->lockForUpdate()->sole();
                if ($s->wp_status !== 'pending' || (int) $s->wp_post_id !== $base['post']['id']) {
                    throw new LongNumberException('SWAP_CLAIM_CHANGED');
                }
                $author = PpbAnalyst::whereKey($a->current_analyst_id)->where('status', 'active')->first();
                if (! $author || ! app(LinePolicy::class)->allowed($author->id) || (int) $author->author_id !== $base['post']['author']) {
                    throw new LongNumberException('SWAP_AUTHOR_CHANGED');
                }
                $request = (string) Str::uuid();
                DB::table('ppb_line_manuscript_states')->where('assignment_id', $a->id)->update(['wp_status' => 'processing', 'wp_request_id' => $request, 'updated_at' => now()]);
                DB::table('ppb_publications')->insert(['game_id' => $hint->id, 'wp_site' => 'https://csdatw.com', 'wp_post_id' => 'line-'.$request, 'status' => 'uploading', 'created_at' => now(), 'updated_at' => now()]);

                return ['request' => $request, 'assignment_id' => $a->id];
            });
            // Guard a concurrent WP edit after preflight, without holding database locks.
            $latest = $this->doc->snapshot($this->wp->post($before['id']));
            if (! $this->doc->matches($latest, $before)) {
                throw new LongNumberException('SWAP_PREWRITE_CHANGED');
            }
            $this->assertClaim($job);
            $attempted = true;
            $this->wp->push($before['id'], $before, $content, $after['title']);
            $actual = $this->doc->snapshot($this->wp->post($before['id']));
            if ([$actual['date'], $actual['date_gmt']] !== [$before['date'], $before['date_gmt']]) {
                try {
                    $this->wp->dates($before['id'], $before['date'], $before['date_gmt']);
                    $actual = $this->doc->snapshot($this->wp->post($before['id']));
                    if ([$actual['date'], $actual['date_gmt']] !== [$before['date'], $before['date_gmt']]) {
                        throw new \RuntimeException;
                    }
                } catch (\Throwable $e) {
                    $dateFailed = true;
                    throw new LongNumberException('SWAP_DATE_RESTORE_FAILED');
                }
            }
            $this->doc->clean($actual);
            if (! $this->doc->matches($actual, $after)) {
                throw new LongNumberException('SWAP_VERIFY_FAILED');
            }
            $next = $base;
            $next['post'] = $actual;
            $next['number'] = $number ?? '8888';
            $next['filled_by_swap'] = $number !== null;
            $this->save($next);
            $this->finish($hint, $job, 'published', false, $old);

            return ['status' => 'published'];
        } catch (\Throwable $e) {
            $code = $e instanceof LongNumberException ? $e->reason : ($e instanceof ValidationException ? 'SWAP_LOCAL_REJECTED' : 'SWAP_FAILED');
            LineAudit::event($hint->id, 'line.number_swap_blocked', ['code' => $code]);
            if ($job) {
                try {
                    $this->assertClaim($job);
                } catch (\Throwable $lost) {
                    $this->reject('SWAP_RESTORE_UNCERTAIN');
                }
                $restored = false;
                if ($attempted && $backup) {
                    try {
                        $saved = json_decode(Storage::disk('local')->get($backup), true, 128, JSON_THROW_ON_ERROR);
                        $original = $saved['before'];
                        $this->wp->push($original['id'], $original, $this->doc->content($original, $saved['base']['template']), $original['title']);
                        $rest = $this->doc->snapshot($this->wp->post($original['id']));
                        if (! $dateFailed && [$rest['date'], $rest['date_gmt']] !== [$original['date'], $original['date_gmt']]) {
                            $this->wp->dates($original['id'], $original['date'], $original['date_gmt']);
                            $rest = $this->doc->snapshot($this->wp->post($original['id']));
                        }
                        $restored = $this->doc->matches($rest, $original);
                        if ($restored) {
                            $this->save($saved['base']);
                        }
                    } catch (\Throwable $restoreError) {
                    }
                    LineAudit::event($hint->id, 'line.number_swap_restored', ['code' => $restored ? 'SWAP_RESTORED' : 'SWAP_RESTORE_UNCERTAIN']);
                } elseif (! $attempted) {
                    $restored = true;
                }
                $certain = $restored && ! $dateFailed && $code !== 'LINE_WP_ID_MISMATCH';
                $this->finish($hint, $job, $certain ? 'published' : 'uncertain', true, $old);
                if (! $certain) {
                    $this->reject('SWAP_RESTORE_UNCERTAIN');
                }
            }
            $this->reject($code);
        }
    }

    private function prune(): void
    {
        $disk = Storage::disk('local');
        $files = $disk->files('long-number-backups');
        sort($files, SORT_STRING);
        foreach (array_slice($files, 0, max(0, count($files) - 30)) as $file) {
            if (! $disk->delete($file)) {
                throw new LongNumberException('SWAP_BACKUP_FAILED');
            }
        }
    }

    private function assertClaim(array $job): void
    {
        $owned = DB::table('ppb_line_manuscript_states')->where('assignment_id', $job['assignment_id'])->where('wp_status', 'processing')->where('wp_request_id', $job['request'])->exists();
        if (! $owned) {
            throw new LongNumberException('SWAP_FINISH_CHANGED');
        }
    }

    private function finish(PpbGame $hint, array $job, string $status, bool $rollback, ?string $old): void
    {
        DB::transaction(function () use ($hint, $job, $status, $rollback, $old) {
            DB::table('ppb_schedule_scopes')->insertOrIgnore(['month_key' => $hint->month_key, 'game_type' => $hint->game_type]);
            DB::table('ppb_schedule_scopes')->where('month_key', $hint->month_key)->where('game_type', $hint->game_type)->lockForUpdate()->first();
            $game = PpbGame::whereKey($hint->id)->lockForUpdate()->firstOrFail();
            PpbAssignment::whereKey($job['assignment_id'])->lockForUpdate()->firstOrFail();
            $s = DB::table('ppb_line_manuscript_states')->where('assignment_id', $job['assignment_id'])->lockForUpdate()->sole();
            if ($s->wp_status !== 'processing' || $s->wp_request_id !== $job['request']) {
                throw new LongNumberException('SWAP_FINISH_CHANGED');
            }
            if ($rollback) {
                $notes = json_decode((string) $game->notes, true) ?? [];
                if ($old === null) {
                    unset($notes['lottery_no']);
                } else {
                    $notes['lottery_no'] = $old;
                }
                $game->forceFill(['notes' => json_encode($notes, JSON_THROW_ON_ERROR)])->save();
            }
            if ($status === 'published') {
                app(VerifiedWpRecorder::class)->recordVerifiedPublication($game, 'https://csdatw.com', new WpId('post', (int) $s->wp_post_id));
            }
            DB::table('ppb_line_manuscript_states')->where('assignment_id',$job['assignment_id'])->update(['wp_status' => $status, 'wp_request_id' => null, 'updated_at' => now()]);
            if ($status === 'published') {
                DB::table('ppb_publications')->where('game_id',$game->id)->where('wp_post_id','line-'.$job['request'])->update(['status' => 'failed', 'updated_at' => now()]);
            }
            LineAudit::event($game->id,'line.number_swap_finished',['code' => $status === 'published' ? ($rollback ? 'SWAP_ROLLED_BACK' : 'SWAP_PUBLISHED') : 'SWAP_UNCERTAIN']);
        });
    }
}
