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

/** Guarded number-only saga: local claim -> verified WP updates -> verified finalize or one compensation. */
class LongNumberSwap
{
    public function __construct(private LongNumberWp $wp, private LongNumberDocument $doc, private LongNumberPublisher $publisher) {}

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
        $this->publisher->privateFile($path, $bytes);
    }

    /** Called only with this adapter's just-verified original publication, never a user-supplied post. */
    public function remember(PpbGame $game, int $assignment, array $verified, string $content, string $title, ?array $verifiedTemplate = null): void
    {
        if (! $this->ready()) {
            return;
        }
        try {
            if (DB::transactionLevel() !== 0) {
                throw new LongNumberException('SWAP_IN_TRANSACTION');
            }
            $post = $this->doc->snapshot($verified);
            $tree = $verifiedTemplate ?? $this->doc->template($this->wp->template());
            $this->doc->clean($post);
            DB::transaction(function () use ($game, $assignment, $post, $tree, $content, $title) {
                $locked = PpbGame::whereKey($game->id)->lockForUpdate()->firstOrFail();
                $a = PpbAssignment::whereKey($assignment)->lockForUpdate()->firstOrFail();
                $state = DB::table('ppb_line_manuscript_states')->where('assignment_id', $assignment)->lockForUpdate()->first();
                if ($a->kind !== 'long' || (int) $a->game_id !== $locked->id || $state?->wp_status !== 'published' || (int) $state?->wp_post_id !== $post['id']
                    || $title !== $post['title'] || $this->doc->content($post, $tree) !== $content) {
                    throw new LongNumberException('SWAP_BASELINE_UNPROVEN');
                }
                $number = $locked->lotteryNumber() ?? '8888';
                $this->doc->replace($post, $number, $number);
                $this->save(['game_id' => $locked->id, 'assignment_id' => $assignment, 'post' => $post, 'template' => $tree, 'number' => $number, 'filled_by_swap' => false]);
            });
        } catch (\Throwable $e) {
            LineAudit::event($game->id, 'line.number_baseline_blocked', ['code' => $e instanceof LongNumberException ? $e->reason : 'SWAP_BASELINE_UNPROVEN']);
        }
    }

    /** A failed number-only rollback has no new manuscript request. Require the signed original. */
    public function confirmsRollback(PpbAssignment $assignment, object $state, array $remote): bool
    {
        if (!$this->ready() || $state->wp_status !== 'uncertain' || $state->wp_request_id !== null) {
            return false;
        }
        $base = $this->read((int)$state->wp_post_id);
        $post = $this->doc->snapshot($remote);
        return $base['game_id'] === $assignment->game_id && $base['assignment_id'] === $assignment->id
            && $base['number'] === ($assignment->game->lotteryNumber() ?? '8888')
            && $this->doc->fingerprint($base['post']) === $this->doc->fingerprint($post);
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
        $messages = ['SWAP_BASELINE_MISSING' => '此文章為舊版發布，不支援自動補號。', 'SWAP_RAW_CONTENT' => 'WP 文章有非 Elementor 原始內容，禁止替換編號，請人工核對。',
            'SWAP_MANUAL_LAYOUT' => 'WP 版面或模板已變更，禁止替換編號。', 'SWAP_MANUAL_CONTENT' => 'WP 內容與上次發布雜湊不同，禁止替換編號。',
            'SWAP_NUMBER_INVALID' => '編號格式錯誤：只能填 1–10 位數字，留空或填 0 代表清空（8888）', 'SWAP_RESTORE_UNCERTAIN' => '更新結果待人工核對，已封鎖自動重送。'];
        $message = $messages[$code] ?? '編號更新已封鎖，請人工核對。';
        if ($code !== 'SWAP_NUMBER_INVALID') {
            $message .= ' ['.$code.']';
        }
        throw ValidationException::withMessages(['lottery_no' => $message]);
    }

    public function change(PpbGame $hint, ?string $number, array $fields, array $slots, string $version): array
    {
        $old = $hint->lotteryNumber();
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
            $oldNormalized = $this->doc->number($old ?? '');
            $desired = $this->doc->number($number ?? '');
            $number = $desired === '8888' ? null : $desired;
            if ($oldNormalized === $desired) {
                return ['status' => 'unchanged'];
            }
            if (DB::table('ppb_line_manuscript_states as s')->join('ppb_assignments as a', 'a.id', '=', 's.assignment_id')->where('a.game_id', $hint->id)->whereIn('s.wp_status', ['processing', 'uncertain'])->exists()) {
                throw new LongNumberException('SWAP_PUBLICATION_BUSY');
            }
            if ($number !== null && ! app(LineOperations::class)->canFillLotteryNumber($hint) && ! $this->canClear($hint)) {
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
            if ($base['game_id'] !== $hint->id || $base['assignment_id'] !== (int) $state->assignment_id || $this->doc->number($base['number']) !== $oldNormalized) {
                throw new LongNumberException('SWAP_NUMBER_MISMATCH');
            }
            $gameTime = app(\App\Services\Ppb\GameStartTime::class)->articleTime($hint);
            $prepared = $this->publisher->prepare($base, $number, $gameTime);
            $before = $prepared['before'];
            if ($prepared['noop']) {
                $base['post'] = $prepared['before'];
                $base['number'] = $desired;
                $base['filled_by_swap'] = $number !== null;
                DB::transaction(function () use ($hint, $fields, $slots, $version, $number, $state, $base) {
                    app(ScheduleManager::class)->update($hint, array_replace($fields, ['lottery_no' => $number]), $slots, $version, true);
                    $a = PpbAssignment::whereKey($state->assignment_id)->lockForUpdate()->firstOrFail();
                    $s = DB::table('ppb_line_manuscript_states')->where('assignment_id', $a->id)->lockForUpdate()->sole();
                    $author = PpbAnalyst::whereKey($a->current_analyst_id)->where('status', 'active')->first();
                    if ($s->wp_status !== 'pending' || (int) $s->wp_post_id !== $base['post']['id'] || ! $author || ! app(LinePolicy::class)->allowed($author->id) || (int) $author->author_id !== $base['post']['author']) {
                        throw new LongNumberException('SWAP_AUTHOR_CHANGED');
                    }
                    DB::table('ppb_line_manuscript_states')->where('assignment_id', $state->assignment_id)->update(['wp_status' => 'published', 'updated_at' => now()]);
                    $this->save($base);
                });

                return ['status' => 'unchanged'];
            }
            $backup = $this->publisher->backup($prepared);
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

                return ['request' => $request, 'assignment_id' => $a->id,
                    'restore_game' => array_intersect_key($hint->getRawOriginal(), array_flip(['notes', 'updated_at',
                        ...array_intersect(['play_type', 'play_value', 'market_type'], array_keys($fields))])),
                    'number_only' => !$fields && !array_filter($slots), 'number' => $number,
                    'restore_state' => array_intersect_key((array) $state, array_flip(['wp_status', 'wp_request_id', 'updated_at']))];
            });
            $result = $this->publisher->perform($prepared, function () use ($job, &$attempted) {
                $this->assertClaim($job);
                $attempted = true;
            });
            $actual = $result['post'];
            $next = $base;
            $next['post'] = $actual;
            $next['number'] = $number ?? '8888';
            $next['filled_by_swap'] = $number !== null;
            $this->save($next);
            $this->finish($hint, $job, 'published', false, $old);

            return ['status' => 'published'];
        } catch (\Throwable $e) {
            $code = $e instanceof LongNumberException ? $e->reason : ($e instanceof ValidationException ? 'SWAP_LOCAL_REJECTED' : 'SWAP_FAILED');
            $dateFailed = $code === 'SWAP_DATE_RESTORE_FAILED';
            LineAudit::event($hint->id, 'line.number_swap_blocked', ['code' => $code]);
            if ($job) {
                try {
                    $this->assertClaim($job);
                } catch (\Throwable $lost) {
                    DB::table('ppb_publications')->where('game_id', $hint->id)->where('wp_post_id', 'line-'.$job['request'])->where('status', 'uploading')->update(['status' => 'failed', 'updated_at' => now()]);
                    $this->reject('SWAP_RESTORE_UNCERTAIN');
                }
                $restored = false;
                if ($attempted && $backup) {
                    $restored = $this->publisher->restore($backup, $dateFailed);
                    if ($restored) {
                        $this->save($base);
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

    private function assertClaim(array $job): void
    {
        $owned = DB::table('ppb_line_manuscript_states')->where('assignment_id', $job['assignment_id'])->where('wp_status', 'processing')->where('wp_request_id', $job['request'])->exists();
        if (! $owned) {
            throw new LongNumberException('SWAP_FINISH_CHANGED');
        }
    }

    private function finish(PpbGame $hint, array $job, string $status, bool $rollback, ?string $old): void
    {
        DB::transaction(function () use ($hint, $job, $status, $rollback) {
            DB::table('ppb_schedule_scopes')->insertOrIgnore(['month_key' => $hint->month_key, 'game_type' => $hint->game_type]);
            DB::table('ppb_schedule_scopes')->where('month_key', $hint->month_key)->where('game_type', $hint->game_type)->lockForUpdate()->first();
            $game = PpbGame::whereKey($hint->id)->lockForUpdate()->firstOrFail();
            PpbAssignment::whereKey($job['assignment_id'])->lockForUpdate()->firstOrFail();
            $s = DB::table('ppb_line_manuscript_states')->where('assignment_id', $job['assignment_id'])->lockForUpdate()->sole();
            if ($s->wp_status !== 'processing' || $s->wp_request_id !== $job['request']) {
                throw new LongNumberException('SWAP_FINISH_CHANGED');
            }
            if ($rollback) {
                $restore = $job['restore_game'];
                if ($job['number_only']) {
                    if ($game->lotteryNumber() !== $job['number']) throw new LongNumberException('SWAP_FINISH_CHANGED');
                    $notes = json_decode((string) $game->notes, true);
                    $original = json_decode((string) $restore['notes'], true);
                    if (!is_array($original)) $original = ['notes'=>$restore['notes']];
                    if (!is_array($notes)) $notes = ['notes'=>$game->notes];
                    unset($notes['lottery_no']);
                    $other = $original;
                    unset($other['lottery_no']);
                    if ($notes !== $other) {
                        if (isset($original['lottery_no'])) $notes['lottery_no'] = $original['lottery_no'];
                        $restore = ['notes'=>json_encode($notes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)];
                    }
                }
                $game->forceFill($restore)->save();
            }
            if ($status === 'published' && ! $rollback) {
                app(VerifiedWpRecorder::class)->recordVerifiedPublication($game, 'https://csdatw.com', new WpId('post', (int) $s->wp_post_id));
            }
            $stateValues = $rollback && $status === 'published' ? $job['restore_state'] : ['wp_status' => $status, 'wp_request_id' => null, 'updated_at' => now()];
            DB::table('ppb_line_manuscript_states')->where('assignment_id', $job['assignment_id'])->update($stateValues);
            DB::table('ppb_publications')->where('game_id', $game->id)->where('wp_post_id', 'line-'.$job['request'])->update(['status' => 'failed', 'updated_at' => now()]);
            LineAudit::event($game->id, 'line.number_swap_finished', ['code' => $status === 'published' ? ($rollback ? 'SWAP_ROLLED_BACK' : 'SWAP_PUBLISHED') : 'SWAP_UNCERTAIN']);
        });
    }
}
