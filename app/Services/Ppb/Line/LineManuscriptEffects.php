<?php
namespace App\Services\Ppb\Line;

use App\Models\{PpbAssignment, PpbAnalyst, PpbGame};
use App\Services\Ppb\{VerifiedWpRecorder, GameStartTime};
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
            // PIP:461-530 / LLF:97-143: uploads do not publish Experts.
            return null;
        }
        if (!config('ppb_line.wp_publish_enabled', false)) return null;
        return $this->publish($a);
    }

    private function score(PpbAssignment $a, bool $directMessage): void
    {
        $key = (string) config('ppb_line.gpt_api_key');
        $model = (string) config($directMessage?'ppb_line.gpt_scoring_message_model':'ppb_line.gpt_scoring_liff_model',$directMessage?'gpt-5.4':'gpt-4o');
        if ($key === '' || $model === '') return;
        $s = DB::table('ppb_submissions')->where('assignment_id', $a->id)->sole();
        $hash = hash('sha256', $s->analysis_text);
        $state = DB::table('ppb_line_manuscript_states')->where('assignment_id', $a->id)->first();
        if (!$state || $state->score_typos !== null || !hash_equals((string) $state->content_sha256, $hash)) return;
        try {
            $res = Http::withToken($key)->withoutRedirecting()->timeout(20)->post('https://api.openai.com/v1/chat/completions', [
                // LLF:964-1009 / WPF:1412: same five criteria, route-specific model.
                'model' => $model, 'temperature' => 0,
                'messages' => [['role'=>'user','content'=>LegacyGptPrompts::scoring()."\n".$s->analysis_text]],
            ]);
            $scores = json_decode(trim(preg_replace('/```json|```/', '', (string)$res->json('choices.0.message.content'))), true);
            if (!is_array($scores)) $scores=[];
            $scores += ['typo'=>20,'tone'=>10]; // LLF:122-128: missing-key defaults, no manuscript rejection.
            // Never apply a score to a newer overwrite. Keep AI scores separate from human ratings.
            DB::table('ppb_line_manuscript_states')->where('assignment_id', $a->id)->where('content_sha256', $hash)
                ->update(['score_typos' => $scores['typo'], 'score_tone' => $scores['tone'], 'updated_at' => now()]);
        } catch (\Throwable $e) {
            // LLF:122-128: absent scoring keys fall back to 20/10; never reject a stored manuscript.
            DB::table('ppb_line_manuscript_states')->where('assignment_id',$a->id)->where('content_sha256',$hash)->update(['score_typos'=>20,'score_tone'=>10,'updated_at'=>now()]);
        }
    }

    private function site(): ?string
    {
        $site = (string) config('ppb_line.wp_site');
        // Production adapter is deliberately pinned; configuration cannot turn it into an SSRF proxy.
        return $site === 'https://csdatw.com' ? $site : null;
    }

    private function publish(PpbAssignment $hint): ?string
    {
        $site = $this->site();
        $user = (string) config('ppb_line.wp_user'); $password = (string) config('ppb_line.wp_app_password');
        if (!$site || $user === '' || $password === '') return null;
        // Claim is durable before sending. A crash after send remains processing, blocking duplicates.
        $job = DB::transaction(function () use ($hint, $site) {
            $game = PpbGame::whereKey($hint->game_id)->lockForUpdate()->firstOrFail();
            $a = PpbAssignment::whereKey($hint->id)->lockForUpdate()->firstOrFail();
            $s = DB::table('ppb_submissions')->where('assignment_id', $a->id)->lockForUpdate()->sole();
            $state = DB::table('ppb_line_manuscript_states')->where('assignment_id', $a->id)->lockForUpdate()->first();
            if ($a->kind !== 'long' || $s->kind !== 'long') return null;
            if ($state && $state->wp_request_id && DB::table('ppb_publications')->where('wp_post_id', 'line-'.$state->wp_request_id)->where('status', '!=', 'failed')->exists()) return null;
            $approvedUpdate = $s->status === 'approved' && $state && $state->wp_post_id
                && DB::table('ppb_publications')->where('game_id', $game->id)->where('wp_site', $site)
                    ->where('wp_post_id', (string) $state->wp_post_id)->where('status', 'published')->whereNotNull('verified_at')->exists();
            if (!$state || $state->wp_status !== 'pending' || (!in_array($s->status, ['submitted', 'changes_requested'], true) && !$approvedUpdate) || $game->status !== 'scheduled'
                || (int) $s->submitted_analyst_id !== (int) $a->current_analyst_id
                || !hash_equals((string) $state->content_sha256, hash('sha256', $s->analysis_text))) return null;
            $analyst = PpbAnalyst::whereKey($a->current_analyst_id)->where('status', 'active')->first();
            if (!$analyst || (int) $analyst->author_id <= 0 || !app(LinePolicy::class)->allowed((int) $analyst->id)) return null;
            // Never adopt an old WP post/candidate/URL. Updates only use this adapter's verified V2 mapping.
            if ($state->wp_post_id && $state->wp_site !== $site) return null;
            $request = (string) Str::uuid();
            DB::table('ppb_line_manuscript_states')->where('assignment_id', $a->id)->update([
                'wp_status' => 'processing', 'wp_site' => $site, 'wp_request_id' => $request, 'updated_at' => now()]);
            DB::table('ppb_publications')->insert(['game_id' => $game->id, 'wp_site' => $site,
                'wp_post_id' => 'line-'.$request, 'status' => 'uploading', 'created_at' => now(), 'updated_at' => now()]);
            LineAudit::event($game->id, 'line.publish_started', ['assignment_id' => $a->id]);
            return compact('game', 'a', 's', 'state', 'analyst', 'request');
        }); // No transaction retries around external calls.
        if (!$job) return null;
        try {
            $job['render_text']=app(LineRenderSnapshot::class)->prepare($job,fn()=>$this->renderInput($job['s']->analysis_text));
            $payload = $this->payload($job);
            $archive=app(ManuscriptArchive::class);$version=$archive->latest('assignment',$job['a']->id);
            if(!$version)$archive->unavailable();
            if($job['render_text']!==$job['s']->analysis_text)$archive->attachAdjusted($version->id,$job['render_text']);
            $archive->attachRender($version->id,$payload['replacements']['{{content}}']);
            $res = Http::withBasicAuth($user, $password)->withoutRedirecting()->timeout(30)
                ->post($site.'/wp-json/yl/v1/clone-from-template', $payload);
            $postId = $res->json('post_id');
            if (!$res->successful() || !(is_int($postId) && $postId > 0)) throw new \RuntimeException('LINE_WP_UNCERTAIN');
            if ($job['state']->wp_post_id && (int) $job['state']->wp_post_id !== $postId) throw new \RuntimeException('LINE_WP_ID_MISMATCH');
            $verify = Http::withBasicAuth($user, $password)->withoutRedirecting()->timeout(15)
                ->get($site.'/wp-json/wp/v2/posts/'.$postId, ['context' => 'edit']);
            if (!$verify->successful() || $verify->json('id') !== $postId || $verify->json('status') !== 'publish'
                || $verify->json('author') !== (int) $job['analyst']->author_id) throw new \RuntimeException('LINE_WP_UNVERIFIED');
            if(!app(LongTextFormatter::class)->validPublishedContent($verify->json('content.raw'), $verify->json('content.rendered'))){
                LineAudit::event($job['game']->id,'line.publish_content_mismatch',['assignment_id'=>$job['a']->id,'request_id'=>$job['request']]);
                throw new \RuntimeException('LINE_WP_CONTENT_MISMATCH');
            }
            $verifiedUrl=null;
            foreach([$verify->json('link'),$res->json('view'),$res->json('link')] as $url){
                if(!is_string($url)||strlen($url)>2048||preg_match('/[\x00-\x20\x7f]/',$url)||!filter_var($url,FILTER_VALIDATE_URL))continue;
                $parts=parse_url($url);
                if(($parts['scheme']??null)==='https'&&($parts['host']??null)==='csdatw.com'&&!isset($parts['user'])&&!isset($parts['pass'])&&(!isset($parts['port'])||$parts['port']===443)){$verifiedUrl=$url;break;}
            }
            $published=DB::transaction(function () use ($job, $site, $postId, $verify, $version, $verifiedUrl) {
                $scope = $job['game'];
                DB::table('ppb_schedule_scopes')->insertOrIgnore(['month_key' => $scope->month_key, 'game_type' => $scope->game_type]);
                DB::table('ppb_schedule_scopes')->where('month_key', $scope->month_key)->where('game_type', $scope->game_type)->lockForUpdate()->first();
                PpbGame::whereKey($scope->id)->lockForUpdate()->firstOrFail();
                PpbAssignment::whereKey($job['a']->id)->lockForUpdate()->firstOrFail();
                $current = DB::table('ppb_line_manuscript_states')->where('assignment_id', $job['a']->id)->lockForUpdate()->first();
                if (!$current || $current->wp_status !== 'processing' || $current->wp_request_id !== $job['request']) {
                    LineAudit::event($scope->id, 'line.publish_late_result', ['assignment_id' => $job['a']->id]);
                    return false;
                }
                app(ManuscriptArchive::class)->attachPublished($version->id,(string)($verify->json('content.raw')?:($verify->json('content.rendered')??'')),new WpId('post',$postId));
                app(VerifiedWpRecorder::class)->recordVerifiedPublication($job['game'], $site, new WpId('post', $postId));
                DB::table('ppb_line_manuscript_states')->where('assignment_id', $job['a']->id)->where('wp_request_id', $job['request'])
                    ->update(['wp_status' => 'published', 'wp_post_id' => $postId, 'updated_at' => now()]);
                // WPF:485-490: long recommend_pick is the actual returned article link, never a guessed URL.
                if($verifiedUrl!==null)DB::table('ppb_submissions')->where('id',$job['s']->id)->update(['recommend_pick'=>$verifiedUrl,'updated_at'=>now()]);
                DB::table('ppb_publications')->where('wp_site', $site)->where('wp_post_id', 'line-'.$job['request'])
                    ->update(['status' => 'failed', 'updated_at' => now()]); // resolved placeholder, never a verified post
                LineAudit::event($scope->id, 'line.publish_verified', ['assignment_id' => $job['a']->id, 'post_id' => $postId, 'placeholder_number'=>$job['game']->lotteryNumber()===null]);
                return true;
            });
            if ($published && config('ppb_line.long_number_swap_enabled')) {
                app(LongNumberSwap::class)->remember($job['game'], $job['a']->id, $verify->json(), $payload['replacements']['{{content}}'], $payload['post_title']);
            }
            if($published)return $verifiedUrl;

        } catch (\Throwable $e) {
            DB::table('ppb_line_manuscript_states')->where('assignment_id', $hint->id)->where('wp_request_id', $job['request'])
                ->update(['wp_status' => 'uncertain', 'updated_at' => now()]);
            // Unresolved publication holds numbering; no automatic retry/create on timeout.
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
        // ID binding only: never select a different fixture by team names or nearest time.
        $times = app(GameStartTime::class);
        $fixture = $times->fixture($game);
        $start = $times->actual($game, $fixture) ?? $game->recommended_at;
        // WPF:888-895: use the bound fixture, otherwise the legacy matchup split.
        $parts=explode('@',(string)$game->matchup_text);$home=trim(end($parts));$away=trim(preg_replace('/.*\s/','',trim($parts[0])));
        if($fixture){$away=(string)$fixture->away_team;$home=(string)$fixture->home_team;}
        $matchup=$away.'&thinsp;@&thinsp;'.$home;
        $formatter = app(LongTextFormatter::class);
        $original = $job['s']->analysis_text;
        $formatted = $formatter->format($job['render_text'] ?? $original, $name,
            // WPF:898-902 / LLF:739-743: exact three-line header and thin-space entities.
            '運彩編號'.($game->lotteryNumber() ?? '8888').'｜&thinsp;'.$matchup,
            $start->tz('Asia/Taipei')->format('n月j日 H:i'));
        $payload = ['template_id' => 20855, 'post_type' => 'post', 'post_status' => 'publish',
            'post_author' => (int) $job['analyst']->author_id, 'categories' => [117], 'tags' => [145, 151, 119],
            'post_title' => trim(preg_replace('/\s+/u', ' ', preg_replace('/<\/?[A-Za-z][A-Za-z0-9:-]*(?:\s[^<>]*?)?\s*\/?>/u', '', $formatted['title']))), 'replacements' => ['{{content}}' => $formatted['content']]];
        if ($job['state']->wp_post_id) $payload['target_post_id'] = (int) $job['state']->wp_post_id;
        else {
            // WPF:924-935,953: today's long picks that already have an article link, plus one.
            $day=\Carbon\CarbonImmutable::now('Asia/Taipei')->startOfDay();
            $count=DB::table('ppb_line_manuscript_states as m')->join('ppb_assignments as a','a.id','=','m.assignment_id')->join('ppb_games as g','g.id','=','a.game_id')
                ->where('a.kind','long')->whereNotNull('m.wp_post_id')->where('g.recommended_at','>=',$day->utc())->where('g.recommended_at','<',$day->addDay()->utc())->count();
            $payload['slug']=now('Asia/Taipei')->format('md').'_L'.str_pad((string)($count+1),2,'0',STR_PAD_LEFT);
        }
        return $payload;
    }
}
