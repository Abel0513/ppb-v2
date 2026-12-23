<?php
namespace Tests\Feature;
use App\Models\{PpbAssignment,PpbGame};
use App\Services\Ppb\Line\{ExpertPublisher,ExpertRecommendPrompt,LineManuscriptEffects,WpId};
use App\Services\Ppb\VerifiedWpRecorder;
use Illuminate\Support\Facades\{DB,Http,Schema};
use Illuminate\Http\Client\Factory;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;
use Tests\Support\ManuscriptRevision;
class ExpertPublishTest extends TestCase
{
    use ManuscriptRevision;
    use LineBusinessFixture;
    private function production():void
    {
        config(['ppb_line.mode'=>'production','ppb_line.provider_id'=>'200','ppb_line.channel_id'=>'201','ppb_line.production_analyst_ids'=>[7],
            'ppb_line.wp_publish_enabled'=>true,'ppb_line.wp_expert_rest_base'=>'expert',
            'ppb_line.wp_site'=>'https://csdatw.com','ppb_line.wp_user'=>'synthetic','ppb_line.wp_app_password'=>'synthetic','ppb_line.gpt_api_key'=>'synthetic']);
    }
    private function fake(?string $gpt=null,int $createStatus=201):void
    {
        Http::swap((new Factory)->preventStrayRequests()->fake(function($request)use($gpt,$createStatus){
            if(str_contains($request->url(),'api.openai.com'))return Http::response(['choices'=>[['message'=>['content'=>$gpt??'not json']]]]);
            return Http::response(['id'=>321],$request->method()==='POST'&&str_ends_with($request->url(),'/wp/v2/expert')?$createStatus:200);
        }));
    }
    public static function gates():array{return [[false,'expert'],[true,''],[true,'../posts'],[true,'posts']];}
    #[\PHPUnit\Framework\Attributes\DataProvider('gates')]
    public function test_master_and_verified_rest_base_are_required(bool $master,string $base):void
    {
        $this->businessDatabase();$this->production();config(['ppb_line.wp_publish_enabled'=>$master,'ppb_line.wp_expert_rest_base'=>$base]);
        app(ExpertPublisher::class)->publish(PpbGame::find(1));Http::assertNothingSent();self::assertSame(0,DB::table('ppb_game_expert_publications')->count());
    }
    public static function kinds():array{return [['pick'],['bonus']];}
    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function test_short_and_bonus_uploads_never_publish_experts(string $kind):void
    {
        $this->businessDatabase();DB::table('ppb_assignments')->where('id',3)->update(['kind'=>$kind]);DB::table('ppb_submissions')->where('id',3)->update(['kind'=>$kind]);
        $this->sendManuscript(3)->assertOk();$this->production();app(LineManuscriptEffects::class)->run(3,'short');Http::assertNothingSent();
        self::assertSame(0,DB::table('ppb_game_expert_publications')->count());self::assertNull(PpbGame::find(1)->wp_locked_at);
    }
    public function test_create_requires_201_then_acf_and_all_future_updates_reuse_first_game_id_without_author_or_latch():void
    {
        $this->businessDatabase();$this->production();$this->fake();$publisher=app(ExpertPublisher::class);$game=PpbGame::find(1);
        $publisher->publish($game);$publisher->publish($game);$publisher->publish($game);
        Http::assertSentCount(9);$creates=Http::recorded(fn($r)=>$r->method()==='POST'&&str_ends_with($r->url(),'/wp/v2/expert'));self::assertCount(1,$creates);
        self::assertSame(['title'=>'20261231_8888','status'=>'publish','content'=>''],$creates->first()[0]->data());
        self::assertCount(2,Http::recorded(fn($r)=>$r->method()==='PUT'&&str_ends_with($r->url(),'/wp/v2/expert/321')));
        Http::assertNotSent(fn ($r) => $r->method() === 'PUT' && array_key_exists('title', $r->data()));
        self::assertCount(3,Http::recorded(fn($r)=>str_ends_with($r->url(),'/acf/v3/expert/321')&&array_keys($r->data())===['fields']));
        Http::assertNotSent(fn($r)=>$r->method()==='GET'||isset($r['author']));
        $row=DB::table('ppb_game_expert_publications')->sole();self::assertSame(321,$row->wp_expert_id);self::assertSame('published',$row->status);
        self::assertNull($game->fresh()->wp_locked_at);self::assertFalse($game->fresh()->hasVerifiedWp());self::assertSame(0,DB::table('ppb_publications')->count());
    }
    public function test_non_201_create_is_uncertain_and_not_retried():void
    {
        $this->businessDatabase();$this->production();$this->fake(createStatus:200);$p=app(ExpertPublisher::class);$p->publish(PpbGame::find(1));$p->publish(PpbGame::find(1));
        self::assertSame('uncertain',DB::table('ppb_game_expert_publications')->sole()->status);Http::assertSentCount(2);
    }
    public function test_gpt_prompt_keeps_owner_source_plus_normalization_rules_and_success_fields_are_read_before_stable_sort():void
    {
        $this->businessDatabase();$this->production();DB::statement('ALTER TABLE ppb_analysts ADD COLUMN wp_photo INTEGER');
        DB::table('ppb_analysts')->where('id',7)->update(['wp_photo'=>77]);
        DB::table('ppb_submissions')->where('id',3)->update(['status'=>'submitted','recommend_pick'=>'推大分']);
        $json=['majority'=>'原樣合盤'];for($i=1;$i<=5;$i++)$json['analyst'.$i]=['recommend'=>$i===1?'大分':'','recommend_pick'=>$i===1?'推薦投注':''];
        $this->fake(json_encode($json,JSON_UNESCAPED_UNICODE));app(ExpertPublisher::class)->publish(PpbGame::find(1));
        $gameInfo=['matchup'=>'A @ H','play_type'=>1,'market_type'=>1,'play_value'=>null];$normalPicks=[['recommend_pick'=>'推大分']];$expected=include base_path('tests/Fixtures/legacy/expert-recommend-prompt.php');
        Http::assertSent(fn($r)=>str_contains($r->url(),'api.openai.com')&&$r['model']==='gpt-5.4'&&$r['max_completion_tokens']===300&&$r['response_format']===['type'=>'json_object']&&str_starts_with($r['messages'][1]['content'],substr($expected,0,strpos($expected,"【合盤推薦規則】")))&&str_contains($r['messages'][1]['content'],"【輸入正規化規則")&&str_ends_with($r['messages'][1]['content'],substr($expected,strpos($expected,"【合盤推薦規則】")))&&$r['messages'][0]['content']==='你是運動彩券分析助手，只輸出 JSON，不輸出任何說明。');
        Http::assertSent(fn($r)=>str_contains($r->url(),'/acf/v3/')&&$r['fields']['合盤推薦']==='特殊玩法'&&$r['fields']['分析師1推薦']==='特殊玩法'&&$r['fields']['分析師1推薦投注']==='特殊玩法'&&$r['fields']['分析師1照片']==='77');
    }
    public function test_draw_text_does_not_override_d15_when_recommendation_api_fails(): void
    {
        $this->businessDatabase();
        $this->production();
        $this->fake();
        DB::table('ppb_submissions')->where('id', 3)->update(['status'=>'submitted', 'recommend_pick'=>'推 不讓分 和局']);
        self::assertSame('created', app(ExpertPublisher::class)->publish(PpbGame::find(1)));
        Http::assertSent(fn ($r) => str_contains($r->url(), '/acf/v3/')
            && $r['fields']['分析師1推薦'] === '特殊玩法'
            && $r['fields']['分析師1推薦投注'] === '特殊玩法'
            && $r['fields']['合盤推薦'] === '特殊玩法');
    }

    public function test_failed_gpt_uses_d15_for_assigned_seats_and_d17_for_empty_slots():void
    {
        $this->businessDatabase();$this->production();$this->fake();app(ExpertPublisher::class)->publish(PpbGame::find(1));
        $request=Http::recorded(fn($r)=>str_contains($r->url(),'/acf/v3/'))->first()[0];$fields=$request['fields'];
        for($i=1;$i<=5;$i++){$expected=$i===1?'特殊玩法':'';self::assertSame($expected,$fields['分析師'.$i.'推薦']);self::assertSame($expected,$fields['分析師'.$i.'推薦投注']);self::assertSame('正常',$fields['分析師'.$i.'狀態']);}
        self::assertSame('特殊玩法',$fields['合盤推薦']);self::assertSame('連勝中',$fields['分析師bonus狀態']);self::assertSame('published',DB::table('ppb_game_expert_publications')->sole()->status);
    }
    public function test_legacy_sort_scores_and_stable_ties():void
    {
        self::assertSame([100,200,310,320,330,300],array_map(ExpertPublisher::score(...),['大分','小分','主隊','客隊','和局','特殊玩法']));
    }
    public function test_expert_and_post_identifiers_remain_separate():void
    {
        $this->businessDatabase();foreach(['post','expert']as$kind){try{if($kind==='expert')app(VerifiedWpRecorder::class)->recordVerifiedPublication(PpbGame::find(1),'https://csdatw.com',new WpId($kind,123));else app(ExpertPublisher::class)->acceptId(new WpId($kind,123));self::fail('Cross-type ID accepted');}catch(\InvalidArgumentException $e){self::assertSame($kind==='expert'?'POST_ID_REQUIRED':'EXPERT_ID_REQUIRED',$e->getMessage());}}
    }
    public function test_migration_has_no_backfill_and_down_only_removes_an_empty_table():void
    {
        $this->businessDatabase();$before=$this->businessSnapshot();$migration=require database_path('migrations/2026_12_11_000024_create_ppb_game_expert_publications.php');
        $migration->down();self::assertFalse(Schema::hasTable('ppb_game_expert_publications'));$migration->up();self::assertSame($before,$this->businessSnapshot());
        DB::table('ppb_game_expert_publications')->insert(['game_id'=>1,'wp_site'=>'synthetic']);$this->expectException(\RuntimeException::class);$migration->down();
    }
    public function test_wpf_555_sort_places_assigned_empty_recommendation_before_unassigned_slot_and_keeps_ties_stable():void
    {
        $words=['和局','客隊','主隊','特殊玩法','小分','大分',''];$items=[];
        foreach($words as $i=>$rec)$items[]=['recommend'=>$rec,'is_empty'=>false,'index'=>$i];
        $items[]=['recommend'=>'大分','is_empty'=>true,'index'=>7];
        $sorted=ExpertPublisher::sortAnalysts($items);
        self::assertSame(['大分','小分','特殊玩法','主隊','客隊','和局','','大分'],array_column($sorted,'recommend'));self::assertTrue($sorted[7]['is_empty']);
        $ties=[['recommend'=>'主隊','is_empty'=>false,'index'=>0],['recommend'=>'主隊','is_empty'=>false,'index'=>1]];
        self::assertSame($ties,ExpertPublisher::sortAnalysts($ties));
    }
    public function test_acf_failure_keeps_first_created_id_and_never_creates_a_second_expert():void
    {
        $this->businessDatabase();$this->production();
        Http::swap((new Factory)->preventStrayRequests()->fake(function($r){
            if(str_contains($r->url(),'api.openai.com'))return Http::response([]);
            if(str_contains($r->url(),'/acf/'))return Http::response([],500);
            return Http::response(['id'=>321],201);
        }));
        $p=app(ExpertPublisher::class);$p->publish(PpbGame::find(1));$p->publish(PpbGame::find(1));$row=DB::table('ppb_game_expert_publications')->sole();
        self::assertSame(321,$row->wp_expert_id);self::assertSame('pending',$row->status);Http::assertSentCount(6);
        self::assertCount(1,Http::recorded(fn($r)=>$r->method()==='POST'&&str_ends_with($r->url(),'/wp/v2/expert')));
    }
    public function test_wpf_373_substitute_only_replaces_duplicate_same_analyst_and_duplicate_names_are_handled_before_sort():void
    {
        $this->businessDatabase();DB::statement('ALTER TABLE ppb_analysts ADD COLUMN wp_photo INTEGER');
        DB::table('ppb_analysts')->where('id',7)->update(['name'=>'甲','wp_photo'=>70]);DB::table('ppb_analysts')->where('id',8)->update(['name'=>'乙','wp_photo'=>80]);
        DB::table('ppb_assignments')->where('id',3)->update(['original_analyst_id'=>8]);
        DB::table('ppb_assignments')->insert(['id'=>4,'game_id'=>1,'kind'=>'pick','slot_no'=>4,'current_analyst_id'=>7,'original_analyst_id'=>8,'status'=>'active']);
        DB::table('ppb_submissions')->insert(['id'=>4,'assignment_id'=>4,'game_id'=>1,'kind'=>'pick','submitted_analyst_id'=>7,'status'=>'approved','analysis_text'=>'次篇','recommend_pick'=>'次推']);
        DB::table('ppb_submissions')->where('id',3)->update(['status'=>'submitted','recommend_pick'=>'首推']);$this->production();
        $this->fake(json_encode(['analyst1'=>['recommend'=>'主隊','recommend_pick'=>'首投'],'analyst2'=>['recommend'=>'大分','recommend_pick'=>'次投'],'majority'=>'合盤'],JSON_UNESCAPED_UNICODE));
        $fields=app(ExpertPublisher::class)->payload(PpbGame::find(1))['fields'];
        self::assertSame('潔西',$fields['分析師1']);self::assertSame('15950',$fields['分析師1照片']);self::assertSame('次篇',$fields['分析師1推薦短文']);
        self::assertSame('乙',$fields['分析師2']);self::assertSame('80',$fields['分析師2照片']);self::assertSame('正常',$fields['分析師5狀態']);
        self::assertSame('',$fields['分析師5']);self::assertSame('連勝中',$fields['分析師bonus狀態']);
        self::assertArrayNotHasKey('author',app(ExpertPublisher::class)->payload(PpbGame::find(1))['post']);
    }
    public function test_republishing_existing_expert_keeps_recommendation_and_text_when_changes_requested(): void
    {
        $this->businessDatabase();
        $this->production();
        $this->fake();
        DB::table('ppb_game_expert_publications')->insert([
            'game_id'=>1, 'wp_site'=>'https://csdatw.com', 'wp_expert_id'=>321, 'status'=>'published',
        ]);
        DB::table('ppb_submissions')->where('assignment_id', 3)->update([
            'status'=>'changes_requested', 'recommend_pick'=>'推大分', 'analysis_text'=>'原送審短文',
        ]);

        app(ExpertPublisher::class)->republishExisting(PpbGame::findOrFail(1));

        Http::assertSent(fn($r) => str_ends_with($r->url(), '/acf/v3/expert/321')
            && $r['fields']['分析師1推薦短文'] === '原送審短文');
        Http::assertSent(fn($r) => str_contains($r->url(), 'api.openai.com')
            && str_contains($r['messages'][1]['content'], '推大分'));
    }

    public function test_existing_expert_backend_short_edit_stores_text_and_performs_one_put_and_acf():void
    {
        $this->businessDatabase();$this->production();$this->fake();
        DB::table('ppb_game_expert_publications')->insert(['game_id'=>1,'wp_site'=>'https://csdatw.com','wp_expert_id'=>321,'status'=>'published']);
        DB::table('ppb_games')->where('id',1)->update(['wp_locked_at'=>now()]);
        $account=\Mockery::mock(\App\Models\PpbAccount::class)->makePartial();$account->forceFill(['id'=>71,'is_active'=>true,'name'=>'Synthetic staff']);
        $roles=\Mockery::mock(\Illuminate\Database\Eloquent\Relations\BelongsToMany::class);$roles->shouldReceive('where')->andReturnSelf();$roles->shouldReceive('exists')->andReturn(false);$account->shouldReceive('roles')->andReturn($roles);$account->shouldReceive('hasPpbPermission')->andReturn(true);$this->actingAs($account,'ppb');
        $this->get('https://v2.csdatw.xyz/admin/games/1/manuscripts')->assertNotFound();
        $this->post('https://v2.csdatw.xyz/admin/manuscripts/assignments/3/save',['revision_token'=>$this->manuscriptToken(3),'mode'=>'save','recommend_pick'=>'新推薦','analysis_text'=>'後台修訂短文'])->assertRedirect();
        self::assertSame('後台修訂短文',DB::table('ppb_submissions')->where('assignment_id',3)->value('analysis_text'));
        Http::assertNothingSent();
        $this->post('https://v2.csdatw.xyz/admin/manuscripts/assignments/3/save',['revision_token'=>$this->manuscriptToken(3),'mode'=>'submit','recommend_pick'=>'新推薦','analysis_text'=>'後台修訂短文'])->assertRedirect();
        self::assertCount(1,Http::recorded(fn($r)=>$r->method()==='PUT'&&str_ends_with($r->url(),'/expert/321')));
        self::assertCount(1,Http::recorded(fn($r)=>str_contains($r->url(),'/acf/v3/expert/321')));
        Http::assertNotSent(fn($r)=>$r->method()==='POST'&&str_ends_with($r->url(),'/wp/v2/expert'));
        $this->get('https://v2.csdatw.xyz/admin/games/1/manuscripts')->assertNotFound();
    }

    public function test_admin_reassignment_remains_an_ordinary_liff_offer_not_a_substitute():void
    {
        $this->businessDatabase();DB::table('ppb_games')->where('id',1)->update(['wp_locked_at'=>now()]);
        DB::table('ppb_game_expert_publications')->insert(['game_id'=>1,'wp_site'=>'https://csdatw.com','wp_expert_id'=>321,'status'=>'published']);
        $game=PpbGame::find(1);
        app(\App\Services\Ppb\ScheduleManager::class)->update($game,['play_type'=>1],['short'=>[3=>8]],\App\Services\Ppb\ScheduleVersion::game($game),true);
        $a=PpbAssignment::find(3);self::assertSame(8,(int)$a->current_analyst_id);self::assertSame(8,(int)$a->original_analyst_id);
        self::assertSame(8,(int)DB::table('ppb_submissions')->where('assignment_id',3)->value('submitted_analyst_id'));
        self::assertContains(3,array_column(app(\App\Services\Ppb\Line\AnalystPortal::class)->picks(8,'2026-12','upload'),'pick_id'));
        self::assertSame(0,DB::table('ppb_evaluation_attendance')->count());self::assertSame(0,DB::table('ppb_substitutions')->count());Http::assertNothingSent();
    }

    public function test_game_expert_processing_claim_survives_line_edit():void
    {
        $this->businessDatabase();
        DB::table('ppb_game_expert_publications')->insert(['game_id'=>1,'wp_site'=>'https://csdatw.com','status'=>'processing']);
        $this->sendManuscript(3)->assertOk();
        $this->assertDatabaseHas('ppb_submissions', ['assignment_id'=>3, 'analysis_text'=>'本人短文']);
        self::assertSame('processing', DB::table('ppb_game_expert_publications')->sole()->status);
        Http::assertNothingSent();
    }
    public function test_submissions_before_and_after_expert_expiry_do_not_repost(): void
    {
        $this->businessDatabase();
        DB::table('ppb_game_expert_publications')->insert(['game_id'=>1,'wp_site'=>'https://csdatw.com',
            'status'=>'processing','updated_at'=>now()->subMinutes(16)]);
        $this->sendManuscript(3)->assertOk();
        $this->artisan('ppb:line-expire-processing')->expectsOutput('expired=1')->assertSuccessful();
        $this->sendManuscript(3)->assertOk();
        self::assertSame('uncertain', DB::table('ppb_game_expert_publications')->sole()->status);
        Http::assertNothingSent();
    }

    public static function invalidOwnership():array{return [['duplicate'],['game'],['kind'],['analyst']];}
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidOwnership')]
    public function test_existing_identity_checks_reject_inconsistent_expert_source_without_any_http(string $case):void
    {
        $this->businessDatabase();$this->production();$this->fake();
        if($case==='duplicate')DB::table('ppb_submissions')->insert(['id'=>4,'assignment_id'=>3,'game_id'=>1,'kind'=>'pick','submitted_analyst_id'=>7,'analysis_text'=>'不可選的另一筆']);
        else DB::table('ppb_submissions')->where('id',3)->update(match($case){'game'=>['game_id'=>999],'kind'=>['kind'=>'long'],'analyst'=>['submitted_analyst_id'=>8]});
        try{app(ExpertPublisher::class)->payload(PpbGame::find(1));self::fail('Inconsistent Expert source accepted');}
        catch(\RuntimeException $error){self::assertSame('LINE_EXPERT_SUBMISSION_CONFLICT',$error->getMessage());}
        $publisher = app(ExpertPublisher::class);
        self::assertSame('pending', $publisher->publish(PpbGame::find(1)));
        self::assertSame('pending', DB::table('ppb_game_expert_publications')->value('status'));
        Http::assertNothingSent();
        if ($case === 'duplicate') DB::table('ppb_submissions')->where('id',4)->delete();
        else DB::table('ppb_submissions')->where('id',3)->update(['game_id'=>1,'kind'=>'pick','submitted_analyst_id'=>7]);
        self::assertSame('created', $publisher->publish(PpbGame::find(1)));
    }

    public function test_wpf_745_empty_gpt_object_is_failure_with_d15_and_d17_fields():void
    {
        $this->businessDatabase();$this->production();$this->fake('{}');app(ExpertPublisher::class)->publish(PpbGame::find(1));
        $request=Http::recorded(fn($r)=>str_contains($r->url(),'/acf/v3/'))->first()[0];$fields=$request['fields'];
        self::assertSame('特殊玩法',$fields['分析師1推薦']);self::assertSame('特殊玩法',$fields['分析師1推薦投注']);self::assertSame('特殊玩法',$fields['合盤推薦']);
        foreach(range(2,5) as $i){foreach(['','照片','推薦','推薦投注','推薦短文'] as $suffix)self::assertSame('',$fields['分析師'.$i.$suffix]);self::assertSame('正常',$fields['分析師'.$i.'狀態']);}
        self::assertSame('published',DB::table('ppb_game_expert_publications')->value('status'));Http::assertSentCount(3);
    }
    public function test_d17_unassigned_slots_ignore_nonempty_gpt_recommendations_even_on_success():void
    {
        $this->businessDatabase();$this->production();$json=['majority'=>'合盤'];foreach(range(1,5) as $i)$json['analyst'.$i]=['recommend'=>'主隊','recommend_pick'=>'不應填到空位'];
        DB::table('ppb_submissions')->where('id',3)->update(['status'=>'submitted']);
        $this->fake(json_encode($json,JSON_UNESCAPED_UNICODE));app(ExpertPublisher::class)->publish(PpbGame::find(1));
        $fields=Http::recorded(fn($r)=>str_contains($r->url(),'/acf/v3/'))->first()[0]['fields'];self::assertSame('主隊',$fields['分析師1推薦']);
        foreach(range(2,5) as $i){self::assertSame('',$fields['分析師'.$i.'推薦']);self::assertSame('',$fields['分析師'.$i.'推薦投注']);}
    }

    public static function retryFailures(): array { return [['put',false],['put',true],['acf',false],['acf',true]]; }
    #[\PHPUnit\Framework\Attributes\DataProvider('retryFailures')]
    public function test_existing_id_failure_returns_pending_and_admin_save_retries_same_put(string $stage,bool $network):void
    {
        $this->businessDatabase();$this->production();config(['ppb_line.gpt_api_key'=>'']);
        DB::table('ppb_game_expert_publications')->insert(['game_id'=>1,'wp_site'=>'https://csdatw.com','wp_expert_id'=>321,'status'=>'published']);
        $failed=false;
        Http::swap((new Factory)->preventStrayRequests()->fake(function($r)use($stage,$network,&$failed){
            self::assertSame(0,DB::transactionLevel());
            if(!$failed && ($stage==='put'?$r->method()==='PUT':str_contains($r->url(),'/acf/v3/'))){
                $failed=true;if($network)throw new \Illuminate\Http\Client\ConnectionException('SYNTHETIC_PRIVATE_ERROR');
                return Http::response([],503);
            }
            return Http::response([],200);
        }));
        $p=app(ExpertPublisher::class);$p->publish(PpbGame::find(1));
        $row=DB::table('ppb_game_expert_publications')->sole();self::assertSame('pending',$row->status);self::assertSame(321,$row->wp_expert_id);
        $p->republishExisting(PpbGame::find(1));
        self::assertSame('published',DB::table('ppb_game_expert_publications')->sole()->status);
        Http::assertNotSent(fn($r)=>$r->method()==='POST'&&str_ends_with($r->url(),'/wp/v2/expert'));
        Http::assertNotSent(fn($r)=>str_contains($r->url(),'openai'));
        self::assertSame(1,DB::table('ppb_game_expert_publications')->count());
        self::assertSame('line.expert_retry_pending',DB::table('ppb_schedule_events')->where('event','line.expert_retry_pending')->value('event'));
    }

    public function test_new_create_id_is_saved_before_acf_failure_and_next_attempt_puts_without_another_post():void
    {
        $this->businessDatabase();$this->production();config(['ppb_line.gpt_api_key'=>'']);$acf=0;
        Http::swap((new Factory)->preventStrayRequests()->fake(function($r)use(&$acf){
            if($r->method()==='POST'&&str_ends_with($r->url(),'/wp/v2/expert'))return Http::response(['id'=>321],201);
            if(str_contains($r->url(),'/acf/v3/'))return Http::response([],++$acf===1?500:200);
            return Http::response([],200);
        }));
        $p=app(ExpertPublisher::class);$p->publish(PpbGame::find(1));
        self::assertSame('pending',DB::table('ppb_game_expert_publications')->sole()->status);
        self::assertSame(321,DB::table('ppb_game_expert_publications')->sole()->wp_expert_id);
        $p->publish(PpbGame::find(1));self::assertSame('published',DB::table('ppb_game_expert_publications')->sole()->status);
        self::assertCount(1,Http::recorded(fn($r)=>$r->method()==='POST'&&str_ends_with($r->url(),'/wp/v2/expert')));
        self::assertCount(1,Http::recorded(fn($r)=>$r->method()==='PUT'&&str_ends_with($r->url(),'/wp/v2/expert/321')));
    }

    public function test_preexisting_uncertain_with_known_id_can_retry_but_processing_is_not_stolen():void
    {
        $this->businessDatabase();$this->production();config(['ppb_line.gpt_api_key'=>'']);
        DB::table('ppb_game_expert_publications')->insert(['game_id'=>1,'wp_site'=>'https://csdatw.com','wp_expert_id'=>321,'status'=>'uncertain']);
        $this->fake();app(ExpertPublisher::class)->publish(PpbGame::find(1));
        self::assertSame('published',DB::table('ppb_game_expert_publications')->sole()->status);Http::assertSentCount(2);
        DB::table('ppb_game_expert_publications')->update(['status'=>'processing']);
        app(ExpertPublisher::class)->publish(PpbGame::find(1));Http::assertSentCount(2);
    }

    public function test_new_post_connection_failure_remains_uncertain_and_never_resends():void
    {
        $this->businessDatabase();$this->production();config(['ppb_line.gpt_api_key'=>'']);$calls=0;
        Http::swap((new Factory)->preventStrayRequests()->fake(function($r)use(&$calls){++$calls;throw new \Illuminate\Http\Client\ConnectionException('PRIVATE');}));
        $p=app(ExpertPublisher::class);$p->publish(PpbGame::find(1));$p->publish(PpbGame::find(1));
        self::assertSame(1,$calls);self::assertSame('uncertain',DB::table('ppb_game_expert_publications')->sole()->status);
        self::assertNull(DB::table('ppb_game_expert_publications')->sole()->wp_expert_id);
    }


    public function test_acf_date_uses_actual_start_and_retains_fixture_identity(): void
    {
        $this->businessDatabase();
        DB::statement('ALTER TABLE ppb_games ADD COLUMN fixture_id INTEGER');
        DB::statement('CREATE TABLE ppb_sport_fixtures (id INTEGER PRIMARY KEY,starts_at DATETIME,league TEXT,home_team TEXT,away_team TEXT)');
        DB::table('ppb_sport_fixtures')->insert(['id'=>1,'starts_at'=>'2026-12-31 15:00:00','league'=>'測試聯盟']);
        DB::table('ppb_games')->update(['fixture_id'=>1,'starts_at'=>'2026-12-31 16:30:00']);
        $fields = fn () => app(ExpertPublisher::class)->payload(PpbGame::find(1))['fields'];
        self::assertSame('2027-01-01 00:30:00', $fields()['日期']);
        self::assertSame('測試聯盟', $fields()['聯盟']);
        DB::table('ppb_games')->update(['starts_at'=>null]);
        self::assertSame('2026-12-31 23:00:00', $fields()['日期']);
        DB::table('ppb_sport_fixtures')->update(['starts_at'=>null]);
        self::assertSame(PpbGame::find(1)->recommended_at->tz('Asia/Taipei')->toDateTimeString(), $fields()['日期']);
        Http::assertNothingSent();
    }
}
