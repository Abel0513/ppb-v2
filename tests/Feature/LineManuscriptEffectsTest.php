<?php
namespace Tests\Feature;

use App\Services\Ppb\Line\LineManuscriptEffects;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\{DB, Http};
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

class LineManuscriptEffectsTest extends TestCase
{
    use LineBusinessFixture;
    private function productionEffects(): void
    {
        config(['ppb_line.mode'=>'production','ppb_line.provider_id'=>'200','ppb_line.channel_id'=>'201','ppb_line.production_analyst_ids'=>[7],
            'ppb_line.gpt_api_key'=>'synthetic-key','ppb_line.gpt_model'=>'synthetic-model',
            'ppb_line.wp_site'=>'https://csdatw.com','ppb_line.wp_user'=>'synthetic-user','ppb_line.wp_app_password'=>'synthetic-password']);
    }
    public function test_test_realm_cannot_send_even_with_both_flags_and_production_configuration(): void
    {
        $this->businessDatabase();config(['ppb_line.gpt_scoring_enabled'=>true,'ppb_line.wp_publish_enabled'=>true,'ppb_line.gpt_adjustment_enabled'=>true,'ppb_line.gpt_adjustment_model'=>'synthetic',
            'ppb_line.wp_site'=>'https://csdatw.com','ppb_line.wp_user'=>'synthetic','ppb_line.wp_app_password'=>'synthetic','ppb_line.gpt_api_key'=>'synthetic','ppb_line.gpt_model'=>'synthetic']);
        Http::swap((new Factory)->preventStrayRequests()->fake(['*'=>Http::response(['post_id'=>123,'choices'=>[['message'=>['content'=>'{"typo":20,"tone":10}']]]])]));
        $this->sendManuscript(3)->assertOk();$this->sendManuscript(1,true)->assertOk();
        self::assertSame(2,DB::table('ppb_line_manuscript_states')->where('wp_status','pending')->count());Http::assertNothingSent();
    }
    public function test_production_flags_off_never_send_and_defaults_are_off(): void
    {
        $this->businessDatabase();$this->sendManuscript(3)->assertOk();$this->sendManuscript(1,true)->assertOk();
        $this->productionEffects();Http::swap((new Factory)->preventStrayRequests()->fake(['*'=>Http::response(['post_id'=>123,'choices'=>[['message'=>['content'=>'{"typo":20,"tone":10}']]]])]));
        $effects=app(LineManuscriptEffects::class);$effects->run(3);$effects->run(1);Http::assertNothingSent();
        $c=require config_path('ppb_line.php');self::assertFalse($c['enabled']);self::assertFalse($c['gpt_scoring_enabled']);self::assertFalse($c['wp_publish_enabled']);self::assertFalse($c['gpt_adjustment_enabled']);
    }
    public function test_gpt_stores_only_valid_two_scores_and_does_not_publish_or_rescore_receipt(): void
    {
        $this->businessDatabase();$this->sendManuscript(3)->assertOk();$this->productionEffects();config(['ppb_line.gpt_scoring_enabled'=>true]);
        Http::swap((new Factory)->preventStrayRequests()->fake(['https://api.openai.com/v1/chat/completions'=>Http::response(['choices'=>[['message'=>['content'=>'{"typo":10,"tone":5}']]]])]));
        $effects=app(LineManuscriptEffects::class);$effects->run(3);$effects->run(3);
        $state=DB::table('ppb_line_manuscript_states')->where('assignment_id',3)->first();
        self::assertSame(10,$state->score_typos);self::assertSame(5,$state->score_tone);self::assertSame('pending',$state->wp_status);
        $records=app(\App\Services\Ppb\Evaluation\LocalEvaluationData::class)->records();
        self::assertSame(10,$records->first()['score_typos']);self::assertSame(5,$records->first()['score_language_appropriateness']);
        self::assertSame(195.0, (new \App\Services\Ppb\Evaluation\LegacyScheduleCalculator)->monthlyRecordTotal($records->first()));
        Http::assertSentCount(1);Http::assertSent(fn($r)=>$r->url()==='https://api.openai.com/v1/chat/completions'&&$r['model']==='gpt-4o');
    }
    public function test_workbench_scores_pick_and_bonus_once_per_body_and_preserves_scores_on_recommendation_edits(): void
    {
        $this->businessDatabase();
        DB::table('ppb_games')->update(['starts_at'=>now('UTC')->addHours(2)]);
        $testConfig = config('ppb_line');
        $this->productionEffects();
        config(['ppb_line.gpt_scoring_enabled'=>true]);
        Http::swap((new Factory)->preventStrayRequests()->fake(['https://api.openai.com/v1/chat/completions'=>Http::response([
            'choices'=>[['message'=>['content'=>'{"typo":10,"tone":5}']]],
        ])]));
        $save = fn ($body, $pick) => app(\App\Services\Ppb\Line\WorkbenchAutosave::class)->save(7, [
            'pick_id'=>3, 'revision_token'=>$this->token(3), 'recommend_pick'=>$pick, 'short_analysis'=>$body,
        ]);
        foreach (['pick','bonus'] as $kind) {
            DB::table('ppb_assignments')->where('id',3)->update(['kind'=>$kind]);
            DB::table('ppb_submissions')->where('id',3)->update(['kind'=>$kind]);
            $save($kind.' 正文', '推主');
            $this->assertDatabaseHas('ppb_line_manuscript_states', ['assignment_id'=>3, 'score_typos'=>null, 'score_tone'=>null]);
            defer()->invoke(); // Direct service calls have no HTTP kernel to terminate.
            $save($kind.' 正文', '推客');
            defer()->invoke();
            $this->assertDatabaseHas('ppb_line_manuscript_states', ['assignment_id'=>3, 'content_sha256'=>hash('sha256', $kind.' 正文'),
                'score_typos'=>10, 'score_tone'=>5, 'score_defaults_sha256'=>hash('sha256', $kind.' 正文')]);
        }
        Http::assertSentCount(2);
        config(['ppb_line'=>$testConfig]);
        $this->sendManuscript(3, false, ['short_analysis'=>'bonus 正文', 'recommend_pick'=>'再改推薦'])->assertOk();
        $this->assertDatabaseHas('ppb_line_manuscript_states', ['assignment_id'=>3, 'score_typos'=>10, 'score_tone'=>5]);
        $this->sendManuscript(3)->assertOk();
        $this->assertDatabaseHas('ppb_line_manuscript_states', ['assignment_id'=>3, 'score_typos'=>null, 'score_tone'=>null]);
    }

    public function test_gpt_response_cannot_attach_to_overwritten_text(): void
    {
        $this->businessDatabase();$this->sendManuscript(3)->assertOk();$this->productionEffects();config(['ppb_line.gpt_scoring_enabled'=>true]);
        Http::swap((new Factory)->preventStrayRequests()->fake(function(){
            DB::table('ppb_line_manuscript_states')->where('assignment_id',3)->update(['content_sha256'=>hash('sha256','newer')]);
            return Http::response(['choices'=>[['message'=>['content'=>'{"typo":20,"tone":10}']]]]);
        }));
        app(LineManuscriptEffects::class)->run(3);self::assertNull(DB::table('ppb_line_manuscript_states')->where('assignment_id',3)->value('score_typos'));Http::assertSentCount(1);
    }
    public function test_long_reupload_updates_same_verified_v2_post_and_preserves_number_lock(): void
    {
        $this->businessDatabase();$this->sendManuscript(1,true)->assertOk();$this->productionEffects();config(['ppb_line.wp_publish_enabled'=>true]);
        $payloads=[];
        Http::swap((new Factory)->preventStrayRequests()->fake(function($r)use(&$payloads){
            if($r->method()==='POST'){$payloads[]=$r->data();return Http::response(['post_id'=>123]);}
            return Http::response(['id'=>123,'slug'=>'1231_l01-2','link'=>'https://csdatw.com/1231_l01-2/','status'=>'publish','author'=>17,'content'=>['raw'=>DB::table('ppb_manuscript_versions')->latest('id')->value('render_html')]]);
        }));
        $effects=app(LineManuscriptEffects::class);$effects->run(1);$effects->run(1);
        self::assertCount(1,$payloads);self::assertArrayNotHasKey('target_post_id',$payloads[0]);
        self::assertSame('1231_L01',$payloads[0]['slug']);self::assertSame([117],$payloads[0]['categories']);
        self::assertStringNotContainsString('<script>',$payloads[0]['replacements']['{{content}}']);
        self::assertStringContainsString('&lt;script&gt;',$payloads[0]['replacements']['{{content}}']);
        self::assertSame('published',DB::table('ppb_line_manuscript_states')->where('assignment_id',1)->value('wp_status'));
        $lock=DB::table('ppb_games')->value('wp_locked_at');self::assertNotNull($lock);
        // Return to test realm solely to exercise authenticated HTTP overwrite without any external request.
        config(['ppb_line.mode'=>'test','ppb_line.provider_id'=>'100','ppb_line.channel_id'=>'101']);$this->withSession(['ppb_line_identity'=>$this->lineIdentity()]);
        $this->sendManuscript(1,true,['text'=>'第二版'])->assertOk();
        $this->productionEffects();$effects->run(1);
        self::assertCount(2,$payloads);self::assertSame(123,$payloads[1]['target_post_id']);self::assertArrayNotHasKey('slug',$payloads[1]);
        self::assertSame($lock,DB::table('ppb_games')->value('wp_locked_at'));Http::assertSentCount(4);
        self::assertSame(1,DB::table('ppb_publications')->where('wp_post_id','123')->where('status','published')->count());
    }
    public function test_uncertain_publish_never_blindly_retries_and_holds_numbering(): void
    {
        $this->businessDatabase();$this->sendManuscript(1,true)->assertOk();$this->productionEffects();config(['ppb_line.wp_publish_enabled'=>true]);
        Http::swap((new Factory)->preventStrayRequests()->fake(['*'=>Http::response(['post_id'=>null],502)]));
        $effects=app(LineManuscriptEffects::class);$effects->run(1);$effects->run(1);
        self::assertSame('uncertain',DB::table('ppb_line_manuscript_states')->where('assignment_id',1)->value('wp_status'));
        self::assertSame('uploading',DB::table('ppb_publications')->value('status'));Http::assertSentCount(1);
        self::assertNull(DB::table('ppb_games')->value('wp_locked_at'));
    }
    public function test_configured_url_cannot_be_used_as_ssrf_or_receive_credentials(): void
    {
        $this->businessDatabase();$this->sendManuscript(1,true)->assertOk();$this->productionEffects();
        config(['ppb_line.wp_publish_enabled'=>true,'ppb_line.wp_site'=>'http://169.254.169.254']);
        app(LineManuscriptEffects::class)->run(1);Http::assertNothingSent();
        self::assertSame('pending',DB::table('ppb_line_manuscript_states')->where('assignment_id',1)->value('wp_status'));
    }
    public function test_long_adjustment_is_separate_opt_in_and_never_changes_stored_original(): void
    {
        $this->businessDatabase();$this->sendManuscript(1,true,['text'=>str_repeat('保留原文段落內容',2)."\n".str_repeat('保留原文段落內容',2)."\n".str_repeat('保留原文段落內容',2)])->assertOk();
        $original=DB::table('ppb_submissions')->where('id',1)->value('analysis_text');
        $this->productionEffects();config(['ppb_line.wp_publish_enabled'=>true,'ppb_line.gpt_adjustment_enabled'=>true,'ppb_line.gpt_adjustment_model'=>'synthetic-adjust']);
        $posts=[];
        Http::swap((new Factory)->preventStrayRequests()->fake(function($r)use(&$posts){
            if(str_contains($r->url(),'api.openai.com'))return Http::response(['choices'=>[['message'=>['content'=>"運彩分析解盤》測試標題\n▍測試段落\n測試調整正文 <img src=x onerror=alert(1)>"]]]]);
            if($r->method()==='POST'){$posts[]=$r->data();return Http::response(['post_id'=>321]);}
            return Http::response(['id'=>321,'status'=>'publish','author'=>17,'content'=>['raw'=>DB::table('ppb_manuscript_versions')->latest('id')->value('render_html')]]);
        }));
        app(LineManuscriptEffects::class)->run(1);Http::assertSentCount(3);
        self::assertSame('運彩分析解盤》測試標題',$posts[0]['post_title']);
        self::assertStringContainsString('測試調整正文',$posts[0]['replacements']['{{content}}']);
        self::assertStringNotContainsString('<img',$posts[0]['replacements']['{{content}}']);
        self::assertSame($original,DB::table('ppb_submissions')->where('id',1)->value('analysis_text'));
    }
    public function test_wp_title_is_plain_text_without_double_escaping(): void
    {
        $this->businessDatabase();$this->sendManuscript(1,true,['text'=>"運彩分析解盤》A&B <b>C</b>\n正文"])->assertOk();$this->productionEffects();config(['ppb_line.wp_publish_enabled'=>true]);
        $titles=[];Http::swap((new Factory)->preventStrayRequests()->fake(function($r)use(&$titles){
            if($r->method()==='POST'){$titles[]=$r['post_title'];return Http::response(['post_id'=>123]);}
            return Http::response(['id'=>123,'status'=>'publish','author'=>17,'content'=>['raw'=>DB::table('ppb_manuscript_versions')->latest('id')->value('render_html')]]);
        }));
        app(LineManuscriptEffects::class)->run(1,'long');self::assertSame(['運彩分析解盤》A&B C'],$titles);Http::assertSentCount(2);
    }
    public static function adjustmentLengths(): array {return [[59,true],[60,true],[160,true],[161,true]];}
    #[\PHPUnit\Framework\Attributes\DataProvider('adjustmentLengths')]
    public function test_wpf_1159_uses_valid_response_without_length_ratio_rejection(int $length,bool $accepted): void
    {
        $this->businessDatabase();config(['ppb_line.gpt_adjustment_enabled'=>true,'ppb_line.gpt_api_key'=>'synthetic','ppb_line.gpt_adjustment_model'=>'synthetic']);
        $original=str_repeat('文',100);$changed=str_repeat('改',$length);
        Http::swap((new Factory)->preventStrayRequests()->fake(['*'=>Http::response(['choices'=>[['message'=>['content'=>$changed]]]])]));
        $result=(new \ReflectionMethod(LineManuscriptEffects::class,'adjust'))->invoke(app(LineManuscriptEffects::class),$original);
        self::assertSame($accepted?$changed:$original,$result);Http::assertSentCount(1);
    }
    public function test_late_worker_cannot_overwrite_expired_or_reconciled_state(): void
    {
        $this->businessDatabase();$this->sendManuscript(1,true)->assertOk();$this->productionEffects();config(['ppb_line.wp_publish_enabled'=>true]);
        Http::swap((new Factory)->preventStrayRequests()->fake(function($r){
            if($r->method()==='POST')return Http::response(['post_id'=>123]);
            DB::table('ppb_line_manuscript_states')->where('assignment_id',1)->update(['wp_status'=>'uncertain']);
            return Http::response(['id'=>123,'status'=>'publish','author'=>17,'content'=>['raw'=>DB::table('ppb_manuscript_versions')->latest('id')->value('render_html')]]);
        }));
        app(LineManuscriptEffects::class)->run(1,'long');
        self::assertSame('uncertain',DB::table('ppb_line_manuscript_states')->where('assignment_id',1)->value('wp_status'));
        self::assertNull(DB::table('ppb_games')->value('wp_locked_at'));self::assertSame(1,DB::table('ppb_schedule_events')->where('event','line.publish_late_result')->count());
    }
    public static function returnedLinks(): array
    {
        return [['https://csdatw.com/view/123',null,'https://csdatw.com/view/123'],[null,'https://csdatw.com/posts/123','https://csdatw.com/posts/123'],[null,null,null],['https://external.invalid/post',null,null],['javascript:alert(1)',null,null],['https://csdatw.com/123' . "\nprivate",null,null]];
    }
    #[\PHPUnit\Framework\Attributes\DataProvider('returnedLinks')]
    public function test_only_wp_returned_verified_safe_link_is_forwarded(?string $view,?string $link,?string $expected): void
    {
        $this->businessDatabase();$this->sendManuscript(1,true)->assertOk();$this->productionEffects();config(['ppb_line.wp_publish_enabled'=>true]);
        Http::swap((new Factory)->preventStrayRequests()->fake(function($r)use($view,$link){
            if($r->method()==='POST')return Http::response(['post_id'=>123,'view'=>$view]);
            return Http::response(['id'=>123,'status'=>'publish','author'=>17,'link'=>$link,'content'=>['raw'=>DB::table('ppb_manuscript_versions')->latest('id')->value('render_html')]]);
        }));
        self::assertSame($expected,app(LineManuscriptEffects::class)->run(1,'long'));
        self::assertSame('published',DB::table('ppb_line_manuscript_states')->where('assignment_id',1)->value('wp_status'));Http::assertSentCount(2);
    }

    public function test_gpt_connection_exception_records_fallback_and_allows_retry(): void
    {
        $this->businessDatabase();
        $this->sendManuscript(3)->assertOk();
        $this->productionEffects();
        config(['ppb_line.gpt_scoring_enabled' => true]);
        $attempts = 0;
        Http::swap((new Factory)->preventStrayRequests());
        Http::fake(['https://api.openai.com/v1/chat/completions' => function () use (&$attempts) {
            if (++$attempts === 1) {
                throw new ConnectionException('模擬評分連線逾時');
            }

            return Http::response(['choices' => [['message' => ['content' => '{"typo":10,"tone":5}']]]]);
        }]);

        app(LineManuscriptEffects::class)->run(3, 'short');
        $events = DB::table('ppb_schedule_events')->where('event', 'line.gpt_score')->orderByDesc('id');
        $this->assertDatabaseHas('ppb_line_manuscript_states', ['assignment_id' => 3, 'score_typos' => 20, 'score_tone' => 10]);
        self::assertSame('fallback', json_decode($events->value('detail_json'), true)['source']);

        $this->artisan('ppb:retry-manuscript-score 3')->assertSuccessful();
        $this->assertDatabaseHas('ppb_line_manuscript_states', ['assignment_id' => 3, 'score_typos' => 10, 'score_tone' => 5]);
        self::assertSame('ai', json_decode($events->value('detail_json'), true)['source']);
        self::assertSame(2, $attempts);
    }

    public static function invalidScores(): array
    {
        return [
            ['{"typo":"10","tone":5}'], ['{"typo":true,"tone":0}'], ['{"typo":10,"tone":null}'],
            ['{"typo":21,"tone":5}'], ['{"typo":10,"tone":-1}'], ['{"typo":10,"tone":11}'],
            ['{"typo":15,"tone":5}'], ['{"typo":0}'], ['無效格式'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidScores')]
    public function test_invalid_score_pair_falls_back_and_can_be_retried_once(string $raw): void
    {
        $this->businessDatabase();
        $this->sendManuscript(3)->assertOk();
        $this->productionEffects();
        config(['ppb_line.gpt_scoring_enabled'=>true]);
        Http::swap((new Factory)->preventStrayRequests());
        Http::fake(['https://api.openai.com/v1/chat/completions'=>Http::sequence()
            ->push(['choices'=>[['message'=>['content'=>$raw]]]])
            ->push(['choices'=>[['message'=>['content'=>'{"typo":10,"tone":5}']]]])]);
        app(LineManuscriptEffects::class)->run(3, 'short', true);
        $this->assertDatabaseHas('ppb_line_manuscript_states',['assignment_id'=>3,'score_typos'=>20,'score_tone'=>10]);
        $events = DB::table('ppb_schedule_events')->where('event','line.gpt_score')->orderByDesc('id');
        self::assertSame('fallback',json_decode($events->value('detail_json'),true)['source']);
        $this->artisan('ppb:retry-manuscript-score 3')->assertSuccessful();
        $this->assertDatabaseHas('ppb_line_manuscript_states',['assignment_id'=>3,'score_typos'=>10,'score_tone'=>5]);
        self::assertSame('ai',json_decode($events->value('detail_json'),true)['source']);
        $this->artisan('ppb:retry-manuscript-score 3')->assertFailed();
        Http::assertSentCount(2);
        Http::assertNotSent(fn($r)=>$r['model']!=='gpt-5.4');
    }

    public function test_retry_unscored_keeps_genuine_full_scores_and_never_publishes_long_posts(): void
    {
        $this->businessDatabase();
        $this->sendManuscript(3)->assertOk();
        $this->sendManuscript(1,true)->assertOk();
        $this->productionEffects();
        config(['ppb_line.gpt_scoring_enabled'=>true,'ppb_line.wp_publish_enabled'=>true]);
        Http::swap((new Factory)->preventStrayRequests()->fake(['https://api.openai.com/v1/chat/completions'=>
            Http::response(['choices'=>[['message'=>['content'=>'{"typo":20,"tone":10}']]]])]));
        $this->artisan('ppb:retry-manuscript-score 1')->assertFailed();
        $this->artisan('ppb:retry-manuscript-score 3')->assertSuccessful();
        $this->artisan('ppb:retry-manuscript-score 3')->assertFailed();
        Http::assertSentCount(1);
        $this->assertDatabaseHas('ppb_line_manuscript_states',['assignment_id'=>3,'score_typos'=>20,'score_tone'=>10]);
    }

    public static function adminSlots(): array
    {
        return [['pick', '3'], ['bonus', 'b']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('adminSlots')]
    public function test_admin_body_change_only_invalidates_scores_for_changed_text(string $kind, string $slot): void
    {
        $this->businessDatabase();
        DB::table('ppb_assignments')->where('id', 3)->update(['kind'=>$kind]);
        DB::table('ppb_submissions')->where('id', 3)->update([
            'kind'=>$kind, 'status'=>'submitted', 'analysis_text'=>"第一行\n第二行", 'updated_at'=>now()->subHour(),
        ]);
        DB::table('ppb_line_manuscript_states')->insert([
            'assignment_id'=>3, 'content_sha256'=>hash('sha256', "第一行\n第二行"),
            'score_typos'=>20, 'score_tone'=>10, 'wp_status'=>'published', 'wp_post_id'=>123,
            'legacy_source_pick_id'=>901, 'source_analyst_id'=>8,
        ]);
        $game = \App\Models\PpbGame::findOrFail(1);
        $apply = fn (array $fields) => DB::transaction(fn () =>
            app(\App\Services\Ppb\FormManuscripts::class)->apply($game, [$slot=>$fields]));
        $submission = DB::table('ppb_submissions')->where('id', 3);
        $state = DB::table('ppb_line_manuscript_states')->where('assignment_id', 3);
        $original = $submission->sole();
        $scored = $state->sole();
        $apply(['analysis'=>"第一行\r\n第二行", 'recommend'=>'original']);
        self::assertEquals($original, $submission->sole());
        $apply(['recommend'=>'修改推薦']);
        self::assertSame('修改推薦', $submission->value('recommend_pick'));
        self::assertEquals($scored, $state->sole());

        $apply(['analysis'=>'全新正文']);
        $this->assertDatabaseHas('ppb_line_manuscript_states', [
            'assignment_id'=>3, 'content_sha256'=>hash('sha256', '全新正文'),
            'score_typos'=>null, 'score_tone'=>null, 'wp_status'=>'published', 'wp_post_id'=>123,
            'legacy_source_pick_id'=>901, 'source_analyst_id'=>8,
        ]);
        $this->productionEffects();
        config(['ppb_line.gpt_scoring_enabled'=>true]);
        Http::fake(['https://api.openai.com/v1/chat/completions'=>Http::response([
            'choices'=>[['message'=>['content'=>'{"typo":10,"tone":5}']]],
        ])]);
        $this->artisan('ppb:retry-manuscript-score 3')->assertSuccessful();
        $this->assertDatabaseHas('ppb_line_manuscript_states', ['assignment_id'=>3,'score_typos'=>10,'score_tone'=>5]);
        Http::assertSentCount(1);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('adminSlots')]
    public function test_workbench_autosave_only_can_be_scored_and_rescored_after_edit(string $kind, string $slot): void
    {
        $this->businessDatabase();
        DB::table('ppb_games')->update(['starts_at'=>now('UTC')->addHours(2)]);
        DB::table('ppb_assignments')->where('id',3)->update(['kind'=>$kind]);
        DB::table('ppb_submissions')->where('id',3)->delete();
        $save = fn ($text) => $this->postJson('https://v2.csdatw.xyz/liff/upload/autosave', [
            'pick_id'=>3, 'revision_token'=>$this->token(3), 'recommend_pick'=>'推大分', 'short_analysis'=>$text,
        ])->assertOk();
        $save('原稿');
        $this->assertDatabaseHas('ppb_line_manuscript_states', ['assignment_id'=>3,'content_sha256'=>hash('sha256','原稿')]);
        DB::table('ppb_line_manuscript_states')->where('assignment_id',3)->update(['score_typos'=>20,'score_tone'=>10]);
        $save(' 修訂稿 ');
        $this->assertDatabaseHas('ppb_line_manuscript_states', ['assignment_id'=>3,'score_typos'=>null,'score_tone'=>null,
            'content_sha256'=>hash('sha256','修訂稿')]);
        Http::assertNothingSent();
        $this->productionEffects();
        config(['ppb_line.gpt_scoring_enabled'=>true]);
        Http::fake(['https://api.openai.com/v1/chat/completions'=>Http::response([
            'choices'=>[['message'=>['content'=>'{"typo":10,"tone":5}']]],
        ])]);
        $this->artisan('ppb:retry-manuscript-score 3')->assertSuccessful();
        $this->assertDatabaseHas('ppb_line_manuscript_states', ['assignment_id'=>3,'score_typos'=>10,'score_tone'=>5]);
        Http::assertSentCount(1);
    }
}
