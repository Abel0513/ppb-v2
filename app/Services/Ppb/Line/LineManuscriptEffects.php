<?php
namespace App\Services\Ppb\Line;

use App\Models\{PpbAssignment, PpbAnalyst, PpbGame};
use App\Services\Ppb\GameStartTime;
use Illuminate\Support\Facades\{DB, Http};
use Illuminate\Support\Str;

/** External effects are independent opt-ins. Test realm never even reads service credentials.
 * No retry/redirect/logging; uncertain WP outcomes require reconciliation, never blind repost. */
class LineManuscriptEffects
{
    public function run(int $assignmentId, ?string $submittedKind = null, bool $directMessage = false): ?string
    {
        if (!config('ppb_line.enabled') || config('ppb_line.mode') !== 'production' || !app(LinePolicy::class)->ready()) return null;
        $a = PpbAssignment::findOrFail($assignmentId);
        if (!PpbAnalyst::whereKey($a->current_analyst_id)->where('status', 'active')->exists() || !app(LinePolicy::class)->allowed((int) $a->current_analyst_id)) return null;
        $submission = DB::table('ppb_submissions')->where('assignment_id', $a->id)->sole();
        if ($submission->kind !== $a->kind) return null;
        if ($submittedKind !== null && ($submittedKind === 'long' ? $submission->kind !== 'long' : !in_array($submission->kind, ['pick', 'bonus'], true))) return null;
        if ($a->kind !== 'long') {
            if (config('ppb_line.gpt_scoring_enabled', false)) $this->score($a,$directMessage);
            // LateExpertUpdate runs independently of scoring after the submission commits.
            return null;
        }
        if (!config('ppb_line.wp_publish_enabled', false)) return null;
        return $this->publish($a);
    }

    public function scoreTakeover(int $assignmentId): void
    {
        try {
            $this->run($assignmentId, 'short');
        } catch (\Throwable) {
            \Illuminate\Support\Facades\Log::warning('代班已完成，稿件待補評。', ['assignment_id' => $assignmentId]);
        }
    }

    public function retryScore(int $assignmentId): bool
    {
        if (! config('ppb_line.enabled') || config('ppb_line.mode') !== 'production'
            || ! config('ppb_line.gpt_scoring_enabled') || ! app(LinePolicy::class)->ready()) {
            return false;
        }
        $assignment = PpbAssignment::find($assignmentId);
        if (! $assignment || ! in_array($assignment->kind, ['pick', 'bonus'], true)
            || ! PpbAnalyst::whereKey($assignment->current_analyst_id)->where('status', 'active')->exists()
            || ! app(LinePolicy::class)->allowed((int) $assignment->current_analyst_id)) {
            return false;
        }

        $latest = app(ManuscriptArchive::class)->latest('assignment', $assignmentId);

        return $this->score($assignment, $latest?->source === 'line_dm', true);
    }

    private function lastScore(PpbAssignment $a, string $hash): ?array
    {
        $events = DB::table('ppb_schedule_events')->where('game_id', $a->game_id)
            ->where('event', 'line.gpt_score')->orderByDesc('id')->pluck('detail_json');
        foreach ($events as $json) {
            $detail = json_decode($json, true);
            if (($detail['assignment_id'] ?? null) === $a->id && ($detail['hash'] ?? null) === $hash) {
                return $detail;
            }
        }

        return null;
    }

    private function score(PpbAssignment $a, bool $directMessage, bool $retry = false): bool
    {
        $s = DB::table('ppb_submissions')->where('assignment_id', $a->id)->first();
        if (! $s || $s->kind !== $a->kind || (int) $s->submitted_analyst_id !== (int) $a->current_analyst_id
            || ! in_array($s->status, ['submitted', 'approved', 'changes_requested'], true) || trim((string) $s->analysis_text) === '') {
            return false;
        }
        $hash = hash('sha256', $s->analysis_text);
        $state = DB::table('ppb_line_manuscript_states')->where('assignment_id', $a->id)->first();
        if (! $state || ! hash_equals((string) $state->content_sha256, $hash)) {
            return false;
        }
        $previous = $retry ? $this->lastScore($a, $hash) : null;
        if ($state->score_typos !== null && $state->score_tone !== null) {
            if (($previous['source'] ?? null) !== 'fallback' || (int) $state->score_typos !== 20 || (int) $state->score_tone !== 10) {
                return false;
            }
        }
        $directMessage = $previous['dm'] ?? $directMessage;
        $key = (string) config('ppb_line.gpt_api_key');
        $model = (string) config($directMessage ? 'ppb_line.gpt_scoring_message_model' : 'ppb_line.gpt_scoring_liff_model', $directMessage ? 'gpt-5.4' : 'gpt-4o');
        if ($key === '' || $model === '') {
            return false;
        }
        $scores = null;
        try {
            $res = Http::withToken($key)->withoutRedirecting()->timeout(20)->post('https://api.openai.com/v1/chat/completions', [
                'model' => $model, 'temperature' => 0,
                'messages' => [['role' => 'user', 'content' => LegacyGptPrompts::scoring()."\n".$s->analysis_text]],
            ]);
            $raw = $res->json('choices.0.message.content');
            $scores = $res->successful() && is_string($raw)
                ? json_decode(preg_replace('/^```(?:json)?\s*(.*?)\s*```$/s', '$1', trim($raw)), true) : null;
            $valid = in_array($scores['typo'] ?? null, [0, 10, 20], true)
                && in_array($scores['tone'] ?? null, [0, 5, 10], true);
        } catch (\Throwable) {
            $valid = false;
        }

        // The audit event and scores must describe the same revision, even for a genuine 20/10.
        return DB::transaction(function () use ($a, $s, $hash, $state, $previous, $directMessage, $valid, $scores) {
            $submission = DB::table('ppb_submissions')->where('id', $s->id)->lockForUpdate()->first();
            if (! $submission || $submission->submitted_analyst_id !== $s->submitted_analyst_id
                || $submission->analysis_text !== $s->analysis_text || $submission->status !== $s->status) {
                return false;
            }
            $query = DB::table('ppb_line_manuscript_states')->where('assignment_id', $a->id)->where('content_sha256', $hash);
            $current = (clone $query)->lockForUpdate()->first();
            if (! $current || $current->score_typos !== $state->score_typos || $current->score_tone !== $state->score_tone
                || ($previous && $this->lastScore($a, $hash) !== $previous)) {
                return false;
            }
            $query->update(['score_defaults_sha256' => $hash, 'score_typos' => $valid ? $scores['typo'] : 20, 'score_tone' => $valid ? $scores['tone'] : 10, 'updated_at' => now()]);
            LineAudit::event($a->game_id, 'line.gpt_score', ['assignment_id' => $a->id, 'hash' => $hash,
                'source' => $valid ? 'ai' : 'fallback', 'dm' => $directMessage]);

            return $valid;
        });
    }

    private function site(): ?string
    {
        $site = (string) config('ppb_line.wp_site');
        // Production adapter is deliberately pinned; configuration cannot turn it into an SSRF proxy.
        return $site === 'https://csdatw.com' ? $site : null;
    }

    public function publishPending(PpbAssignment $hint, array $snapshot): void
    {
        if (isset($snapshot['hash'])) $this->publish($hint, $snapshot);
    }

    private function publish(PpbAssignment $hint, ?array $expected = null): ?string
    {
        $site = $this->site();
        $user = (string) config('ppb_line.wp_user'); $password = (string) config('ppb_line.wp_app_password');
        if (!$site || $user === '' || $password === '') return null;
        // Claim is durable before sending. A crash after send remains processing, blocking duplicates.
        $job = DB::transaction(function () use ($hint, $site, $expected) {
            $game = PpbGame::whereKey($hint->game_id)->lockForUpdate()->firstOrFail();
            $a = PpbAssignment::whereKey($hint->id)->lockForUpdate()->firstOrFail();
            $s = DB::table('ppb_submissions')->where('assignment_id', $a->id)->lockForUpdate()->sole();
            $state = DB::table('ppb_line_manuscript_states')->where('assignment_id', $a->id)->lockForUpdate()->first();
            if ($a->kind !== 'long' || $s->kind !== 'long') return null;
            if ($state?->wp_request_id && ! DB::table('ppb_publications')->where('game_id', $game->id)
                ->where('wp_post_id', 'line-'.$state->wp_request_id)->where('status', 'failed')->lockForUpdate()->first()) return null;
            $approvedUpdate = $s->status === 'approved' && $state && $state->wp_post_id
                && DB::table('ppb_publications')->where('game_id', $game->id)->where('wp_site', $site)
                    ->where('wp_post_id', (string) $state->wp_post_id)->where('status', 'published')->whereNotNull('verified_at')->exists();
            if (!$state || $state->wp_status !== 'pending' || (!in_array($s->status, ['submitted', 'changes_requested'], true) && !$approvedUpdate) || $game->status !== 'scheduled'
                || (int) $s->submitted_analyst_id !== (int) $a->current_analyst_id
                || !hash_equals((string) $state->content_sha256, hash('sha256', $s->analysis_text))) return null;
            $analyst = PpbAnalyst::whereKey($a->current_analyst_id)->where('status', 'active')
                ->when($expected !== null, fn ($query) => $query->lockForUpdate())->first();
            if (!$analyst || (int) $analyst->author_id <= 0 || !app(LinePolicy::class)->allowed((int) $analyst->id)) return null;
            // A concurrent upload or publication must not turn a recovery into an update or a second create.
            if ($expected !== null && PendingLong::inspect($a, $game, $s, $state, $analyst) !== $expected) return null;
            // Never adopt an old WP post/candidate/URL. Updates only use this adapter's verified V2 mapping.
            if ($state->wp_post_id && $state->wp_site !== $site) return null;
            $request = (string) Str::uuid();
            DB::table('ppb_line_manuscript_states')->where('assignment_id', $a->id)->update([
                'wp_status' => 'processing', 'wp_site' => $site, 'wp_request_id' => $request, 'updated_at' => now()]);
            DB::table('ppb_publications')->insert(['game_id' => $game->id, 'wp_site' => $site,
                'wp_post_id' => 'line-'.$request, 'status' => 'uploading', 'created_at' => now(), 'updated_at' => now()]);
            app(LongPublication::class)->phase($game->id, $a->id, $request, 'preparing');
            $slug = $state->wp_post_id ? null : $this->newSlug();
            LineAudit::event($game->id, 'line.publish_started', [
                'assignment_id' => $a->id, 'wp_request_id' => $request, 'slug' => $slug,
            ]);
            return compact('game', 'a', 's', 'state', 'analyst', 'request', 'slug');
        }); // No transaction retries around external calls.
        if (!$job) return null;
        $sent = false;
        $publication = app(LongPublication::class);
        try {
            $job['render_text']=app(LineRenderSnapshot::class)->prepare($job,fn()=>$this->renderInput($job['s']->analysis_text));
            $payload = $this->payload($job);
            $proof = DB::transaction(function () use ($job, $payload, $publication) {
                $publication->lockClaim($job, 'preparing');
                $archive = app(ManuscriptArchive::class);
                $version = $archive->latest('assignment', $job['a']->id);
                if (!$version) $archive->unavailable();
                if ($job['render_text'] !== $job['s']->analysis_text) $archive->attachAdjusted($version->id, $job['render_text']);
                $archive->attachRender($version->id, $payload['replacements']['{{content}}']);
                return $publication->prepare($job, $version, $payload);
            });
            $client = Http::withBasicAuth($user, $password)->withoutRedirecting()->timeout(30);
            $client->beforeSending(function () use (&$sent, $job, $publication) {
                DB::transaction(function () use ($job, $publication) {
                    $publication->lockClaim($job, 'prepared');
                    $publication->phase($job['game']->id, $job['a']->id, $job['request'], 'sending');
                });
                $sent = true;
            });
            $res = $client->post($site.'/wp-json/yl/v1/clone-from-template', $payload);
            $postId = $res->json('post_id');
            if (!$res->successful() || !(is_int($postId) && $postId > 0)) throw new \RuntimeException('LINE_WP_UNCERTAIN');
            if ($job['state']->wp_post_id && (int) $job['state']->wp_post_id !== $postId) throw new \RuntimeException('LINE_WP_ID_MISMATCH');
            if (!$job['state']->wp_post_id) {
                // A failed GET must not lose the ID returned by the create. This is not a verified binding.
                LineAudit::event($job['game']->id, 'line.publish_candidate', [
                    'assignment_id'=>$job['a']->id, 'wp_request_id'=>$job['request'], 'candidate'=>$postId,
                ]);
            }
            $verify = Http::withBasicAuth($user, $password)->withoutRedirecting()->timeout(15)
                ->get($site.'/wp-json/wp/v2/posts/'.$postId, ['context' => 'edit']);
            if (!$verify->ok()) throw new \RuntimeException('LINE_WP_UNVERIFIED');
            $result = $publication->verify($verify->json(), $proof, $postId, (int)$job['analyst']->author_id, $res->json());
            $published = DB::transaction(function () use ($job, $publication, $result) {
                $scope = $job['game'];
                DB::table('ppb_schedule_scopes')->insertOrIgnore(['month_key' => $scope->month_key, 'game_type' => $scope->game_type]);
                DB::table('ppb_schedule_scopes')->where('month_key', $scope->month_key)->where('game_type', $scope->game_type)->lockForUpdate()->first();
                $game = PpbGame::whereKey($scope->id)->lockForUpdate()->firstOrFail();
                $a = PpbAssignment::whereKey($job['a']->id)->lockForUpdate()->firstOrFail();
                $current = DB::table('ppb_line_manuscript_states')->where('assignment_id', $job['a']->id)->lockForUpdate()->first();
                if (!$current || $current->wp_status !== 'processing' || $current->wp_request_id !== $job['request']) {
                    LineAudit::event($scope->id, 'line.publish_late_result', ['assignment_id' => $job['a']->id]);
                    return false;
                }
                if (!$publication->finish($game, $a, $current, $result)) throw new \RuntimeException('LINE_WP_STALE');
                return true;
            });
            if ($published) {
                $publication->remember($job['game'], $hint->id, $result);
                return $result['url'];
            }
        } catch (\Throwable $e) {
            DB::transaction(function () use ($hint, $job, $sent, $site, $e) {
                $query = DB::table('ppb_line_manuscript_states')->where('assignment_id', $hint->id)
                    ->where('wp_request_id', $job['request']);
                if (!$query->where('wp_status', 'processing')->lockForUpdate()->first()) return;
                if (!$sent) {
                    DB::table('ppb_publications')->where('game_id', $hint->game_id)->where('wp_site', $site)
                        ->where('wp_post_id', 'line-'.$job['request'])->where('status', 'uploading')->delete();
                }
                $query->update(['wp_status'=>$sent ? 'uncertain' : 'pending',
                    'wp_request_id'=>$sent ? $job['request'] : null, 'updated_at'=>now()]);
                $event = !$sent ? 'line.publish_prepare_failed' :
                    ($e->getMessage() === 'LINE_WP_CONTENT_MISMATCH' ? 'line.publish_content_mismatch' : 'line.publish_uncertain');
                LineAudit::event($hint->game_id, $event, ['assignment_id'=>$hint->id, 'request_id'=>$job['request']]);
            });
        }
        return null;
    }

    public function adjust(string $text): string
    {
        if (!config('ppb_line.gpt_adjustment_enabled', false)) return $text;
        $key = (string) config('ppb_line.gpt_api_key'); $model = (string) config('ppb_line.gpt_adjustment_model');
        if ($key === '' || $model === '') return $text;
        try {
            // WPF:1098-1126, also supplied LLF gptAdjustment(): exact rule text.
            $rules = LegacyGptPrompts::adjustmentRules();
            $res = Http::withToken($key)->withoutRedirecting()->timeout(120)->post('https://api.openai.com/v1/chat/completions', [
                'model' => $model, 'messages' => [
                    ['role' => 'system', 'content' => '你是一位專業的運動彩券分析文編輯。請嚴格依照用戶提供的規則處理文章。只輸出處理後的文章內容，不加任何說明、備註或前言。'],
                    ['role' => 'user', 'content' => json_encode(['rules' => $rules, 'output_format' => '只輸出處理後的文章內容，不加任何說明或備註', 'article' => $text], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)],
                ],
            ]);
            if ($res->status() !== 200) return $text;
            $adjusted = $res->json('choices.0.message.content');
            if (!is_string($adjusted)) return $text;
            return $adjusted; // WPF:1159-1171: no ratio or line-count rejection.

        } catch (\Throwable $e) { return $text; } // Source fallback to original, never log response/key/article.
    }

    public function renderInput(string $text): string
    {
        try {
            return app(LongTextReader::class)->text(app(LongTextFormatter::class)->protectTitle($text, $this->adjust($text)));
        } catch (\Throwable $e) {
            return $text; // Title protection must not create an oversized, unreadable snapshot.
        }
    }

    private function payload(array $job): array
    {
        $game = $job['game']; $name = $job['analyst']->display_name ?: $job['analyst']->name;
        $times = app(GameStartTime::class);
        $fixture = $times->fixture($game);
        // WPF:888-895: use the bound fixture, otherwise the legacy matchup split.
        $parts=explode('@',(string)$game->matchup_text);$home=trim(end($parts));$away=trim(preg_replace('/.*\s/','',trim($parts[0])));
        if($fixture){$away=(string)$fixture->away_team;$home=(string)$fixture->home_team;}
        $matchup=$away.'&thinsp;@&thinsp;'.$home;
        $formatter = app(LongTextFormatter::class);
        $original = $job['s']->analysis_text;
        $formatted = $formatter->format($job['render_text'] ?? $original, $name,
            // WPF:898-902 / LLF:739-743: exact three-line header and thin-space entities.
            '運彩編號'.($game->lotteryNumber() ?? '8888').'｜&thinsp;'.$matchup,
            $times->articleTime($game, $fixture));
        $payload = ['template_id' => 20855, 'post_type' => 'post', 'post_status' => 'publish',
            'post_author' => (int) $job['analyst']->author_id, 'categories' => [117], 'tags' => [145, 151, 119],
            'post_title' => trim(preg_replace('/\s+/u', ' ', preg_replace('/<\/?[A-Za-z][A-Za-z0-9:-]*(?:\s[^<>]*?)?\s*\/?>/u', '', $formatted['title']))), 'replacements' => ['{{content}}' => $formatted['content']]];
        if ($job['state']->wp_post_id) $payload['target_post_id'] = (int) $job['state']->wp_post_id;
        else $payload['slug'] = $job['slug'];
        return $payload;
    }

    private function newSlug(): string
    {
        // WPF 924–954 counts picks, not WP IDs, requests or distinct URLs.
        $day = \Carbon\CarbonImmutable::now('Asia/Taipei')->startOfDay();
        $end = $day->addDay();
        $native = DB::table('ppb_submissions as s')->join('ppb_games as g', 'g.id', '=', 's.game_id')
            ->where('s.kind', 'long')->where('s.recommend_pick', '<>', '')
            ->where('g.recommended_at', '>=', $day->utc())->where('g.recommended_at', '<', $end->utc())->count();

        // The archive stores Taipei wall time. Count its pick only until a V2 copy has a value.
        $legacy = DB::table('ppb_legacy_pick_contents as p')
            ->where('p.kind', 'long')->where('p.recommend_pick', '<>', '')
            ->where('p.legacy_recommended_time', '>=', $day)->where('p.legacy_recommended_time', '<', $end)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('ppb_submissions as s')
                ->whereColumn('s.legacy_source_pick_id', 'p.source_pick_id')
                ->where('s.kind', 'long')->where('s.recommend_pick', '<>', ''))->count();

        return $day->format('md').'_L'.str_pad((string) ($native + $legacy + 1), 2, '0', STR_PAD_LEFT);
    }
}
