<?php

namespace App\Services\Ppb\Line;

use App\Models\{PpbAnalyst, PpbGame};
use App\Services\Ppb\ManuscriptStatus;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\{Cache, DB, Http, Log, Schema};
use Illuminate\Support\Str;

final class LateExpertUpdate
{
    public function __construct(private ExpertPublisher $publisher) {}

    public static function afterSave(int $game, int $submission, string $pick, string $body): void
    {
        if (ManuscriptStatus::incomplete($pick, $body)) return;

        $hash = AnalystPortal::draftHash($pick, $body);
        DB::afterCommit(static function () use ($game, $submission, $hash) {
            defer(static fn () => app(self::class)->run($game, $submission, hash: $hash), always: true);
        });
    }

    public function run(int $game, int $submission, ?int $expected = null, bool $preview = false, ?string $hash = null): string
    {
        $expert = null;
        $stage = 'lookup';
        try {
            if (!Schema::hasTable('ppb_game_expert_publications')) return 'unpublished';
            $publication = DB::table('ppb_game_expert_publications')->where('game_id', $game)->first();
            $expert = (int) ($publication->wp_expert_id ?? 0);
            if (!$expert && (!$publication || $publication->status === 'pending')) return 'unpublished';
            if (!$expert || ($expected !== null && $expert !== $expected) || $publication->wp_site !== 'https://csdatw.com') {
                throw new \RuntimeException();
            }
            $stage = 'configuration';
            if (!$this->publisher->enabled()) throw new \RuntimeException();

            $stage = 'busy';
            $result = Cache::lock('ppb:late-expert:'.$game, 160)->block(60,
                function () use ($game, $submission, $expert, $preview, $hash, &$stage) {
                    return $this->patch($game, $submission, $expert, $preview, $hash, $stage);
                });
        } catch (\Throwable) {
            $result = 'failed:'.$stage;
        }

        if (!$preview) {
            $details = ['submission_id'=>$submission, 'expert_id'=>$expert, 'result'=>$result];
            try {
                LineAudit::event($game, str_starts_with($result, 'failed:') ? 'line.expert_patch_failed' : 'line.expert_patch', $details);
            } catch (\Throwable) {
                Log::warning('EXPERT_PATCH_AUDIT_FAILED', ['game_id'=>$game] + $details);
            }
        }
        return $result;
    }

    private function patch(int $game, int $submission, int $expert, bool $preview, ?string $hash, string &$stage): string
    {
        $publication = DB::table('ppb_game_expert_publications')->where('game_id', $game)
            ->where('wp_site', 'https://csdatw.com')->where('wp_expert_id', $expert)->where('status', 'published');
        if (!$publication->exists()) throw new \RuntimeException();

        $stage = 'submission';
        $match = PpbGame::whereKey($game)->where('status', 'scheduled')->firstOrFail();
        $seat = collect($this->publisher->picks($match))->sole(fn ($p) => (int) $p->submission_id === $submission);
        // Superseded autosaves must not start another classification for the latest edit.
        if ($hash !== null && $hash !== AnalystPortal::draftHash((string) $seat->recommend_pick, (string) $seat->analysis_text)) {
            return 'superseded';
        }
        if (!in_array($seat->kind, ['pick','bonus'], true) || !in_array($seat->submission_status, ['submitted','approved'], true)
            || isset($seat->generatedLabel) || ManuscriptStatus::incomplete($seat->recommend_pick, $seat->analysis_text)
            || !app(LinePolicy::class)->allowed((int) $seat->current_analyst_id)) throw new \RuntimeException();
        $name = trim((string) PpbAnalyst::whereKey($seat->current_analyst_id)->where('status','active')->value('name'));
        $stage = 'byline';
        $authors = $match->assignments()->where('ppb_assignments.status','active')->where('kind',$seat->kind)
            ->join('ppb_analysts as author', 'author.id', '=', 'ppb_assignments.current_analyst_id')
            ->where('author.name', $name);
        if ($name === '' || $authors->count() !== 1) throw new \RuntimeException();

        $client = Http::withBasicAuth(config('ppb_line.wp_user'), config('ppb_line.wp_app_password'))
            ->withoutRedirecting()->timeout(20);
        $url = 'https://csdatw.com/wp-json/acf/v3/expert/'.$expert;
        $stage = 'read';
        $live = $this->read($client, $url);
        $stage = 'byline';
        if ($seat->kind === 'bonus') {
            if (trim((string) ($live['分析師Bonus'] ?? '')) !== $name) throw new \RuntimeException();
            $patch = ['Bonus推薦投注'=>$seat->recommend_pick, 'Bonus推薦短文'=>$seat->analysis_text];
        } else {
            $position = collect(range(1, 5))->sole(fn ($i) => trim((string) ($live['分析師'.$i] ?? '')) === $name);
            $stage = 'classification';
            $patch = $this->publisher->lateRecommendation($match, $seat, $position, $live);
        }
        $watch = array_keys($patch);
        if ($seat->kind === 'bonus') {
            $watch[] = '分析師Bonus';
        } else {
            for ($i = 1; $i <= 5; $i++) {
                array_push($watch, '分析師'.$i, '分析師'.$i.'推薦', '分析師'.$i.'推薦投注');
            }
        }
        $watched = array_flip($watch);
        $changes = array_diff_assoc($patch, array_intersect_key($live, $patch));
        if (!$changes) return 'unchanged';
        if ($preview) return 'preview '.implode('、', array_keys($changes));

        // Claim only the existing publication and recheck the submission after GPT.
        $stage = 'changed';
        $request = (string) Str::uuid();
        $previous = DB::transaction(function () use ($game, $publication, $request, $match, $seat) {
            $locked = PpbGame::whereKey($game)->lockForUpdate()->firstOrFail();
            $row = (clone $publication)->lockForUpdate()->firstOrFail();
            $keys = ['status','fixture_id','league','home_team','away_team','matchup_text','play_type','play_value','market_type'];
            if ($locked->only($keys) !== $match->only($keys)
                || collect($this->publisher->picks($locked))->firstWhere('id', $seat->id) != $seat) throw new \RuntimeException();
            (clone $publication)->update(['status'=>'processing','wp_request_id'=>$request,'updated_at'=>now()]);
            return $row;
        });
        try {
            $stage = 'remote_changed';
            $current = $this->read($client, $url);
            if (array_intersect_key($current, $watched) != array_intersect_key($live, $watched)) throw new \RuntimeException();
            $stage = 'write';
            if (!$client->post($url, ['fields'=>$changes])->successful()) throw new \RuntimeException();
            $stage = 'verify';
            $actual = $this->read($client, $url);
            if (array_diff_assoc($patch, array_intersect_key($actual, $patch))) throw new \RuntimeException();
            return 'updated';
        } finally {
            DB::table('ppb_game_expert_publications')->where('id', $previous->id)->where('status','processing')
                ->where('wp_request_id', $request)->update(['status'=>'published','wp_request_id'=>$previous->wp_request_id,'updated_at'=>now()]);
        }
    }

    private function read(PendingRequest $client, string $url): array
    {
        $response = $client->get($url);
        $acf = $response->json('acf');
        $fields = $response->json('fields');
        if (!$response->successful() || ($acf !== null && $fields !== null && $acf !== $fields)
            || !is_array($acf ?? $fields)) throw new \RuntimeException();
        return $acf ?? $fields;
    }
}
