<?php
namespace App\Services\Ppb\Line;

use App\Models\{PpbAssignment,PpbGame,PpbAnalyst};
use App\Services\Ppb\GameMatchup;
use App\Services\Ppb\GameStartTime;
use Illuminate\Support\Facades\{DB,Http,Schema};
use Illuminate\Support\Str;

/** WPF:318-540. D8: one immutable Expert identity per game, not per pick. */
class ExpertPublisher
{
    public function acceptId(WpId $id): int {if($id->kind!=='expert')throw new \InvalidArgumentException('EXPERT_ID_REQUIRED');return $id->id;}
    public function existing(PpbGame $game): ?int
    {
        if(!Schema::hasTable('ppb_game_expert_publications'))return null;
        $id=DB::table('ppb_game_expert_publications')->where('game_id',$game->id)->value('wp_expert_id');
        return $id===null?null:(int)$id;
    }
    public function configured(): bool
    {
        return config('ppb_line.wp_expert_rest_base') === 'expert'
            && config('ppb_line.wp_site') === 'https://csdatw.com'
            && trim((string) config('ppb_line.wp_user')) !== ''
            && trim((string) config('ppb_line.wp_app_password')) !== '';
    }
    public function enabled(): bool
    {
        return config('ppb_line.enabled') && config('ppb_line.mode')==='production' && app(LinePolicy::class)->ready()
            && config('ppb_line.wp_publish_enabled') && $this->configured();
    }
    public function windowEnabled(): bool
    {
        return config('ppb_line.expert_window_publish_enabled') === true
            && app()->environment('production') && config('app.env') === 'production'
            && $this->enabled();
    }

    // Preview and the locked write must agree on which identities are safe to use.
    public function windowAction(?object $row): string
    {
        if (!$row) return 'create';
        if ($row->status === 'processing') return 'skipped';
        if ($row->wp_site !== 'https://csdatw.com') return 'uncertain';
        if ((int) $row->wp_expert_id > 0) return 'update';

        return $row->status === 'pending' && $row->wp_expert_id === null ? 'create' : 'uncertain';
    }

    public function publishWindowGame(PpbGame $game): string
    {
        return $this->windowEnabled() ? $this->send($game, true) : 'configuration_error';
    }

    public function republishExisting(PpbGame $game): void
    {
        // ADM:1482-1485: backend saving updates only an existing game Expert.
        if($this->existing($game)!==null)$this->publish($game);
    }
    public function publish(PpbGame|PpbAssignment $hint, array $requiredDrafts = []): string
    {
        return $this->enabled() ? $this->send($hint, requiredDrafts: $requiredDrafts) : 'configuration_error';
    }

    /** Simulate the takeover before writing anything. Freeze GPT decisions for replay under lock. */
    public function recoveryPlan(PpbGame $game, array $rows, int $assignment, ?array $draft): array
    {
        $proposed = array_map(fn ($row) => clone $row, $rows);
        foreach ($proposed as $p) {
            if ($p->id == $assignment && $draft !== null) {
                $p->current_analyst_id = 18;
                $p->submission_status = 'submitted';
                $p->recommend_pick = $draft['title'];
                $p->analysis_text = $draft['body'];
                $p->generatedLabel = $draft['label'];
            }
        }
        $classification = null;
        $positions = [];
        $payload = $this->buildPayload($game, $proposed, $classification, $positions);
        // Recovery never renames the Expert. Number-correction flows still sync their titles.
        unset($payload['post']['title']);

        return compact('payload', 'classification', 'positions');
    }

    public function matchesPlan(PpbGame $game, array $rows, array $plan): bool
    {
        $classification = $plan['classification'];
        $payload = $this->buildPayload($game, $rows, $classification, $positions);
        unset($payload['post']['title']);

        return $payload === $plan['payload'] && (!isset($plan['positions']) || $positions === $plan['positions']);
    }

    public function updateRecovered(PpbGame $game, int $assignment, object $expected, array $plan): string
    {
        return $this->enabled() ? $this->send($game, requiredDrafts: [$assignment], expected: $expected, plan: $plan) : 'configuration_error';
    }

    /** Human corrections have no generated draft. Require the exact existing identity and locked payload. */
    public function updateExistingPlan(PpbGame $game, object $expected, array $plan): string
    {
        if (!$this->enabled() || empty($expected->wp_expert_id) || empty($plan['payload'])) return 'configuration_error';

        return $this->send($game, expected: $expected, plan: $plan);
    }

    private function send(PpbGame|PpbAssignment $hint, bool $window = false, array $requiredDrafts = [], ?object $expected = null, ?array $plan = null): string
    {
        $gameId=$hint instanceof PpbAssignment?$hint->game_id:$hint->id;
        $job=DB::transaction(function()use($gameId,$window,$requiredDrafts,$expected,$plan){
            $game=PpbGame::whereKey($gameId)->lockForUpdate()->firstOrFail();
            $row=DB::table('ppb_game_expert_publications')->where('game_id',$gameId)->lockForUpdate()->first();
            if ($expected && (!$row?->wp_expert_id || $row != $expected)) return 'skipped';
            if ($window && $game->status !== 'scheduled') return 'skipped';
            $action = $this->windowAction($row);
            if (!in_array($action, ['create', 'update'], true)) return $action;
            $seats = $game->assignments()->where('status','active')->orderBy('id')->lockForUpdate()->get();
            app(AssignmentManuscripts::class)->bindImports($seats);
            // Recovery must match the committed submissions before claiming the update.
            $prepared = null;
            if ($requiredDrafts || $plan) {
                $prepared = $this->picks($game);
                $saved = array_filter($prepared, fn ($p) => isset($p->generatedLabel));
                if (array_diff($requiredDrafts, array_column($saved, 'id'))) return 'drafts_missing';
            }
            if ($plan && !$this->matchesPlan($game, $prepared, $plan)) return 'skipped';
            $request=(string)Str::uuid();$values=['status'=>'processing','wp_request_id'=>$request,'updated_at'=>now()];
            if($row)DB::table('ppb_game_expert_publications')->where('id',$row->id)->update($values);
            else DB::table('ppb_game_expert_publications')->insert($values+['game_id'=>$gameId,'wp_site'=>'https://csdatw.com','created_at'=>now()]);
            return compact('game','row','request','prepared');
        });
        if (is_string($job)) return $job;
        $claim = fn () => DB::table('ppb_game_expert_publications')->where('game_id', $gameId)
            ->where('wp_request_id', $job['request']);
        $sent = false;
        try{
            // No external request in a DB transaction. Unknown creates are never resent; known identities use PUT.
            $payload = $plan['payload'] ?? ($job['prepared'] === null
                ? $this->payload($job['game']) : $this->buildPayload($job['game'], $job['prepared']));
            $client=Http::withBasicAuth(config('ppb_line.wp_user'),config('ppb_line.wp_app_password'))->withoutRedirecting()->timeout(30);
            $client->beforeSending(function () use (&$sent) { $sent = true; });
            $base='https://csdatw.com/wp-json/wp/v2/expert';$id=$job['row']?->wp_expert_id;
            if($id!==null){$res=$client->put($base.'/'.$id,$payload['post']);if(!$res->successful())throw new \RuntimeException();}
            else{
                $res=$client->post($base,$payload['post']);$id=$res->json('id');
                if($res->status()!==201||!is_int($id)||$id<=0)throw new \RuntimeException();
                // WPF:525: persist the identity immediately, before the second ACF request.
                if (!$claim()->where('status', 'processing')->whereNull('wp_expert_id')
                    ->update(['wp_expert_id'=>$id,'updated_at'=>now()])) return 'uncertain';
            }
            $acf=$client->post('https://csdatw.com/wp-json/acf/v3/expert/'.$id,['fields'=>$payload['fields']]);
            if(!$acf->successful())throw new \RuntimeException();
            if (!$claim()->where('status', 'processing')->update([
                'status'=>'published','payload_sha256'=>hash('sha256',json_encode($payload,JSON_THROW_ON_ERROR)),'updated_at'=>now()])) return 'uncertain';
            // WPF:508-540: HTTP status only; no author readback and no game-publication latch.
            LineAudit::event($gameId,'line.expert_published',['expert_id'=>(int)$id]);
            return $job['row']?->wp_expert_id ? 'updated' : 'created';
        }catch(\Throwable $e){
            // Decide from the persisted identity, not an uncommitted/ambiguous POST response.
            $retry=DB::transaction(function()use($gameId,$job,$sent){
                $row=DB::table('ppb_game_expert_publications')->where('game_id',$gameId)->where('wp_request_id',$job['request'])->lockForUpdate()->first();
                if (!$row || $row->status !== 'processing') return null;
                $known=!$sent || $row->wp_expert_id!==null;
                DB::table('ppb_game_expert_publications')->where('id',$row->id)->update(['status'=>$known?'pending':'uncertain','updated_at'=>now()]);
                return $known;
            });
            if($retry!==null)LineAudit::event($gameId,$retry?'line.expert_retry_pending':'line.expert_uncertain', $sent ? [] : [
                'reason'=>$e->getMessage() === 'LINE_EXPERT_SUBMISSION_CONFLICT' ? 'LINE_EXPERT_SUBMISSION_CONFLICT' : 'LINE_EXPERT_PREPARE_FAILED',
            ]);
            return $retry ? 'pending' : 'uncertain';
        }
    }
    public function picks(PpbGame $game): array
    {
        // Preview and substitute preparation are read-only. Only a real claim binds history.
        $seats = $game->assignments()->where('status', 'active')->orderBy('id')->get();
        $grouped = app(AssignmentManuscripts::class)->batch($seats);
        $archives = DB::table('ppb_legacy_pick_contents')->where('game_id', $game->id)
            ->whereIn('source_pick_id', $grouped->collapse()->pluck('legacy_source_pick_id')->filter())
            ->get()->keyBy('source_pick_id');
        $picks = [];
        foreach ($seats as $seat) {
            $rows = $grouped->get($seat->id);
            $s = $rows?->first();
            if ($s && ($rows->count() !== 1 || $s->game_id != $game->id || $s->kind !== $seat->kind
                || $s->submitted_analyst_id != $seat->current_analyst_id)) {
                throw new \RuntimeException('LINE_EXPERT_SUBMISSION_CONFLICT');
            }
            $archive = $archives->get($s?->legacy_source_pick_id);
            if ($archive?->kind !== $seat->kind) $archive = null;
            $imported = $s?->status === 'legacy_imported';
            $picks[] = (object) [
                'id' => $seat->id, 'kind' => $seat->kind,
                'current_analyst_id' => $seat->current_analyst_id,
                'original_analyst_id' => $seat->original_analyst_id,
                'submission_id' => $s?->id, 'submission_status' => $s?->status,
                'legacy_is_substitute' => $archive?->legacy_is_substitute,
                'recommend_pick' => $imported ? $archive?->recommend_pick : $s?->recommend_pick,
                'analysis_text' => $imported ? $archive?->short_analysis : $s?->analysis_text,
            ];
        }
        // Preserve the generated market. Byline selection happens later for all picks.
        // A later human edit must never inherit obsolete classification metadata.
        $byId = collect($picks)->keyBy('id');
        if ($byId->contains(fn ($p) => (int) $p->current_analyst_id === 18)) {
            $events = DB::table('ppb_schedule_events')->where('game_id', $game->id)
                ->where('event', 'line.manuscript_submitted')->orderBy('id')->pluck('detail_json');
            foreach ($events as $json) {
                $event = json_decode($json, true);
                $p = $byId->get($event['assignment_id'] ?? null);
                if (!$p || (int) $p->current_analyst_id !== 18 || !\App\Services\Ppb\ManuscriptStatus::formal($p->submission_status)) continue;
                unset($p->generatedLabel);
                if (($event['actor_boundary'] ?? null) === 'automatic' && $event['submission_id'] == $p->submission_id
                    && $event['payload_sha256'] === AnalystPortal::draftHash((string) $p->recommend_pick, (string) $p->analysis_text)) {
                    $p->generatedLabel = $event['label'];
                }
            }
        }
        return $picks;
    }
    private function recommends(array $info, array $normal): array
    {
        // D13: one call for all recommendations; D15 fixes legacy PHP 5.6 string indexing.
        $fallback=['majority'=>'特殊玩法','_failed'=>true];for($i=1;$i<=5;$i++)$fallback['analyst'.$i]=['recommend'=>'特殊玩法','recommend_pick'=>'特殊玩法'];
        $inputs = array_column($normal, 'recommend_pick');
        if(!config('ppb_line.gpt_api_key'))return $fallback;
        try{
            $body=['model'=>'gpt-5.4','messages'=>[
                ['role'=>'system','content'=>'你是運動彩券分析助手，只輸出 JSON，不輸出任何說明。'],
                ['role'=>'user','content'=>ExpertRecommendPrompt::make($info,array_map(fn($p)=>['recommend_pick'=>$p->recommend_pick],$normal))]],
                'max_completion_tokens'=>300,'response_format'=>['type'=>'json_object']];
            $res=Http::withToken(config('ppb_line.gpt_api_key'))->withoutRedirecting()->timeout(30)->withBody(json_encode($body,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'application/json')->post('https://api.openai.com/v1/chat/completions');
            $text=$res->json('choices.0.message.content');if(!is_string($text))return $fallback;
            // WPF:745-746: an empty decoded object/array is falsy and uses the D15 fallback.
            $data=json_decode($text,true);if(!($data && is_array($data)))return $fallback;
            // Owner request 2026-12-16 (pt273u): normalize seats and compute 合盤推薦 in PHP; GPT majority is ignored.
            return ExpertRecommendConsensus::apply($info, $inputs, $data);
        }catch(\Throwable $e){return $fallback;}
    }
    /** Classify only the changed pick. The other votes come from the live, already sorted cards. */
    public function lateRecommendation(PpbGame $game, object $submission, int $position, array $live): array
    {
        $info = GameMatchup::resolve($game, app(GameStartTime::class)->fixture($game)) + [
            'matchup'=>(string) $game->matchup_text, 'play_type'=>$game->play_type,
            'market_type'=>$game->market_type, 'play_value'=>$game->play_value,
        ];
        $result = $this->recommends($info, [$submission]);
        $pick = $result['analyst1'] ?? null;
        if (!empty($result['_failed']) || empty($pick['recommend']) || empty($pick['recommend_pick'])) {
            throw new \RuntimeException('classification_failed');
        }
        $inputs = $votes = [];
        for ($i = 1; $i <= 5; $i++) {
            $prefix = '分析師'.$i;
            $vote = $i === $position ? $pick : [
                'recommend'=>(string) ($live[$prefix.'推薦'] ?? ''),
                'recommend_pick'=>(string) ($live[$prefix.'推薦投注'] ?? ''),
            ];
            $inputs[] = $i === $position ? $submission->recommend_pick : ($vote['recommend_pick'] ?: $vote['recommend']);
            $votes['analyst'.$i] = $vote;
        }
        $majority = ExpertRecommendConsensus::apply($info, $inputs, $votes)['majority'];

        return ['分析師'.$position.'推薦'=>$pick['recommend'], '分析師'.$position.'推薦投注'=>$pick['recommend_pick'],
            '分析師'.$position.'推薦短文'=>$submission->analysis_text, '合盤推薦'=>$majority];
    }

    /** WPF:555-607, stable ties preserve the original id order (owner-noted difference). */
    public static function score(string $rec): int
    {
        return (str_contains($rec,'大')?100:(str_contains($rec,'小')?200:300))
            +(str_contains($rec,'主')?10:(str_contains($rec,'客')?20:(str_contains($rec,'和')?30:0)))
            +(str_contains($rec,'是')?1:(str_contains($rec,'否')?2:0));
    }
    public static function sortAnalysts(array $items): array
    {
        usort($items,fn($a,$b)=>($a['is_empty']<=>$b['is_empty'])?:((empty($a['recommend'])<=>empty($b['recommend']))?:((self::score((string)$a['recommend'])<=>self::score((string)$b['recommend']))?:($a['index']<=>$b['index']))));
        return $items;
    }
    public function payload(PpbGame $game): array
    {
        return $this->buildPayload($game, $this->picks($game));
    }

    private function buildPayload(PpbGame $game, array $all, ?array &$classification = null, ?array &$positions = null): array
    {
        // Neither incomplete drafts nor stale events can supply an unpublished version.
        foreach ($all as $slot) {
            if (!\App\Services\Ppb\ManuscriptStatus::formal($slot->submission_status)) {
                unset($slot->generatedLabel);
                $slot->recommend_pick = $slot->analysis_text = null;
            }
        }
        if (array_filter($all, fn ($slot) => isset($slot->generatedLabel))) {
            $profile = PpbAnalyst::find(18);
            $subName = trim((string) $profile?->name) ?: '潔西';
            $subPhoto = trim((string) $profile?->wp_photo) ?: '15950';
        }
        $normal=array_values(array_filter($all,fn($p)=>$p->kind==='pick'));
        $clock = app(GameStartTime::class);
        $fixture = $clock->fixture($game);
        $match = GameMatchup::resolve($game, $fixture);
        $info = $match + [
            'matchup' => (string) $game->matchup_text, 'play_type' => $game->play_type,
            'market_type' => $game->market_type, 'play_value' => $game->play_value,
        ];
        $classification ??= $this->recommends($info, $normal);
        $recs = $classification;
        $items = [];
        foreach ($normal as $index => $slot) {
            if (isset($slot->generatedLabel)) {
                $recs['analyst'.($index+1)]=['recommend'=>$slot->generatedLabel,'recommend_pick'=>$slot->recommend_pick];
            }
        }
        if (array_filter($normal,fn($p)=>isset($p->generatedLabel))) {
            $recs=ExpertRecommendConsensus::apply($info,array_column($normal,'recommend_pick'),$recs);
        }
        for($i=0;$i<5;$i++){
            $p=$normal[$i]??null;
            // D17 / WPF:422-430: an unassigned slot never reads GPT recommendations.
            if(!$p){$items[]=['name'=>'','photo'=>'','recommend'=>'','recommend_pick'=>'','short_analysis'=>'','is_empty'=>true,'index'=>$i];continue;}
            $rec=$recs['analyst'.($i+1)]??['recommend'=>'','recommend_pick'=>''];
            $generated = isset($p->generatedLabel);
            if ($generated) {
                // Keep the generated recommendation verbatim, independent of the byline.
                $rec = ['recommend' => $p->generatedLabel, 'recommend_pick' => $p->recommend_pick];
                $name = $subName;
                $photo = $subPhoto;
            } else {
                $profile = PpbAnalyst::find($p->current_analyst_id);
                $name = (string) $profile?->name;
                $photo = (string) $profile?->wp_photo;
            }
            // WPF:373-401: replacement only for is_substitute >1 and duplicate same-analyst picks.
            $completed=(int)$p->current_analyst_id!==(int)$p->original_analyst_id;
            // C2 / ADM:626-633: a cleared substitute marker is is_substitute=0, so no replacement.
            $cleared=isset($p->submission_id)&&isset(\App\Services\Ppb\Evaluation\AttendanceWaivers::clearedSubmissions([(int)$game->id])[(int)$p->submission_id]) || isset(\App\Services\Ppb\Evaluation\AttendanceWaivers::clearedAssignments([(int)$game->id])[(int)$p->id]);
            $sub=$cleared?0:(int)($completed?$p->original_analyst_id:($p->legacy_is_substitute??0));
            $count=count(array_filter($normal,fn($n)=>(int)$n->current_analyst_id===(int)$p->current_analyst_id));
            if($sub>1 && $count>1){
                $native=$completed?$sub:(app(\App\Services\Ppb\Evaluation\EvaluationSubjects::class)->mappings()[$sub]??$sub);
                if ($original = PpbAnalyst::find($native)) {
                    $name = (string) $original->name;
                    $photo = (string) $original->wp_photo;
                }
            }
            // WPF:404-413: compare final displayed names of earlier non-empty picks before sorting.
            $prior = array_column(array_filter($items, fn ($item) => !$item['is_empty']), 'name');
            if ($name !== '' && in_array($name, $prior, true)) {
                $name = '潔西';
                $photo = '15950';
            }
            $items[]=['name'=>$name,'photo'=>$photo,'recommend'=>$rec['recommend']??'','recommend_pick'=>(string)($rec['recommend_pick']??''),'short_analysis'=>(string)$p->analysis_text,'is_empty'=>false,'index'=>$i];
        }
        $items=self::sortAnalysts($items);
        // Trace attribution through the normal recommendation sort, without changing the WP payload.
        $positions = [];
        foreach ($items as $offset => $item) {
            if (!$item['is_empty']) $positions[$normal[$item['index']]->id] = $offset + 1;
        }
        $start = $clock->actual($game, $fixture) ?? $game->recommended_at;
        $number=$game->lotteryNumber();$number=empty($number)?'8888':$number;
        // WPF:325,342-345: fixture binding, never fuzzy team/time lookup.
        $fields=['賽事編號'=>$number,'日期'=>$start?->tz('Asia/Taipei')->format('Y-m-d H:i:s')??'','聯盟'=>$match['league'],'賽事主隊'=>$match['home'],'賽事客隊'=>$match['away']];
        foreach($items as $i=>$item){$n=$i+1;foreach([''=>'name','照片'=>'photo','推薦'=>'recommend','推薦投注'=>'recommend_pick','推薦短文'=>'short_analysis'] as $suffix=>$key)$fields['分析師'.$n.$suffix]=$item[$key];$fields['分析師'.$n.'狀態']='正常';}
        $fields['合盤推薦']=$recs['majority']??'特殊玩法';$bonus=current(array_filter($all,fn($p)=>$p->kind==='bonus'))?:null;
        $b=$bonus&&!isset($bonus->generatedLabel)?PpbAnalyst::find($bonus->current_analyst_id):null;
        $fields+=['分析師Bonus'=>isset($bonus->generatedLabel)?$subName:($b?->name??''),'分析師bonus照片'=>isset($bonus->generatedLabel)?$subPhoto:(string)($b?->wp_photo??''),'分析師bonus狀態'=>isset($bonus->generatedLabel)?'正常':'連勝中','Bonus推薦投注'=>(string)($bonus?->recommend_pick??''),'Bonus推薦短文'=>(string)($bonus?->analysis_text??'')];
        $long=$game->has_long_article ? (current(array_filter($all,fn($p)=>$p->kind==='long')) ?: null) : null;$fields['有長文']=$long?1:0;
        if($long)$fields['長文連結']=(string)$long->recommend_pick;
        return ['post'=>['title'=>now('Asia/Taipei')->format('Ymd').'_'.$number,'status'=>'publish','content'=>''],'fields'=>$fields];
    }
}
