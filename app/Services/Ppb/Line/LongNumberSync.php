<?php

namespace App\Services\Ppb\Line;

use App\Models\PpbAnalyst;
use App\Models\PpbAssignment;
use App\Models\PpbGame;
use App\Services\Ppb\Evaluation\EvaluationSubjects;
use App\Services\Ppb\AssignmentEligibility;
use App\Services\Ppb\ScheduleManager;
use App\Services\Ppb\ScheduleVersion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Owner 2026-12-14: ADM:1446-1452 / WPF:822-861. Admin edit only; no upload flags. */
class LongNumberSync
{
    public function __construct(private LongNumberPublisher $publisher, private LongNumberDocument $doc, private HttpLongNumberWp $http) {}

    public static function safeUrl(mixed $raw): ?string
    {
        $url = trim((string) $raw);
        if ($url === '' || strlen($url) > 500 || ! filter_var($url, FILTER_VALIDATE_URL) || preg_match('/[\\\\\x00-\x1f\x7f]/', $url)) {
            return null;
        }
        $p = parse_url($url);

        return is_array($p) && strtolower($p['scheme'] ?? '') === 'https' && ! isset($p['user']) && ! isset($p['pass']) && ! isset($p['port']) && in_array(strtolower($p['host'] ?? ''), ['csdatw.com', 'www.csdatw.com'], true) ? $url : null;
    }

    private function native(PpbGame $g)
    {
        return DB::table('ppb_assignments as a')->join('ppb_line_manuscript_states as s', 's.assignment_id', '=', 'a.id')->where('a.game_id', $g->id)->where('a.kind', 'long')->where('a.status', 'active')->whereNotNull('s.wp_post_id');
    }

    private function legacy(PpbGame $g)
    {
        if (! Schema::hasTable('ppb_legacy_pick_contents')) {
            return collect();
        }

        return DB::table('ppb_legacy_pick_contents')->where('game_id', $g->id)->where('kind', 'long')->get()->filter(fn ($r) => self::safeUrl($r->recommend_pick) !== null);
    }

    public function hasPublication(PpbGame $g): bool
    {
        return (Schema::hasTable('ppb_line_manuscript_states') && $this->native($g)->exists()) || $this->legacy($g)->isNotEmpty();
    }

    public function source(PpbGame $g, ?string $request = null): array
    {
        $rows = Schema::hasTable('ppb_line_manuscript_states') ? $this->native($g)->get(['a.current_analyst_id', 's.assignment_id', 's.wp_status', 's.wp_post_id', 's.wp_request_id', 's.wp_site']) : collect();
        if ($rows->isNotEmpty()) {
            if ($rows->count() !== 1 || $rows[0]->wp_site !== 'https://csdatw.com' || ! ($rows[0]->wp_status === 'published' || ($request !== null && $rows[0]->wp_status === 'processing' && $rows[0]->wp_request_id === $request))) {
                throw ValidationException::withMessages(['lottery_no' => '長文編號同步：發布結果待核對，請勿重送。']);
            }
            $r = $rows[0];
            $assignment = PpbAssignment::findOrFail($r->assignment_id);
            $manuscript = app(AssignmentManuscripts::class)->row($assignment);
            if (self::safeUrl($manuscript?->recommend_pick) === null) {
                throw ValidationException::withMessages(['lottery_no' => '長文編號同步：文章網址無法核對，請人工核對。']);
            }

            return ['analyst_id' => (int) $r->current_analyst_id, 'assignment_id' => (int) $r->assignment_id, 'post_id' => (int) $r->wp_post_id, 'link' => self::safeUrl($manuscript?->recommend_pick)];
        }
        $rows = $this->legacy($g);
        $urls = $rows->map(fn ($r) => self::safeUrl($r->recommend_pick))->unique()->values();
        $authors = $rows->pluck('legacy_analyst_id')->unique()->values();
        $maps = app(EvaluationSubjects::class)->mappings();
        if ($urls->count() !== 1 || $authors->count() !== 1 || ! isset($maps[(int) $authors[0]])) {
            throw ValidationException::withMessages(['lottery_no' => '長文編號同步：舊文網址或作者無法唯一確定，請人工核對。']);
        }

        return ['analyst_id' => (int) $maps[(int) $authors[0]], 'assignment_id' => null, 'post_id' => null, 'link' => $urls[0]];
    }

    private function revision(PpbGame $game, ?array $watch): string
    {
        return $watch === null ? ScheduleVersion::number($game)
            : ScheduleVersion::game($game, lock: DB::transactionLevel() > 0, content: $watch);
    }

    public function change(PpbGame $game, ?string $number, array $fields, array $slots, string $version, ?callable $validateBeforeSave = null): void
    {
        $watch = !$fields && !$slots ? null : ($slots['_content'] ?? []);
        ScheduleVersion::assert($version, $this->revision($game, $watch));
        $job = null;
        $backup = null;
        $attempted = false;
        $prepared = null;
        try {
            if (config('ppb_line.mode') !== 'production' || DB::transactionLevel() !== 0) {
                throw new LongNumberException('SWAP_UNAVAILABLE');
            }
            if ($game->hasUnresolvedWp()) {
                throw new LongNumberException('SWAP_PUBLICATION_BUSY');
            }
            $source = $this->source($game);
            $author = PpbAnalyst::find($source['analyst_id']);
            if (! $author || ! (int) $author->author_id) {
                throw new LongNumberException('SWAP_AUTHOR_CHANGED');
            }
            $authorId = (int) $author->author_id;
            $desired = $this->doc->number($number ?? '');
            $number = $desired === '8888' ? null : $desired;
            if ($source['post_id'] === null) {
                $slug = rawurldecode(basename(rtrim((string) parse_url($source['link'], PHP_URL_PATH), '/')));
                if ($slug === '') {
                    throw new LongNumberException('SWAP_SLUG_LOOKUP');
                }
                $found = $this->http->publishedBySlug($slug);
                if (rtrim((string) ($found['link'] ?? ''), '/') !== rtrim($source['link'], '/')) {
                    throw new LongNumberException('SWAP_SLUG_LOOKUP');
                }
                $id = $found['id'];
            } else {
                $id = $source['post_id'];
            }
            $gameTime = app(\App\Services\Ppb\GameStartTime::class)->articleTime($game);
            $prepared = $this->publisher->prepareCurrent($id, (int) $author->author_id, $source['link'], $game->lotteryNumber(), $number, $gameTime);
            if (! $prepared['noop']) {
                $backup = $this->publisher->backup($prepared);
            }
            $request = (string) Str::uuid();
            DB::transaction(function () use ($game, $source, $request, $version, $watch) {
                app(ScheduleManager::class)->scope((string) $game->month_key, (int) $game->game_type);
                $g = PpbGame::whereKey($game->id)->lockForUpdate()->firstOrFail();
                ScheduleVersion::assert($version, $this->revision($g, $watch));
                if ($g->hasUnresolvedWp(lock: true) || $this->source($g) !== $source) {
                    throw new LongNumberException('SWAP_PUBLICATION_BUSY');
                }
                DB::table('ppb_publications')->insert(['game_id' => $g->id, 'wp_site' => 'https://csdatw.com', 'wp_post_id' => 'line-'.$request, 'status' => 'uploading', 'created_at' => now(), 'updated_at' => now()]);
                if ($source['assignment_id']) {
                    DB::table('ppb_line_manuscript_states')->where('assignment_id', $source['assignment_id'])->update(['wp_status' => 'processing', 'wp_request_id' => $request, 'updated_at' => now()]);
                }
            });
            $job = ['watch' => $watch, 'request' => $request, 'assignment_id' => $source['assignment_id']];
            $this->publisher->perform($prepared, function () use (&$attempted, $game, $source, $authorId, $version, $job) {
                DB::transaction(fn () => $this->assertJob($game, $source, $authorId, $version, $job));
                $attempted = true;
            });
            DB::transaction(function () use ($game, $fields, $slots, $version, $number, $job, $source, $authorId, $validateBeforeSave) {
                if($validateBeforeSave)$validateBeforeSave();
                app(ScheduleManager::class)->scope((string) $game->month_key, (int) $game->game_type);
                $g = PpbGame::whereKey($game->id)->lockForUpdate()->firstOrFail();
                // Acquire the full set in order before assertJob locks the WP author individually.
                $current = $g->assignments()->orderBy('id')->lockForUpdate()->pluck('current_analyst_id');
                AssignmentEligibility::lock(AssignmentEligibility::roster($slots), $fields['reviewer_analyst_id'] ?? null,
                    [...$current, $g->reviewer_analyst_id, $source['analyst_id']]);
                $this->assertJob($g, $source, $authorId, $version, $job);
                $this->release($g, $job, false);
                app(ScheduleManager::class)->update($g, array_replace($fields, ['lottery_no' => $number]), $slots, $version, wpMetadataOnly: $g->hasVerifiedWp(), numberSynchronized: true);
                LineAudit::event($g->id, 'line.number_sync_verified', ['code' => 'SWAP_PUBLISHED']);
            });
        } catch (\Throwable $e) {
            $code = $e instanceof LongNumberException ? $e->reason : 'SWAP_FAILED';
            $restored = ! $attempted;
            if ($attempted && $backup && $this->owns($game, $job)) {
                $restored = $this->publisher->restore($backup);
                LineAudit::event($game->id,'line.number_sync_restored',['code'=>$restored?'SWAP_RESTORED':'SWAP_RESTORE_UNCERTAIN']);
            }
            if ($job) {
                DB::transaction(fn () => $this->release($game, $job, ! $restored || $code==='LINE_WP_ID_MISMATCH'));
            }
            LineAudit::event($game->id, 'line.number_sync_blocked', ['code' => $code]);
            if ($restored && $e instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface && $e->getStatusCode() === 409) throw $e;
            $messages = ['SWAP_UNAVAILABLE' => '此環境未具備正式站編號同步設定。', 'SWAP_POST_IDENTITY' => 'WP 文章、作者或網址不符。', 'SWAP_NUMBER_MISMATCH' => '文章目前編號與舊號、新號皆不符。', 'SWAP_PREWRITE_CHANGED' => 'WP 文章或模板已被修改，停止換號。', 'SWAP_PUBLICATION_BUSY' => '發布或排班資料已變更，請先核對。', 'SWAP_DATE_RESTORE_FAILED' => '文章日期還原未能確認，請人工核對。', 'SWAP_RAW_CONTENT' => 'WP 文章有非 Elementor 原始內容，禁止替換編號，請人工核對。', 'SWAP_MANUAL_LAYOUT' => 'WP 版面或模板已變更，禁止替換編號。', 'SWAP_NUMBER_INVALID' => '編號格式錯誤：只能填 1–10 位數字，留空或填 0 代表清空（8888）', 'SWAP_SLUG_LOOKUP' => '舊文文章查詢無法唯一核對。'];
            $message = '長文編號同步：'.($messages[$code] ?? '編號更新已封鎖，請人工核對。').' ['.$code.']';
            if ($attempted) {
                $message .= '；遠端可能已寫入，請勿盲目重試，備份：'.basename((string) $backup);
            }
            throw ValidationException::withMessages(['lottery_no' => $message]);
        }
    }

    private function owns(PpbGame $g, ?array $job): bool
    {
        return $job !== null && DB::table('ppb_publications')->where('game_id', $g->id)->where('wp_post_id', 'line-'.$job['request'])->where('status', 'uploading')->exists()
            && (! $job['assignment_id'] || DB::table('ppb_line_manuscript_states')->where('assignment_id', $job['assignment_id'])->where('wp_request_id', $job['request'])->where('wp_status', 'processing')->exists());
    }

    private function assertJob(PpbGame $game, array $source, int $authorId, string $version, array $job): void
    {
        app(ScheduleManager::class)->scope((string) $game->month_key, (int) $game->game_type);
        $g = PpbGame::whereKey($game->id)->lockForUpdate()->firstOrFail();
        ScheduleVersion::assert($version, $this->revision($g, $job['watch']));
        $author = PpbAnalyst::whereKey($source['analyst_id'])->lockForUpdate()->first();
        if (! $this->owns($g, $job) || $this->source($g, $job['request']) !== $source || ! $author || (int) $author->author_id !== $authorId) {
            throw new LongNumberException('SWAP_PUBLICATION_BUSY');
        }
    }

    private function release(PpbGame $g, array $job, bool $uncertain): void
    {
        // Legacy article IDs remain remote/private-backup only; never backfill import tables.
        $released=DB::table('ppb_publications')->where('game_id', $g->id)->where('wp_post_id', 'line-'.$job['request'])->where('status', 'uploading')->update(['status' => $uncertain ? 'uncertain' : 'failed', 'updated_at' => now()]);
        if ($released && $job['assignment_id']) {
            DB::table('ppb_line_manuscript_states')->where('assignment_id',$job['assignment_id'])->where('wp_request_id',$job['request'])->whereIn('wp_status',['processing','uncertain'])->update(['wp_status' => $uncertain ? 'uncertain' : 'published', 'wp_request_id' => $uncertain ? $job['request'] : null, 'updated_at' => now()]);
        }
    }
}
