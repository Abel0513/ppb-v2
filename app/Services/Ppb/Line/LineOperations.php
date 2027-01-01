<?php
namespace App\Services\Ppb\Line;

use App\Models\{PpbAssignment, PpbGame, PpbAnalyst};
use App\Services\Ppb\ScheduleVersion;
use Illuminate\Support\Facades\{DB, Http, Log, Schema};

class LineOperations
{
    /** Fail closed: only native, verified long posts made with the missing-number fallback. */
    public function canFillLotteryNumber(PpbGame $game): bool
    {
        $placeholder=$game->lotteryNumber()===null;
        if(config('ppb_line.long_number_swap_enabled')){try{$placeholder=app(LongNumberDocument::class)->number($game->lotteryNumber()??'')==='8888';}catch(LongNumberException $e){return false;}}
        if (!$placeholder || $game->status !== 'scheduled' || $game->hasUnresolvedWp()
            || !Schema::hasTable('ppb_line_manuscript_states')) return false;
        $posts = $game->publications()->where('status', '!=', 'failed')->get();
        if ($posts->isEmpty()) return false;
        foreach ($posts as $post) {
            if ($post->status !== 'published' || !$post->verified_at || $post->wp_site !== 'https://csdatw.com') return false;
            $states = DB::table('ppb_line_manuscript_states as l')->join('ppb_assignments as a', 'a.id', '=', 'l.assignment_id')
                ->where('a.game_id', $game->id)->where('a.kind', 'long')->where('l.wp_status', 'published')
                ->where('l.wp_site', $post->wp_site)->where('l.wp_post_id', $post->wp_post_id)->get(['l.assignment_id']);
            if ($states->count() !== 1) return false;
            $proven = false;
            foreach (DB::table('ppb_schedule_events')->where('game_id', $game->id)->where('event', 'line.publish_verified')->pluck('detail_json') as $json) {
                $detail = json_decode($json, true);
                if (($detail['assignment_id'] ?? null) === (int) $states[0]->assignment_id && ($detail['post_id'] ?? null) === (int) $post->wp_post_id
                    && (!array_key_exists('placeholder_number', $detail) || $detail['placeholder_number'] === true)) $proven = true;
            }
            if (!$proven) return false;
        }
        return true;
    }

    /** Called after committing the game and pending states. Never retries uncertain work. */
    public function republishAfterNumberChange(PpbGame $game): void
    {
        if(config('ppb_line.long_number_swap_enabled')) {
            if(!Schema::hasTable('ppb_line_manuscript_states')||!DB::table('ppb_line_manuscript_states as s')->join('ppb_assignments as a','a.id','=','s.assignment_id')->where('a.game_id',$game->id)->where('a.kind','long')->where('s.wp_status','pending')->whereNotNull('s.wp_post_id')->exists())return;
            LineAudit::event($game->id,'line.number_swap_blocked',['code'=>'SWAP_GUARDED_ENTRY_REQUIRED']);
            throw \Illuminate\Validation\ValidationException::withMessages(['lottery_no'=>'請透過賽事編輯進行安全補號；舊版文章不支援自動補號。 [SWAP_GUARDED_ENTRY_REQUIRED]']);
        }
        if (!Schema::hasTable('ppb_line_manuscript_states')) return;
        foreach ($game->assignments()->where('kind', 'long')->where('status', 'active')->get() as $assignment) {
            $state = DB::table('ppb_line_manuscript_states')->where('assignment_id', $assignment->id)->where('wp_status', 'pending')->whereNull('wp_request_id')
                ->where('wp_site', 'https://csdatw.com')->whereNotNull('wp_post_id')->first();
            if ($state && DB::table('ppb_publications')->where('game_id', $game->id)->where('wp_site', $state->wp_site)
                ->where('wp_post_id', (string) $state->wp_post_id)->where('status', 'published')->whereNotNull('verified_at')->exists()) {
                try {
                    app(ManuscriptArchive::class)->republish($assignment->id);
                    // Archive the correction even with effects disabled; run() enforces all external gates.
                    app(LineManuscriptEffects::class)->run($assignment->id, 'long');
                }
                catch (\Throwable $e) { LineAudit::event($game->id, 'line.number_republish_failed', ['assignment_id' => $assignment->id]); }
            }
        }
    }

    public function version(PpbAssignment $a): string
    {
        return self::versionWithState($a, DB::table('ppb_line_manuscript_states')->where('assignment_id', $a->id)->first());
    }

    public static function versionWithState(PpbAssignment $a, ?object $state): string
    {
        return ScheduleVersion::assignment($a, (bool) ($state->open_substitute ?? false));
    }

    public static function publicationVersion(PpbAssignment $a, ?object $state): string
    {
        return hash('sha256', json_encode([self::versionWithState($a, $state),
            $state?->wp_status, $state?->wp_request_id, $state?->wp_site, $state?->wp_post_id,
            $state?->content_sha256], JSON_THROW_ON_ERROR));
    }

    /** Called with the game and assignment locked. Keep scores and publication history intact. */
    public static function closeOffer(int $assignmentId): void
    {
        if (Schema::hasTable('ppb_line_manuscript_states')) {
            DB::table('ppb_line_manuscript_states')->where('assignment_id', $assignmentId)
                ->where('open_substitute', true)->update(['open_substitute'=>false, 'updated_at'=>now()]);
        }
    }

    public function offer(PpbAssignment $hint, bool $open, string $version, int $actor): string
    {
        return DB::transaction(function () use ($hint, $open, $version, $actor) {
            $game = PpbGame::whereKey($hint->game_id)->lockForUpdate()->firstOrFail();
            $a = PpbAssignment::whereKey($hint->id)->lockForUpdate()->firstOrFail();
            $state = DB::table('ppb_line_manuscript_states')->where('assignment_id', $a->id)->lockForUpdate()->first();
            ScheduleVersion::assert($version, self::versionWithState($a, $state));
            abort_unless($a->status === 'active' && $game->status === 'scheduled' && in_array($a->kind, ['pick', 'bonus', 'long'], true), 422, 'LINE_OFFER_INACTIVE');
            // #28 owner decision / legacy toggleSubstitute: a stored own manuscript or WP lock
            // is not a completed substitute upload. Keep the latter blocked only when linked to a manuscript.
            $taken=DB::table('ppb_substitutions as x')->join('ppb_submissions as s','s.assignment_id','=','x.assignment_id')
                ->where('x.assignment_id',$a->id)->whereColumn('s.submitted_analyst_id','x.to_analyst_id')->exists();
            $importedTaken=DB::table('ppb_submissions as s')->join('ppb_legacy_pick_contents as l','l.source_pick_id','=','s.legacy_source_pick_id')
                ->where('s.assignment_id',$a->id)->whereColumn('s.game_id','l.game_id')->whereColumn('s.kind','l.kind')->where('l.legacy_is_substitute','>',1)->exists();
            abort_if($taken||$importedTaken,422,'LINE_OFFER_TAKEN');
            abort_if($state && (bool) $state->open_substitute === $open, 422, 'LINE_OFFER_UNCHANGED');
            if ($state) DB::table('ppb_line_manuscript_states')->where('assignment_id', $a->id)->update(['open_substitute' => $open, 'updated_at' => now()]);
            else DB::table('ppb_line_manuscript_states')->insert(['assignment_id' => $a->id, 'open_substitute' => $open, 'created_at' => now(), 'updated_at' => now()]);
            LineAudit::event($game->id, $open ? 'line.offer_opened' : 'line.offer_closed', ['assignment_id' => $a->id], $actor);
            return $this->version($a);
        });
    }

    /** Artisan command only; no remote access or automatic repost. */
    public function expire(): int
    {
        $count = $this->expirePublications('ppb_game_expert_publications', 'wp_expert_id', 'pending')
            + $this->expirePublications('ppb_standalone_posts', 'wp_post_id', 'submitted');
        if (!Schema::hasTable('ppb_line_manuscript_states')) return $count;
        $ids = DB::table('ppb_line_manuscript_states')->where('wp_status', 'processing')->where('updated_at', '<', now()->subMinutes(15))->orderBy('assignment_id')->limit(500)->pluck('assignment_id');
        foreach ($ids as $id) {
            $hint = PpbAssignment::findOrFail($id);
            $count += DB::transaction(function () use ($hint) {
                PpbGame::whereKey($hint->game_id)->lockForUpdate()->firstOrFail();
                $a = PpbAssignment::whereKey($hint->id)->lockForUpdate()->firstOrFail();
                $state = DB::table('ppb_line_manuscript_states')->where('assignment_id', $a->id)->lockForUpdate()->first();
                if (!$state || $state->wp_status !== 'processing' || $state->updated_at >= now()->subMinutes(15)->toDateTimeString()) return 0;
                $phase = app(LongPublication::class)->lastPhase($a, $state->wp_request_id);
                $unsent = in_array($phase, ['preparing', 'prepared'], true);
                if ($unsent) {
                    DB::table('ppb_publications')->where('game_id', $a->game_id)->where('wp_site', $state->wp_site)
                        ->where('wp_post_id', 'line-'.$state->wp_request_id)->where('status', 'uploading')->delete();
                }
                DB::table('ppb_line_manuscript_states')->where('assignment_id', $a->id)->update([
                    'wp_status'=>$unsent ? 'pending' : 'uncertain',
                    'wp_request_id'=>$unsent ? null : $state->wp_request_id, 'updated_at'=>now(),
                ]);
                LineAudit::event($a->game_id, 'line.processing_expired', ['assignment_id' => $a->id]);
                return 1;
            });
        }
        return $count;
    }

    private function expirePublications(string $table, string $identity, string $retry): int
    {
        if (!Schema::hasTable($table)) return 0;

        $stale = DB::table($table)->where('status', 'processing')->where('updated_at', '<', now()->subMinutes(15));
        $count = 0;
        foreach ((clone $stale)->orderBy('id')->limit(500)->get() as $row) {
            $known = $row->wp_site === 'https://csdatw.com' && (int) $row->$identity > 0;
            $status = $known ? $retry : 'uncertain';
            // A concurrent completion or ID write invalidates this observation. Fence late callbacks too.
            $changed = (clone $stale)->where('id', $row->id)->where('wp_request_id', $row->wp_request_id)
                ->where($identity, $row->$identity)->where('wp_site', $row->wp_site)
                ->update(['status' => $status,
                    'wp_request_id' => $table === 'ppb_standalone_posts' && !$known ? $row->wp_request_id : null,
                    'updated_at' => now()]);
            if ($changed) {
                Log::warning('WP processing expired', ['table' => $table, 'id' => $row->id, 'status' => $status]);
                $count++;
            }
        }

        return $count;
    }

    /** Recover the submitted base slug from the request, even after midnight. A failed/ambiguous lookup never authorizes retry. */
    private function creationSlug(PpbAssignment $assignment, object $state): string
    {
        if (!$state->wp_request_id || $state->wp_site !== 'https://csdatw.com') throw new \RuntimeException();
        $events = DB::table('ppb_schedule_events')->where('game_id', $assignment->game_id)
            ->where('event', 'line.publish_started')->pluck('detail_json');
        foreach ($events as $json) {
            $event = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            if (($event['wp_request_id'] ?? null) !== $state->wp_request_id) continue;
            if ((int) ($event['assignment_id'] ?? 0) !== (int) $assignment->id || !is_string($event['slug'] ?? null)
                || trim($event['slug']) === '') throw new \RuntimeException();
            return $event['slug'];
        }

        // Historical requests did not persist their slug. An empty lookup is never proof of absence.
        return 'v2-line-'.$assignment->id;
    }

    public function reconcile(PpbAssignment $hint, string $version, int $actor): void
    {
        abort_unless(config('ppb_line.enabled') && config('ppb_line.mode') === 'production' && app(LinePolicy::class)->ready()
            && config('ppb_line.wp_publish_enabled') && config('ppb_line.wp_site') === 'https://csdatw.com'
            && config('ppb_line.wp_user') && config('ppb_line.wp_app_password'), 503, 'LINE_RECONCILE_UNAVAILABLE');
        $before = DB::table('ppb_line_manuscript_states')->where('assignment_id', $hint->id)->first();
        ScheduleVersion::assert($version, self::publicationVersion($hint, $before));
        abort_unless($hint->kind === 'long' && $before && in_array($before->wp_status, ['pending', 'uncertain'], true), 422, 'LINE_RECONCILE_STATE');
        $author = (int) PpbAnalyst::findOrFail($hint->current_analyst_id)->author_id;
        abort_unless($author > 0, 422, 'LINE_RECONCILE_AUTHOR');
        LineAudit::event($hint->game_id, 'line.reconcile_requested', ['assignment_id' => $hint->id], $actor);
        $publication = app(LongPublication::class);
        try {
            $knownId = $before->wp_post_id !== null ? (int) $before->wp_post_id : null;
            if ($knownId !== null && ($knownId <= 0 || $before->wp_site !== 'https://csdatw.com')) throw new \RuntimeException();
            $client = Http::withBasicAuth(config('ppb_line.wp_user'), config('ppb_line.wp_app_password'))->withoutRedirecting()->timeout(15);
            if ($knownId !== null) {
                // A verified binding survives slug changes, empty searches and 404 responses.
                $res = $client->get('https://csdatw.com/wp-json/wp/v2/posts/'.$knownId, ['context' => 'edit']);
                $post = $res->json();
                if (!$res->ok() || !is_array($post) || ($post['id'] ?? null) !== $knownId) throw new \RuntimeException();
                if ($before->wp_request_id === null && ($post['author'] ?? null) === $author
                    && app(LongNumberSwap::class)->confirmsRollback($hint, $before, $post)) {
                    $result = ['post'=>$post, 'rollback'=>true];
                } else {
                    $result = $publication->verify($post, $publication->proof($hint, $before), $knownId, $author);
                }
            } else {
                $slug = $this->creationSlug($hint, $before);
                if (LongPublication::isLegacySlug($slug)) {
                    $proof = $publication->proof($hint, $before);
                    if ($proof['slug'] !== $slug) throw new \RuntimeException();
                    $candidate = $publication->candidate($hint, $before->wp_request_id);
                    if ($candidate !== null) {
                        $res = $client->get('https://csdatw.com/wp-json/wp/v2/posts/'.$candidate, ['context'=>'edit']);
                        $post = $res->json();
                        if (!$res->ok() || !isset($post['slug'])) throw new \RuntimeException();
                        $result = $publication->verify($post, $proof, $candidate, $author);
                    } else {
                        $result = $publication->findCreated($client, $proof, $author);
                    }
                } else {
                    // UUID receipts and v2-line-{id} lookups retain exact slug matching.
                    $post = $publication->exactSlug($client, $slug);
                    $proof = $publication->proof($hint, $before);
                    if ($proof['slug'] !== $slug) throw new \RuntimeException();
                    $result = $publication->verify($post, $proof, $post['id'], $author);
                }
                if (!$result['url']) throw new \RuntimeException('LINE_WP_MISSING_LINK');
            }
        } catch (\Throwable $e) {
            $result = null;
        }
        $adopted = DB::transaction(function () use ($hint, $version, $actor, $result, $publication) {
            $scope = $hint->game;
            DB::table('ppb_schedule_scopes')->insertOrIgnore(['month_key' => $scope->month_key, 'game_type' => $scope->game_type]);
            DB::table('ppb_schedule_scopes')->where('month_key', $scope->month_key)->where('game_type', $scope->game_type)->lockForUpdate()->first();
            $game = PpbGame::whereKey($hint->game_id)->lockForUpdate()->firstOrFail();
            $a = PpbAssignment::whereKey($hint->id)->lockForUpdate()->firstOrFail();
            $state = DB::table('ppb_line_manuscript_states')->where('assignment_id', $a->id)->lockForUpdate()->first();
            ScheduleVersion::assert($version, self::publicationVersion($a, $state));
            if ($result['rollback'] ?? false) {
                DB::table('ppb_line_manuscript_states')->where('assignment_id', $a->id)
                    ->update(['wp_status'=>'published', 'updated_at'=>now()]);
                LineAudit::event($game->id, 'line.number_rollback_verified', ['assignment_id'=>$a->id], $actor);
                return true;
            }
            if (!$result || !$publication->finish($game, $a, $state, $result)) {
                // Commit the hold before returning HTTP 422. Never overwrite a newer claim.
                if ($state->wp_status === 'pending' && $state->wp_request_id) {
                    DB::table('ppb_line_manuscript_states')->where('assignment_id', $a->id)
                        ->update(['wp_status' => 'uncertain', 'updated_at' => now()]);
                }
                LineAudit::event($game->id, 'line.reconcile_refused', ['assignment_id' => $a->id], $actor);
                return false;
            }
            LineAudit::event($game->id, 'line.reconcile_adopted', ['assignment_id'=>$a->id, 'post_id'=>$result['post']['id']], $actor);
            return true;
        });
        abort_unless($adopted, 422, '無法確認官網文章，請先核對發布紀錄，勿重複建文。');
        if (!isset($result['rollback'])) $publication->remember($hint->game, $hint->id, $result);
    }
}
