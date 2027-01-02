<?php
namespace Tests\Feature;
use App\Services\Ppb\Line\{LineMessaging,LinePolicy,AnalystPortal};
use Illuminate\Support\Facades\{DB,Http,Cache};
use Illuminate\Http\Client\Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

class LineWebhookTest extends TestCase
{
    use LineBusinessFixture;
    private $messaging; private int $sequence=0;
    private function setupWebhook(): void
    {
        $this->businessDatabase();Cache::flush();
        config(['ppb_line.webhook_enabled'=>true,'ppb_line.messaging_channel_id'=>'102','ppb_line.production_messaging_channel_id'=>'202',
            'ppb_line.messaging_channel_secret'=>'synthetic-message-secret','ppb_line.webhook_destination'=>'U'.str_repeat('c',32),
            'ppb_line.messaging_api_token'=>'synthetic-token','ppb_line.temporary_names'=>[]]);
        DB::statement('CREATE TABLE ppb_line_pending_contacts (id INTEGER PRIMARY KEY,realm_hash TEXT,user_hash TEXT,line_user_id_encrypted TEXT NOT NULL,line_display_name_encrypted TEXT,status TEXT,created_at DATETIME,updated_at DATETIME,UNIQUE(realm_hash,user_hash))');
        DB::statement('CREATE TABLE ppb_line_webhook_receipts (id INTEGER PRIMARY KEY,realm_hash TEXT,event_hash TEXT,status TEXT,result_code TEXT,created_at DATETIME,updated_at DATETIME,UNIQUE(realm_hash,event_hash))');
        $this->messaging=new class extends LineMessaging {
            public bool $replyOk=true, $pushOk=true;
            public array $replies=[],$pushes=[];
            public function profile(string $user): ?string {return 'Synthetic LINE contact';}
            public function reply(string $token,array $message): bool {$this->replies[]=$message;return $this->replyOk;}
            public function push(string $user,string $text): bool {$this->pushes[]=$text;return $this->pushOk;}
        };
        $this->app->instance(LineMessaging::class,$this->messaging);
    }
    private function publishedCards(string $kind = 'pick'): object
    {
        $this->setupWebhook();
        config(['ppb_line.mode'=>'production','ppb_line.provider_id'=>'200','ppb_line.channel_id'=>'201',
            'ppb_line.messaging_channel_id'=>'202','ppb_line.gpt_api_key'=>'synthetic',
            'ppb_line.wp_publish_enabled'=>true,'ppb_line.wp_expert_rest_base'=>'expert',
            'ppb_line.wp_site'=>'https://csdatw.com','ppb_line.wp_user'=>'synthetic','ppb_line.wp_app_password'=>'synthetic']);
        DB::table('ppb_games')->update(['play_value'=>'-1.5','home_team'=>'主隊甲','away_team'=>'拓荒者',
            'matchup_text'=>'拓荒者@主隊甲','recommended_at'=>now('UTC')->subMinutes(7),'starts_at'=>now('UTC')->addHours(19)]);
        DB::table('ppb_analysts')->where('id',7)->update(['name'=>'神宗一郎','line_id'=>'U'.str_repeat('a',32)]);
        DB::table('ppb_assignments')->where('id',3)->update(['kind'=>$kind]);
        DB::table('ppb_submissions')->where('id',3)->update(['kind'=>$kind]);
        DB::table('ppb_game_expert_publications')->insert(['game_id'=>1,'wp_site'=>'https://csdatw.com','status'=>'published','wp_expert_id'=>31149]);
        $this->withSession(['ppb_line_identity'=>$this->lineIdentity()]);
        $site = (object) ['fail'=>false, 'writes'=>[], 'fields'=>['分析師1'=>'甲','分析師1推薦'=>'主隊','分析師1推薦投注'=>'手動編輯',
            '分析師1推薦短文'=>'請勿改寫','分析師5'=>'神宗一郎','分析師Bonus'=>'神宗一郎','日期'=>'原日期','合盤推薦'=>'原合盤']];
        Http::swap((new Factory)->preventStrayRequests()->fake(function ($request) use ($site) {
            if (str_contains($request->url(),'api.openai.com')) {
                $answer = ['analyst1'=>['recommend'=>'客隊','recommend_pick'=>'拓荒者+1.5']];
                return Http::response(['choices'=>[['message'=>['content'=>json_encode($answer)]]]]);
            }
            if ($request->url() !== 'https://csdatw.com/wp-json/acf/v3/expert/31149') return Http::response([], 403);
            if ($request->method() === 'POST') {
                $site->writes[] = $request->data();
                if ($site->fail) return Http::response([], 503);
                $site->fields = $request['fields'] + $site->fields;
            }
            return Http::response(['acf'=>$site->fields]);
        }));
        return $site;
    }

    public function test_late_dm_updates_only_existing_sorted_card_and_consensus(): void
    {
        $site = $this->publishedCards();
        $body = str_repeat('分析', 20);
        $this->send([$this->event(['message'=>['text'=>"全場讓分 拓荒者+1.5\n".$body]])])->assertOk();
        $this->click($this->option());
        self::assertSame('SAVED', $this->code());
        self::assertSame([['fields'=>['分析師5推薦'=>'客隊','分析師5推薦投注'=>'推 讓分 拓荒者+1.5',
            '分析師5推薦短文'=>$body,'合盤推薦'=>'意見分歧']]], $site->writes);
        self::assertSame('手動編輯', $site->fields['分析師1推薦投注']);
        Http::assertNotSent(fn ($r)=>str_contains($r->url(),'/wp/v2/') || str_contains($r->url(),'api.line.me'));
    }

    public function test_late_workbench_and_recommendation_only_edit_sync_bonus_without_touching_votes(): void
    {
        $site = $this->publishedCards('bonus');
        $save = fn ($pick) => $this->postJson('https://v2.csdatw.xyz/analyst/autosave', [
            'pick_id'=>3,'revision_token'=>$this->token(3),'recommend_pick'=>$pick,'short_analysis'=>'正式短文',
        ])->assertOk();
        $save('');
        Http::assertNothingSent();
        $save('推大分');
        $save('推小分');
        self::assertSame([['fields'=>['Bonus推薦投注'=>'推大分','Bonus推薦短文'=>'正式短文']],
            ['fields'=>['Bonus推薦投注'=>'推小分']]], $site->writes);
        self::assertSame('原合盤', $site->fields['合盤推薦']);
        Http::assertNotSent(fn ($r)=>str_contains($r->url(),'openai.com'));
    }

    public function test_late_workbench_short_updates_but_before_publication_never_creates(): void
    {
        $site = $this->publishedCards();
        DB::table('ppb_game_expert_publications')->delete();
        $save = fn ($text) => $this->postJson('https://v2.csdatw.xyz/analyst/autosave', [
            'pick_id'=>3,'revision_token'=>$this->token(3),'recommend_pick'=>'全場讓分 拓荒者+1.5','short_analysis'=>$text,
        ])->assertOk();
        $save('發布前');
        Http::assertNothingSent();
        self::assertSame(0, DB::table('ppb_game_expert_publications')->count());
        DB::table('ppb_game_expert_publications')->insert(['game_id'=>1,'wp_site'=>'https://csdatw.com','status'=>'published','wp_expert_id'=>31149]);
        $save('發布後');
        $save('再次修訂');
        self::assertSame('發布後', $site->writes[0]['fields']['分析師5推薦短文']);
        self::assertSame(['fields'=>['分析師5推薦短文'=>'再次修訂']], $site->writes[1]);
    }

    public function test_late_short_does_not_replace_a_live_card_with_a_failed_classification(): void
    {
        $site = $this->publishedCards();
        config(['ppb_line.gpt_api_key'=>'']);
        $this->sendManuscript(3)->assertOk();
        $failure = DB::table('ppb_schedule_events')->where('event','line.expert_patch_failed')->sole();
        self::assertSame('failed:classification', json_decode($failure->detail_json, true)['result']);
        self::assertSame([], $site->writes);
    }

    public function test_late_upload_failure_is_audited_and_retry_is_targeted_and_repeatable(): void
    {
        $site = $this->publishedCards();
        $site->fail = true;
        $this->sendManuscript(3)->assertOk();
        $this->assertDatabaseHas('ppb_schedule_events',['event'=>'line.expert_patch_failed']);
        $this->assertDatabaseHas('ppb_game_expert_publications',['status'=>'published','wp_expert_id'=>31149]);
        $site->fail = false;
        $this->artisan('ppb:retry-expert-card 1 3 123 --apply')->assertFailed();
        $this->artisan('ppb:retry-expert-card 1 3 31149')->assertSuccessful();
        self::assertCount(1, $site->writes);
        $this->artisan('ppb:retry-expert-card 1 3 31149 --apply')->expectsOutput('updated')->assertSuccessful();
        $this->artisan('ppb:retry-expert-card 1 3 31149 --apply')->expectsOutput('unchanged')->assertSuccessful();
        self::assertCount(2, $site->writes);
        $site->fields['分析師2']='神宗一郎';
        $this->artisan('ppb:retry-expert-card 1 3 31149 --apply')->assertFailed();
        self::assertCount(2, $site->writes);
    }

    public function test_menu_and_schedule_reply_failures_release_receipt_for_redelivery(): void
    {
        $this->setupWebhook();
        config(['ppb_line.webhook_menu_keyword'=>'/help', 'ppb_line.webhook_schedule_keyword'=>'查詢班表']);
        foreach (['/help'=>'MENU', '查詢班表'=>'SCHEDULE'] as $keyword=>$code) {
            $event = $this->event(['message'=>['text'=>$keyword]]);
            $this->messaging->replyOk = false;
            $this->send([$event])->assertStatus(503);
            $this->assertDatabaseMissing('ppb_line_webhook_receipts', ['result_code'=>$code]);
            $this->messaging->replyOk = true;
            $this->send([$event])->assertOk();
            $this->assertDatabaseHas('ppb_line_webhook_receipts', ['status'=>'done', 'result_code'=>$code]);
            $this->send([$event])->assertOk();
        }
        self::assertCount(4, $this->messaging->replies);
    }

    public function test_direct_menu_and_next_page_failed_replies_are_retriable(): void
    {
        $this->setupWebhook();
        DB::table('ppb_submissions')->delete();
        DB::table('ppb_assignments')->delete();
        foreach (range(10, 24) as $id) {
            DB::table('ppb_assignments')->insert(['id'=>$id, 'game_id'=>1, 'current_analyst_id'=>7,
                'original_analyst_id'=>7, 'kind'=>'pick', 'slot_no'=>$id, 'status'=>'active']);
        }
        $event = $this->event();
        foreach (['MENU_READY', 'MENU_PAGE'] as $code) {
            $this->messaging->replyOk = false;
            $this->send([$event])->assertStatus(503);
            $this->assertDatabaseMissing('ppb_line_webhook_receipts', ['result_code'=>$code]);
            $this->messaging->replyOk = true;
            $this->send([$event])->assertOk();
            $this->send([$event])->assertOk();
            $this->assertDatabaseHas('ppb_line_webhook_receipts', ['result_code'=>$code, 'status'=>'done']);
            if ($code === 'MENU_READY') {
                $next = collect(end($this->messaging->replies)['quickReply']['items'])->firstWhere('action.label', '下一頁');
                $event = $this->event(['type'=>'postback', 'postback'=>['data'=>$next['action']['data']]]);
            }
        }
        self::assertCount(4, $this->messaging->replies);
    }

    public function test_saved_pick_with_failed_reply_is_tracked_without_replaying_submission(): void
    {
        $this->setupWebhook();
        $this->send([$this->event()])->assertOk();
        $event = $this->event(['type'=>'postback', 'postback'=>['data'=>$this->option()]]);
        $this->messaging->replyOk = false;
        $this->send([$event])->assertOk();
        $this->assertDatabaseHas('ppb_line_webhook_receipts', ['status'=>'reply_failed', 'result_code'=>'SAVED_REPLY_FAILED']);
        $this->send([$event])->assertOk();
        self::assertCount(2, $this->messaging->replies);
        self::assertSame(1, DB::table('ppb_schedule_events')->where('event', 'line.manuscript_submitted')->count());
    }

    private function event(array $fields=[],string $user='a'): array
    {
        return array_replace_recursive(['type'=>'message','webhookEventId'=>'synthetic-'.++$this->sequence,'replyToken'=>'synthetic-reply',
            'source'=>['type'=>'user','userId'=>'U'.str_repeat($user,32)],'message'=>['type'=>'text','text'=>"推薦\n".str_repeat('文',30)]],$fields);
    }
    private function send(array $events,?string $signature=null,?string $destination=null)
    {
        $body=json_encode(['destination'=>$destination??config('ppb_line.webhook_destination'),'events'=>$events],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        $signature??=base64_encode(hash_hmac('sha256',$body,config('ppb_line.messaging_channel_secret'),true));
        return $this->call('POST','https://v2.csdatw.xyz/api/line/webhook',[],[],[],['CONTENT_TYPE'=>'application/json','HTTP_ACCEPT'=>'application/json','HTTP_X_LINE_SIGNATURE'=>$signature],$body);
    }
    private function code(): string {return DB::table('ppb_line_webhook_receipts')->orderByDesc('id')->value('result_code');}
    private function option(): string {return end($this->messaging->replies)['quickReply']['items'][0]['action']['data'];}
    private function click(string $data): void {$this->send([$this->event(['type'=>'postback','postback'=>['data'=>$data]])])->assertOk();}
    public function test_signature_destination_feature_and_channel_guards_write_nothing(): void
    {
        $this->setupWebhook();$snapshot=$this->businessSnapshot();
        $e=$this->event();$this->send([$e],'wrong')->assertForbidden()->assertJsonPath('message','LINE_WEBHOOK_SIGNATURE');
        $this->send([$e],null,'U'.str_repeat('d',32))->assertBadRequest();
        config(['ppb_line.messaging_channel_id'=>'202']);$this->send([$e])->assertStatus(503);
        config(['ppb_line.messaging_channel_id'=>'102','ppb_line.webhook_enabled'=>false]);$this->send([$e])->assertNotFound();
        self::assertSame($snapshot,$this->businessSnapshot());self::assertSame(0,DB::table('ppb_line_pending_contacts')->count());self::assertSame(0,DB::table('ppb_line_webhook_receipts')->count());Http::assertNothingSent();
    }
    public function test_group_room_and_unsupported_events_are_ignored(): void
    {
        $this->setupWebhook();$before=$this->businessSnapshot();
        foreach(['group','room'] as $source)$this->send([$this->event(['source'=>['type'=>$source]])])->assertOk();
        $this->send([$this->event(['type'=>'unfollow'])])->assertOk();
        self::assertSame(0,DB::table('ppb_line_pending_contacts')->count());self::assertSame(0,DB::table('ppb_line_webhook_receipts')->count());self::assertSame($before,$this->businessSnapshot());
    }
    public function test_pending_follow_then_binding_allows_next_upload_without_creating_another_analyst(): void
    {
        $this->setupWebhook();$before=$this->businessSnapshot();$formal=DB::table('ppb_analysts')->get()->toJson();
        $this->send([$this->event(['type'=>'follow'],'d')])->assertOk();
        $this->send([$this->event([],'d')])->assertOk();self::assertSame('PENDING',$this->code());self::assertSame(1,DB::table('ppb_line_pending_contacts')->count());
        DB::table('ppb_line_bindings')->where('analyst_id',7)->update(['user_hash'=>app(LinePolicy::class)->userHash('U'.str_repeat('d',32))]);
        config(['ppb_line.test_analyst_ids'=>[7]]);
        $this->send([$this->event([],'d')])->assertOk();self::assertSame('MENU_READY',$this->code());
        self::assertSame('resolved',DB::table('ppb_line_pending_contacts')->value('status'));
        $this->send([$this->event(['type'=>'postback','postback'=>['data'=>$this->option()]],'d')])->assertOk();self::assertSame('SAVED',$this->code());
        self::assertSame(7,(int)DB::table('ppb_submissions')->where('assignment_id',3)->value('submitted_analyst_id'));
        self::assertSame($formal,DB::table('ppb_analysts')->get()->toJson());Http::assertNothingSent();
    }
    public function test_menu_precedes_temporary_block_but_schedule_is_after_block_and_rename_unblocks(): void
    {
        $this->setupWebhook();config(['ppb_line.temporary_names'=>['Synthetic 7'],'ppb_line.webhook_menu_keyword'=>'synthetic-menu','ppb_line.webhook_schedule_keyword'=>'synthetic-schedule']);
        foreach(['synthetic-menu'=>'MENU','synthetic-schedule'=>'PENDING'] as $word=>$expected){$this->send([$this->event(['message'=>['text'=>$word]])])->assertOk();self::assertSame($expected,$this->code());}
        $this->send([$this->event()])->assertOk();self::assertSame('PENDING',$this->code());self::assertSame(0,DB::table('ppb_line_pending_contacts')->count());
        DB::table('ppb_analysts')->where('id',7)->update(['name'=>'Confirmed analyst']);
        $this->send([$this->event(['message'=>['text'=>'synthetic-schedule']])])->assertOk();self::assertSame('SCHEDULE',$this->code());
        $this->send([$this->event()])->assertOk();self::assertSame('MENU_READY',$this->code());
    }
    public static function lengths(): array
    {
        return [[17,false,'TEXT_TOO_SHORT'],[18,false,'BODY_REQUIRED'],[18,true,'MENU_READY'],[99,false,'BODY_REQUIRED'],[100,false,'MENU_READY'],[119,false,'MENU_READY'],[120,true,'TEXT_GAP'],[199,true,'TEXT_GAP'],[200,true,'MENU_READY']];
    }
    #[DataProvider('lengths')]
    public function test_character_thresholds_are_not_byte_thresholds(int $length,bool $split,string $code): void
    {
        $this->setupWebhook();$text=$split?"推\n".str_repeat('文',$length-2):str_repeat('文',$length);
        $before=$this->businessSnapshot();$this->send([$this->event(['message'=>['text'=>$text]])])->assertOk();self::assertSame($code,$this->code());self::assertSame($before,$this->businessSnapshot());Http::assertNothingSent();
    }
    public function test_short_split_ignores_blank_first_lines_and_preserves_original_in_encrypted_ttl_cache(): void
    {
        $this->setupWebhook();$text=" \n　\n推薦大分\n".str_repeat('分析',20);$this->send([$this->event(['message'=>['text'=>$text]])])->assertOk();$this->click($this->option());self::assertSame('SAVED',$this->code());
        $row=DB::table('ppb_submissions')->where('assignment_id',3)->first();self::assertSame('　',$row->recommend_pick);self::assertSame("推薦大分\n".str_repeat('分析',20),$row->analysis_text);self::assertSame(7,(int)$row->submitted_analyst_id);Http::assertNothingSent();
    }
    public function test_selection_is_bound_to_sender_revalidated_binding_and_expires_at_six_hundred_seconds(): void
    {
        $this->setupWebhook();$this->send([$this->event()])->assertOk();$option=$this->option();$before=$this->businessSnapshot();
        $this->send([$this->event(['type'=>'postback','postback'=>['data'=>$option]],'b')])->assertOk();self::assertSame('MENU_EXPIRED',$this->code());
        $this->travel(600)->seconds();$this->click($option);self::assertSame('MENU_EXPIRED',$this->code());self::assertSame($before,$this->businessSnapshot());
        $this->send([$this->event()])->assertOk();$option=$this->option();DB::table('ppb_line_bindings')->where('analyst_id',7)->delete();$this->click($option);self::assertSame('PENDING',$this->code());self::assertSame($before,$this->businessSnapshot());
    }
    public function test_duplicate_event_and_consumed_option_cannot_overwrite_a_new_workbench_edit(): void
    {
        $this->setupWebhook();$this->send([$this->event()])->assertOk();$option=$this->option();$e=$this->event(['type'=>'postback','postback'=>['data'=>$option]]);
        $this->send([$e])->assertOk();$before=$this->businessSnapshot();$this->send([$e])->assertOk();self::assertSame($before,$this->businessSnapshot());
        $this->click($option);
        self::assertSame('INVALID_OPTION', $this->code());
        $this->travel(11)->seconds();
        DB::table('ppb_submissions')->where('assignment_id',3)->update(['analysis_text'=>'工作台新版']);
        $this->click($option);
        self::assertSame('INVALID_OPTION', $this->code());
        $this->assertDatabaseHas('ppb_submissions',['assignment_id'=>3,'analysis_text'=>'工作台新版']);
        self::assertSame(1, DB::table('ppb_schedule_events')->where('event','line.manuscript_submitted')->count());
    }

    public function test_old_and_unscoped_cancel_cannot_clear_current_menu(): void
    {
        $this->setupWebhook();
        $this->send([$this->event()])->assertOk();
        $old = collect(end($this->messaging->replies)['quickReply']['items'])->last()['action']['data'];
        $this->send([$this->event()])->assertOk();
        $new = $this->option();
        foreach ([$old,'cancel_upload'] as $cancel) {
            $this->click($cancel);
            self::assertSame('MENU_EXPIRED', $this->code());
        }
        $this->click($new);
        self::assertSame('SAVED', $this->code());
    }

    public function test_long_push_failure_is_terminal_for_saved_and_rejected_manuscripts(): void
    {
        $this->setupWebhook();
        $effects = \Mockery::mock(\App\Services\Ppb\Line\LineManuscriptEffects::class);
        $effects->shouldReceive('run')->once()->andReturn(null);
        $this->app->instance(\App\Services\Ppb\Line\LineManuscriptEffects::class,$effects);
        $this->messaging->pushOk = false;
        foreach (['SAVED_REPLY_FAILED','REJECTED_REPLY_FAILED'] as $code) {
            $this->send([$this->event(['message'=>['text'=>str_repeat('稿',200)]])])->assertOk();
            $postback=$this->event(['type'=>'postback','postback'=>['data'=>$this->option()]]);
            if ($code==='REJECTED_REPLY_FAILED') DB::table('ppb_submissions')->where('assignment_id',1)->update(['analysis_text'=>'新版']);
            $this->send([$postback])->assertOk();
            $this->assertDatabaseHas('ppb_line_webhook_receipts',['status'=>'reply_failed','result_code'=>$code]);
            $this->send([$postback])->assertOk();
        }
        self::assertCount(2,$this->messaging->pushes);
        $this->assertDatabaseCount('ppb_manuscript_versions',1);
        Http::assertNothingSent();
    }
    public function test_long_cooldown_and_existing_wordpress_id_survive_resubmit_with_separate_push(): void
    {
        $this->setupWebhook();$e=$this->event(['message'=>['text'=>str_repeat('長',200)]]);$this->send([$e])->assertOk();$this->click($this->option());self::assertSame('SAVED',$this->code());self::assertCount(1,$this->messaging->pushes);
        DB::table('ppb_line_manuscript_states')->where('assignment_id',1)->update(['wp_post_id'=>123,'wp_site'=>'https://csdatw.com']);
        $this->travel(11)->seconds();$this->send([$this->event(['message'=>['text'=>str_repeat('新',200)]])])->assertOk();$option=$this->option();$this->click($option);self::assertSame('SAVED',$this->code());
        $this->travel(109)->seconds();$this->click($option);self::assertSame('INVALID_OPTION',$this->code());self::assertSame(123,DB::table('ppb_line_manuscript_states')->where('assignment_id',1)->value('wp_post_id'));self::assertCount(2,$this->messaging->pushes);Http::assertNothingSent();
    }
    public function test_direct_message_offer_windows_apply_to_menu_only(): void
    {
        $this->setupWebhook();DB::table('ppb_submissions')->delete();DB::table('ppb_assignments')->delete();$now=now('UTC');
        foreach([[10,7,'pick',-3600,false],[11,7,'pick',-3599,false],[12,7,'bonus',86400,false],[13,7,'pick',86401,false],[14,8,'pick',86401,true],[15,8,'long',10,true],[16,7,'long',86401,false],[17,7,'pick',1,true]] as [$id,$owner,$kind,$seconds,$open]){
            DB::table('ppb_games')->insert(['id'=>$id,'recommended_at'=>$now->copy()->addSeconds($seconds),'status'=>'scheduled','matchup_text'=>'Game '.$id]);
            DB::table('ppb_assignments')->insert(['id'=>$id,'game_id'=>$id,'kind'=>$kind,'current_analyst_id'=>$owner,'original_analyst_id'=>$owner,'status'=>'active','slot_no'=>1]);
            if($open)DB::table('ppb_line_manuscript_states')->insert(['assignment_id'=>$id,'open_substitute'=>true]);
        }
        $portal=app(AnalystPortal::class);self::assertSame([11,12,14,17],array_column($portal->messagePicks(7,'short'),'id'));self::assertSame([16],array_column($portal->messagePicks(7,'long'),'id'));
        $this->send([$this->event()])->assertOk();$option=$this->option();$this->travel(1)->seconds();
        self::assertNotContains(11,array_column($portal->messagePicks(7,'short'),'id'));
        $this->click($option);self::assertSame('SAVED',$this->code());
        $this->assertDatabaseHas('ppb_submissions',['assignment_id'=>11,'submitted_analyst_id'=>7]);
        $this->send([$this->event()])->assertOk();$items=end($this->messaging->replies)['quickReply']['items'];$this->click($items[2]['action']['data']);self::assertSame('SAVED',$this->code());
        self::assertSame(7,(int)DB::table('ppb_assignments')->where('id',14)->value('current_analyst_id'));self::assertSame(2,(int)DB::table('ppb_evaluation_attendance')->where('game_id',14)->value('attendance_status'));
    }
    public function test_test_mode_sends_test_line_messages_but_never_wordpress_or_gpt_even_if_flags_enabled(): void
    {
        $this->setupWebhook();Http::swap((new Factory)->preventStrayRequests()->fake(['*'=>Http::response(['ok'=>true])]));
        config(['ppb_line.messaging_send_enabled'=>true,'ppb_line.wp_publish_enabled'=>true,'ppb_line.gpt_scoring_enabled'=>true,'ppb_line.gpt_adjustment_enabled'=>true,
            'ppb_line.wp_site'=>'https://csdatw.com','ppb_line.wp_user'=>'synthetic','ppb_line.wp_app_password'=>'synthetic','ppb_line.gpt_api_key'=>'synthetic','ppb_line.gpt_model'=>'synthetic','ppb_line.gpt_adjustment_model'=>'synthetic']);
        $this->send([$this->event(['message'=>['text'=>str_repeat('長',200)]])])->assertOk();$option=$this->option();
        $this->app->instance(LineMessaging::class,new LineMessaging);$this->click($option);self::assertSame('SAVED',$this->code());
        Http::assertSentCount(2);Http::assertSent(fn($r)=>$r->url()==='https://api.line.me/v2/bot/message/reply');Http::assertSent(fn($r)=>$r->url()==='https://api.line.me/v2/bot/message/push');
        Http::assertNotSent(fn($r)=>!str_starts_with($r->url(),'https://api.line.me/v2/bot/message/'));
        config(['ppb_line.messaging_channel_id'=>'202']);
        (new LineMessaging)->reply('synthetic',['type'=>'text','text'=>'synthetic']);(new LineMessaging)->push('U'.str_repeat('a',32),'synthetic');Http::assertSentCount(2);
    }
    public function test_txt_file_is_long_even_when_short_and_url_ids_are_rejected(): void
    {
        $this->setupWebhook();Http::swap((new Factory)->preventStrayRequests()->fake(['https://api-data.line.me/v2/bot/message/123/content'=>Http::response('短檔案')]));
        $this->send([$this->event(['message'=>['type'=>'file','id'=>'123','fileName'=>'稿.txt','fileSize'=>9]])])->assertOk();self::assertSame('MENU_READY',$this->code());$this->click($this->option());self::assertSame('SAVED',$this->code());self::assertSame('短檔案',DB::table('ppb_submissions')->where('assignment_id',1)->value('analysis_text'));$v=app(\App\Services\Ppb\Line\ManuscriptArchive::class)->latest('assignment',1);self::assertSame('line_dm',$v->source);self::assertSame('txt',$v->raw_file_ext);self::assertSame('短檔案',\Illuminate\Support\Facades\Storage::disk('local')->get($v->raw_file_path));Http::assertSentCount(1);
        $this->send([$this->event(['message'=>['type'=>'file','id'=>'https://internal/private','fileName'=>'稿.txt','fileSize'=>9]])])->assertOk();self::assertSame('FILE_REJECTED',$this->code());Http::assertSentCount(1);
    }
    public static function deniedIdentities(): array {return [['missing'],['inactive'],['allowlist'],['dangling'],['ambiguous']];}
    #[DataProvider('deniedIdentities')]
    public function test_every_postback_revalidates_identity_without_business_writes(string $reason): void
    {
        $this->setupWebhook();$this->send([$this->event()])->assertOk();$option=$this->option();$before=$this->businessSnapshot();
        if($reason==='missing')DB::table('ppb_line_bindings')->where('analyst_id',7)->delete();
        if($reason==='inactive')DB::table('ppb_analysts')->where('id',7)->update(['status'=>'inactive']);
        if($reason==='allowlist')config(['ppb_line.test_analyst_ids'=>[8]]);
        if($reason==='dangling')DB::table('ppb_analysts')->where('id',7)->delete();
        if($reason==='ambiguous')DB::table('ppb_line_bindings')->insert(['provider_id'=>'100','channel_id'=>'101','user_hash'=>$this->lineHash(7),'analyst_id'=>8]);
        $this->click($option);self::assertSame($reason==='missing'?'PENDING':'DENIED',$this->code());self::assertSame($reason==='missing'?1:0,DB::table('ppb_line_pending_contacts')->count());self::assertSame($before,$this->businessSnapshot());Http::assertNothingSent();
    }
    public function test_menu_pagination_and_forged_options_do_not_submit_or_extend_ttl(): void
    {
        $this->setupWebhook();DB::table('ppb_submissions')->delete();DB::table('ppb_assignments')->delete();
        foreach(range(10,24) as $id)DB::table('ppb_assignments')->insert(['id'=>$id,'game_id'=>1,'current_analyst_id'=>7,'original_analyst_id'=>7,'kind'=>'pick','slot_no'=>$id,'status'=>'active']);
        $text="推\n".str_repeat('文',40);$this->send([$this->event(['message'=>['text'=>$text]])])->assertOk();
        $items=end($this->messaging->replies)['quickReply']['items'];self::assertCount(12,$items);
        $this->travel(599)->seconds();$next=array_values(array_filter($items,fn($i)=>$i['action']['label']==='下一頁'))[0];$this->click($next['action']['data']);self::assertSame('MENU_PAGE',$this->code());
        $items=end($this->messaging->replies)['quickReply']['items'];self::assertCount(7,$items);$option=$items[0]['action']['data'];
        $this->travel(1)->seconds();$this->click($option);self::assertSame('MENU_EXPIRED',$this->code());self::assertSame(0,DB::table('ppb_submissions')->count());
    }
    public function test_cache_encrypts_original_and_unknown_option_is_rejected(): void
    {
        $this->setupWebhook();$text="推\n".str_repeat('文',30);$this->send([$this->event(['message'=>['text'=>$text]])])->assertOk();
        $key='ppb-line-dm:'.app(\App\Services\Ppb\Line\LineWebhook::class)->realm().':'.app(LinePolicy::class)->context().':'.$this->lineHash(7);$cipher=Cache::get($key);
        self::assertStringNotContainsString($text,$cipher);$state=json_decode(\Illuminate\Support\Facades\Crypt::decryptString($cipher),true);
        self::assertSame($text,$state['original']);self::assertSame(now()->timestamp+600,$state['expires']);
        $before=$this->businessSnapshot();$this->click('dm:'.$state['menu'].':s:'.str_repeat('z',32));self::assertSame('INVALID_OPTION',$this->code());self::assertSame($before,$this->businessSnapshot());
    }
    public static function archives(): array {return [['docx'],['odt']];}
    #[DataProvider('archives')]
    public function test_downloaded_office_files_use_real_safe_reader_and_long_menu(string $ext): void
    {
        $this->setupWebhook();$path=tempnam(sys_get_temp_dir(),'ppb-dm-test-');
        try{
            $zip=new \ZipArchive;$zip->open($path,\ZipArchive::OVERWRITE);
            if($ext==='docx'){$zip->addFromString('[Content_Types].xml','<Types/>');$zip->addFromString('word/document.xml','<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>解析長文</w:t></w:r></w:p></w:body></w:document>');}
            else{$zip->addFromString('mimetype','application/vnd.oasis.opendocument.text');$zip->addFromString('content.xml','<o:document xmlns:o="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:t="urn:oasis:names:tc:opendocument:xmlns:text:1.0"><t:p>解析長文</t:p></o:document>');}
            $zip->close();$body=file_get_contents($path);
        }finally{unlink($path);}
        Http::swap((new Factory)->preventStrayRequests()->fake(['https://api-data.line.me/v2/bot/message/123/content'=>Http::response($body)]));
        $this->send([$this->event(['message'=>['type'=>'file','id'=>'123','fileName'=>'draft.'.$ext,'fileSize'=>strlen($body)]])])->assertOk();self::assertSame('MENU_READY',$this->code());
        $this->click($this->option());self::assertSame('SAVED',$this->code());self::assertSame('解析長文',DB::table('ppb_submissions')->where('assignment_id',1)->value('analysis_text'));Http::assertSentCount(1);
    }
    public function test_file_extension_size_and_missing_identity_block_downloads(): void
    {
        $this->setupWebhook();$before=$this->businessSnapshot();
        foreach([['draft.php',2],['draft.txt',5242881],['draft.txt',-1]] as [$name,$size]){
            $this->send([$this->event(['message'=>['type'=>'file','id'=>'123','fileName'=>$name,'fileSize'=>$size]])])->assertOk();self::assertSame('FILE_REJECTED',$this->code());
        }
        $this->send([$this->event(['message'=>['type'=>'file','id'=>'123','fileName'=>'draft.txt','fileSize'=>2]],'d')])->assertOk();self::assertSame('PENDING',$this->code());self::assertSame($before,$this->businessSnapshot());Http::assertNothingSent();
    }
    public function test_each_unbound_message_stops_even_when_matching_menu_or_schedule_keyword(): void
    {
        $this->setupWebhook();config(['ppb_line.webhook_menu_keyword'=>'synthetic-menu','ppb_line.webhook_schedule_keyword'=>'synthetic-schedule']);
        $before=$this->businessSnapshot();
        $this->send([$this->event(['message'=>['text'=>'synthetic-menu']],'d')])->assertOk();self::assertSame('PENDING',$this->code());self::assertArrayNotHasKey('quickReply',end($this->messaging->replies));
        $this->send([$this->event(['message'=>['text'=>'synthetic-menu']],'d')])->assertOk();self::assertSame('PENDING',$this->code());
        $this->send([$this->event(['message'=>['text'=>'synthetic-schedule']],'d')])->assertOk();self::assertSame('PENDING',$this->code());
        self::assertSame(1,DB::table('ppb_line_pending_contacts')->count());self::assertSame($before,$this->businessSnapshot());Http::assertNothingSent();
    }
    public function test_pending_identifier_and_display_name_are_recoverable_but_not_plaintext(): void
    {
        $this->setupWebhook();$this->send([$this->event([],'d')])->assertOk();
        $row=DB::table('ppb_line_pending_contacts')->first();
        self::assertSame('U'.str_repeat('d',32),\Illuminate\Support\Facades\Crypt::decryptString($row->line_user_id_encrypted));
        self::assertSame('Synthetic LINE contact',\Illuminate\Support\Facades\Crypt::decryptString($row->line_display_name_encrypted));
        $json=json_encode($row);self::assertStringNotContainsString('U'.str_repeat('d',32),$json);self::assertStringNotContainsString('Synthetic LINE contact',$json);
    }
    public function test_existing_temporary_binding_and_pending_unblock_as_soon_as_name_is_confirmed(): void
    {
        $this->setupWebhook();$this->send([$this->event([],'d')])->assertOk();
        DB::table('ppb_line_bindings')->where('analyst_id',7)->update(['user_hash'=>app(LinePolicy::class)->userHash('U'.str_repeat('d',32))]);
        config(['ppb_line.temporary_names'=>['Synthetic 7']]);
        $this->send([$this->event([],'d')])->assertOk();self::assertSame('PENDING',$this->code());self::assertSame('pending',DB::table('ppb_line_pending_contacts')->value('status'));
        DB::table('ppb_analysts')->where('id',7)->update(['name'=>'Confirmed']);
        $this->send([$this->event([],'d')])->assertOk();self::assertSame('MENU_READY',$this->code());self::assertSame('resolved',DB::table('ppb_line_pending_contacts')->value('status'));
        $this->send([$this->event(['type'=>'postback','postback'=>['data'=>$this->option()]],'d')])->assertOk();self::assertSame('SAVED',$this->code());
    }
    public static function restrictedBindings(): array {return [['inactive'],['allowlist']];}
    #[DataProvider('restrictedBindings')]
    public function test_restricted_binding_does_not_create_pending_and_recovers_when_admitted(string $reason): void
    {
        $this->setupWebhook();$formal=DB::table('ppb_analysts')->get()->toJson();
        DB::table('ppb_line_pending_contacts')->insert(['realm_hash'=>app(\App\Services\Ppb\Line\LineWebhook::class)->realm(),'user_hash'=>$this->lineHash(7),'status'=>'pending','line_user_id_encrypted'=>\Illuminate\Support\Facades\Crypt::encryptString('U'.str_repeat('a',32))]);
        if($reason==='inactive')DB::table('ppb_analysts')->where('id',7)->update(['status'=>'inactive']);else config(['ppb_line.test_analyst_ids'=>[8]]);
        $before=$this->businessSnapshot();$this->send([$this->event()])->assertOk();self::assertSame('DENIED',$this->code());self::assertSame(1,DB::table('ppb_line_pending_contacts')->count());self::assertSame('resolved',DB::table('ppb_line_pending_contacts')->value('status'));self::assertSame($before,$this->businessSnapshot());
        DB::table('ppb_analysts')->where('id',7)->update(['status'=>'active']);config(['ppb_line.test_analyst_ids'=>[7,8]]);
        $this->send([$this->event()])->assertOk();self::assertSame('MENU_READY',$this->code());$this->click($this->option());self::assertSame('SAVED',$this->code());self::assertSame(1,DB::table('ppb_line_pending_contacts')->count());self::assertSame('resolved',DB::table('ppb_line_pending_contacts')->value('status'));
        self::assertSame($formal,DB::table('ppb_analysts')->get()->toJson());
    }
    public static function profileCases(): array {return [['valid'],['mismatch'],['failed']];}
    #[DataProvider('profileCases')]
    public function test_profile_identity_is_verified_and_fetch_failure_keeps_recoverable_id_for_retry(string $case): void
    {
        $this->setupWebhook();
        $this->partialMock(LineMessaging::class)->shouldReceive('reply')->andReturn(true);
        $user='U'.str_repeat('d',32);$profile=['userId'=>$case==='mismatch'?'U'.str_repeat('e',32):$user,'displayName'=>'Verified LINE name'];
        Http::swap((new Factory)->preventStrayRequests()->fake(['https://api.line.me/v2/bot/profile/'.$user=>Http::response($profile,$case==='failed'?500:200)]));
        $this->send([$this->event([],'d')])->assertOk();self::assertSame('PENDING',$this->code());
        $row=DB::table('ppb_line_pending_contacts')->first();self::assertSame($user,\Illuminate\Support\Facades\Crypt::decryptString($row->line_user_id_encrypted));
        if($case==='valid')self::assertSame('Verified LINE name',\Illuminate\Support\Facades\Crypt::decryptString($row->line_display_name_encrypted));else self::assertNull($row->line_display_name_encrypted);
        Http::assertSentCount(1);Http::assertSent(fn($r)=>$r->method()==='GET'&&str_starts_with($r->url(),'https://api.line.me/v2/bot/profile/'));
        if($case!=='valid'){
            Http::swap((new Factory)->preventStrayRequests()->fake(['https://api.line.me/v2/bot/profile/'.$user=>Http::response(['userId'=>$user,'displayName'=>'Recovered LINE name'])]));
            $this->send([$this->event([],'d')])->assertOk();self::assertSame('Recovered LINE name',\Illuminate\Support\Facades\Crypt::decryptString(DB::table('ppb_line_pending_contacts')->value('line_display_name_encrypted')));self::assertSame(1,DB::table('ppb_line_pending_contacts')->count());
        }
    }
    public function test_archive_failure_is_retryable_without_consuming_menu_or_webhook_receipt(): void
    {
        $this->setupWebhook();$this->send([$this->event(['message'=>['text'=>str_repeat('文',220)]])])->assertOk();
        $event=$this->event(['type'=>'postback','postback'=>['data'=>$this->option()]]);$before=$this->businessSnapshot();
        $archive=\Mockery::mock(\App\Services\Ppb\Line\ManuscriptArchive::class)->makePartial();
        $archive->shouldReceive('record')->once()->ordered()->andThrow(new \Symfony\Component\HttpKernel\Exception\HttpException(503,'LINE_ARCHIVE_UNAVAILABLE'));
        $archive->shouldReceive('record')->once()->ordered()->passthru();$this->app->instance(\App\Services\Ppb\Line\ManuscriptArchive::class,$archive);
        $this->send([$event])->assertStatus(503)->assertJsonPath('message','LINE_ARCHIVE_UNAVAILABLE');self::assertSame($before,$this->businessSnapshot());self::assertSame(0,DB::table('ppb_manuscript_versions')->count());
        $this->send([$event])->assertOk();self::assertSame('SAVED',$this->code());self::assertSame(1,DB::table('ppb_manuscript_versions')->count());Http::assertNothingSent();
    }

    public function test_pip_633_split_preserves_recommendation_and_inner_blank_lines(): void
    {
        $this->setupWebhook();$text="  推薦  \n\n第一段".str_repeat('文',20)."\n\n第二段";
        $this->send([$this->event(['message'=>['text'=>$text]])])->assertOk();$this->click($this->option());
        self::assertSame('SAVED',$this->code());$row=DB::table('ppb_submissions')->where('assignment_id',3)->sole();
        self::assertSame('  推薦  ',$row->recommend_pick);self::assertSame("第一段".str_repeat('文',20)."\n\n第二段",$row->analysis_text);
        Http::assertNothingSent();
    }
    public function test_pip_742_eleven_choices_fit_one_page_with_cancel_last(): void
    {
        $this->setupWebhook();DB::table('ppb_submissions')->delete();DB::table('ppb_assignments')->delete();
        foreach(range(1,11) as $id)DB::table('ppb_assignments')->insert(['id'=>$id,'game_id'=>1,'current_analyst_id'=>7,'original_analyst_id'=>7,'kind'=>'pick','slot_no'=>$id,'status'=>'active']);
        $this->send([$this->event()])->assertOk();$items=end($this->messaging->replies)['quickReply']['items'];
        self::assertCount(12,$items);self::assertSame('取消上傳',end($items)['action']['label']);
        self::assertNotContains('下一頁',array_column(array_column($items,'action'),'label'));
        self::assertSame('推薦+短文: A@H(一)',$items[0]['action']['label']);
        self::assertSame('推薦+短文: A@H(二)',$items[1]['action']['label']);
        self::assertSame('推薦+短文: A@H(三)',$items[2]['action']['label']);
    }
    public function test_pip_admin_stubs_precede_menu_and_never_perform_external_actions(): void
    {
        $this->setupWebhook();        DB::table('ppb_analysts')->where('id',7)->update(['user_type'=>1]);
        config(['ppb_line.webhook_menu_keyword'=>'更新官網']);
        foreach (['更新官網','更新長文','代班'] as $word) {
            $this->send([$this->event(['message'=>['text'=>$word]])])->assertOk();
            self::assertSame("「{$word}」指令目前尚未開放。\n請改由後台操作。", end($this->messaging->replies)['text']);
        }
        DB::table('ppb_analysts')->where('id',7)->update(['user_type'=>0]);
        foreach(['更新官網','更新長文','代班'] as $word){$this->send([$this->event(['message'=>['text'=>$word]])])->assertOk();self::assertSame('你沒有權限!!',end($this->messaging->replies)['text']);}
        Http::assertNothingSent();
    }

    public function test_pip_verified_default_keywords_and_temporary_name_order(): void
    {
        $this->setupWebhook();$defaults=require config_path('ppb_line.php');
        self::assertSame('/help',$defaults['webhook_menu_keyword']);self::assertSame('查詢班表',$defaults['webhook_schedule_keyword']);self::assertSame(['暫存'],$defaults['temporary_names']);
        config(['ppb_line.webhook_menu_keyword'=>$defaults['webhook_menu_keyword'],'ppb_line.webhook_schedule_keyword'=>$defaults['webhook_schedule_keyword'],'ppb_line.temporary_names'=>$defaults['temporary_names']]);
        DB::table('ppb_analysts')->where('id',7)->update(['name'=>'暫存']);
        $this->send([$this->event(['message'=>['text'=>'/help']])])->assertOk();self::assertSame('MENU',$this->code());
        $this->send([$this->event(['message'=>['text'=>'查詢班表']])])->assertOk();self::assertSame('未綁定!!請通知管理者綁定分析師編號。',end($this->messaging->replies)['text']);
        DB::table('ppb_analysts')->where('id',7)->update(['name'=>'正式名稱']);
        $this->send([$this->event(['message'=>['text'=>'查詢班表']])])->assertOk();self::assertSame('SCHEDULE',$this->code());Http::assertNothingSent();
    }
    public function test_pip_processing_long_lock_replies_without_mutation_and_success_releases_lock(): void
    {
        $this->setupWebhook();$this->send([$this->event(['message'=>['text'=>str_repeat('長',200)]])])->assertOk();$option=$this->option();
        $key='ppb-line-dm-long:'.app(\App\Services\Ppb\Line\LineWebhook::class)->realm().':1';$busy=Cache::lock($key,360);self::assertTrue($busy->get());$before=$this->businessSnapshot();
        $this->click($option);self::assertSame('LONG_COOLDOWN',$this->code());self::assertSame('⏳ 分析文上傳中，請稍候...',end($this->messaging->replies)['text']);self::assertSame($before,$this->businessSnapshot());
        $busy->release();$this->travel(11)->seconds();$this->click($option);self::assertSame('SAVED',$this->code());self::assertTrue(Cache::lock($key, 360)->get(fn () => true));
        $this->send([$this->event(['message'=>['text'=>str_repeat('新',200)]])])->assertOk();$this->click($this->option());self::assertSame('SAVED',$this->code());Http::assertNothingSent();
    }
    public function test_pip_276_and_wpf_908_adjust_message_long_twice_only_in_production(): void
    {
        $this->setupWebhook();config(['ppb_line.mode'=>'production','ppb_line.provider_id'=>'200','ppb_line.channel_id'=>'201','ppb_line.messaging_channel_id'=>'202',
            'ppb_line.gpt_adjustment_enabled'=>true,'ppb_line.gpt_adjustment_model'=>'gpt-5.4','ppb_line.gpt_api_key'=>'synthetic',
            'ppb_line.wp_publish_enabled'=>true,'ppb_line.wp_site'=>'https://csdatw.com','ppb_line.wp_user'=>'synthetic','ppb_line.wp_app_password'=>'synthetic']);
        $binding=\Mockery::mock(\App\Services\Ppb\Line\LineBindings::class);$binding->shouldReceive('lookup')->andReturnUsing(fn()=>['state'=>'bound','analyst'=>\App\Models\PpbAnalyst::find(7)]);$this->app->instance(\App\Services\Ppb\Line\LineBindings::class,$binding);
        $render='';$timeouts=[];Http::swap((new Factory)->preventStrayRequests()->fake(function($r,$options)use(&$render,&$timeouts){
            if(str_contains($r->url(),'api.openai.com')){$timeouts[]=$options['timeout'];$article=json_decode($r['messages'][1]['content'],true)['article'];return Http::response(['choices'=>[['message'=>['content'=>$article]]]]);}
            if($r->method()==='POST'){$render=$r['replacements']['{{content}}'];return Http::response(['post_id'=>123]);}
            return Http::response(['id'=>123,'status'=>'publish','author'=>17,'content'=>['raw'=>$render],'link'=>'https://csdatw.com/123']);
        }));
        $text="運彩分析解盤》12/31 A @ H By作者\n".str_repeat('長文分析。',50);
        $this->send([$this->event(['message'=>['text'=>$text]])])->assertOk();$this->click($this->option());self::assertSame('SAVED',$this->code());
        self::assertSame([120,120],$timeouts);self::assertCount(2,Http::recorded(fn($r)=>str_contains($r->url(),'api.openai.com')));Http::assertSentCount(4);
    }

    public static function jbotUploadResults():array{return [['match'],['timeout'],['manual']];}
    #[DataProvider('jbotUploadResults')]
    public function test_d2_signed_direct_message_upload_fills_number_or_keeps_success_on_timeout(string $result):void
    {
        $this->setupWebhook();DB::statement('ALTER TABLE ppb_games ADD COLUMN fixture_id INTEGER');
        DB::statement('CREATE TABLE ppb_sport_fixtures (id INTEGER PRIMARY KEY,sport TEXT,league TEXT,away_team TEXT,home_team TEXT,starts_at DATETIME)');
        DB::table('ppb_games')->where('id',1)->update(['fixture_id'=>1,'starts_at'=>now('UTC')->addHours(2)]);
        DB::table('ppb_sport_fixtures')->insert(['id'=>1,'sport'=>'籃球','league'=>'美國職籃','away_team'=>'A','home_team'=>'H','starts_at'=>now('UTC')->addHours(2)]);
        if ($result === 'manual') {
            DB::statement('ALTER TABLE ppb_games ADD COLUMN matchup_mode TEXT');
            DB::statement('ALTER TABLE ppb_games ADD COLUMN league TEXT');
            DB::table('ppb_games')->where('id',1)->update([
                'fixture_id'=>null, 'starts_at'=>null, 'league'=>'美國職籃', 'matchup_mode'=>'manual',
                'recommended_at'=>now('UTC')->addHour(),
            ]);
        }
        config(['ppb_schedule.jbot_enabled'=>true,'ppb_schedule.jbot_token'=>'synthetic-test-only']);
        $attempts=0;Http::fake(function()use($result,&$attempts){$attempts++;self::assertSame(0,DB::transactionLevel());if($result==='timeout')throw new \Illuminate\Http\Client\ConnectionException('synthetic');return Http::response(['data'=>[['id'=>'335','away'=>'A','home'=>'H','time'=>now('Asia/Taipei')->addHours(2)->toDateTimeString()]]]);});
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Foundation\Http\Events\RequestHandled::class, function () use (&$attempts) {
            self::assertSame(0, $attempts, 'The webhook must respond before the lottery lookup starts.');
        });
        $this->send([$this->event()])->assertOk();$this->click($this->option());
        self::assertSame('SAVED',$this->code());self::assertSame($result==='timeout'?null:'335',\App\Models\PpbGame::find(1)->lotteryNumber());
        self::assertStringContainsString('上傳成功。✅',end($this->messaging->replies)['text']);self::assertSame(1,$attempts);
    }

    public function test_d4_help_has_exact_seven_flex_buttons_and_configured_liff_urls():void
    {
        $this->setupWebhook();config(['ppb_line.webhook_menu_keyword'=>'/help']);
        foreach(['schedule','upload','longtext','stats','analyst'] as $page)config(['ppb_line.liff_ids.'.$page=>'test-'.$page]);
        $this->send([$this->event(['message'=>['text'=>'/help']])])->assertOk();self::assertSame('MENU',$this->code());
        $message=end($this->messaging->replies);self::assertSame('flex',$message['type']);self::assertSame('運彩分析師助手',$message['altText']);
        $contents=$message['contents']['body']['contents'];self::assertSame(['type'=>'text','text'=>'📋 運彩分析師助手','weight'=>'bold','size'=>'xl'],$contents[0]);
        $buttons=array_slice($contents,1,7);self::assertSame(['📅 查詢班表','✍️ 上傳短文','📝 上傳分析文','🏆 個人戰績','📊 分析師排行','⏰ 分析師輪值表','🖥️ 分析師工作台'],array_column(array_column($buttons,'action'),'label'));
        self::assertSame('https://liff.line.me/test-schedule',$buttons[0]['action']['uri']);self::assertSame(route('ppb.public.ranking'),$buttons[4]['action']['uri']);self::assertSame(route('ppb.public.rotation'),$buttons[5]['action']['uri']);
        foreach($buttons as $button){self::assertSame('link',$button['style']);self::assertSame('sm',$button['height']);}
        self::assertSame(['type'=>'text','text'=>'如有問題，請聯繫管理員。','size'=>'xs','color'=>'#999999','margin'=>'lg'],$contents[8]);Http::assertNothingSent();
    }
    public function test_d1_legacy_error_wording_short_check_precedes_reader_and_nontext_gets_reply():void
    {
        $this->setupWebhook();$before=$this->businessSnapshot();
        foreach(['image','sticker','audio'] as $type){$this->send([$this->event(['message'=>['type'=>$type]])])->assertOk();self::assertSame('不要和我聊天.. 我沒空😦',end($this->messaging->replies)['text']);}
        $this->send([$this->event(['message'=>['text'=>"\0"]])])->assertOk();self::assertSame('TEXT_TOO_SHORT',$this->code());self::assertSame('不要和我聊天.. 我沒空😦',end($this->messaging->replies)['text']);
        $this->send([$this->event(['message'=>['type'=>'file','id'=>'123','fileName'=>'a.txt','fileSize'=>6000000]])])->assertOk();self::assertSame('檔案下載失敗',end($this->messaging->replies)['text']);
        $this->send([$this->event(['message'=>['type'=>'file','id'=>'123','fileName'=>'a.exe','fileSize'=>10]])])->assertOk();self::assertSame('只支援 docx / odt / txt / pdf',end($this->messaging->replies)['text']);
        self::assertSame($before,$this->businessSnapshot());Http::assertNothingSent();
    }
    public function test_d1_expired_changed_assignment_and_restricted_account_keep_checks_but_legacy_text():void
    {
        $this->setupWebhook();$this->send([$this->event()])->assertOk();$option=$this->option();
        DB::table('ppb_assignments')->where('id',3)->update(['status'=>'cancelled']);$this->click($option);
        self::assertSame('目前沒有安排您的班次，請聯繫排班人員確認。',end($this->messaging->replies)['text']);
        $this->travel(601)->seconds();$this->click($option);self::assertSame('已取消上傳。',end($this->messaging->replies)['text']);
        DB::table('ppb_analysts')->where('id',7)->update(['status'=>'inactive']);$this->send([$this->event()])->assertOk();self::assertSame('DENIED',$this->code());
        self::assertSame('歡迎加入CSDA運彩協會，請通知管理者綁定分析師編號。',end($this->messaging->replies)['text']);self::assertSame(0,DB::table('ppb_line_pending_contacts')->count());
    }
    public function test_d4_missing_liff_config_never_replies_with_old_placeholder_or_invalid_flex():void
    {
        $this->setupWebhook();
        \Illuminate\Support\Facades\Log::spy();
        config(['ppb_line.webhook_menu_keyword'=>'/help','ppb_line.liff_ids.upload'=>'','ppb_line.liff_ids.stats'=>' ']);
        $this->send([$this->event(['message'=>['text'=>'/help']])])->assertOk();
        self::assertSame('MENU',$this->code());
        self::assertSame(['type'=>'text','text'=>'系統設定尚未完成，請通知管理員協助處理。'],end($this->messaging->replies));
        \Illuminate\Support\Facades\Log::shouldHaveReceived('warning')->with('LINE 選單設定不完整', ['missing'=>['PPB_LINE_LIFF_UPLOAD_ID','PPB_LINE_LIFF_STATS_ID']])->once();
        Http::assertNothingSent();
    }


    public function test_receipt_only_reclaims_expired_attempt_and_never_repeats_done(): void
    {
        $this->setupWebhook();
        $event=$this->event(['type'=>'follow']);
        $receipts=DB::table('ppb_line_webhook_receipts');
        $receipts->insert(['realm_hash'=>app(\App\Services\Ppb\Line\LineWebhook::class)->realm(),
            'event_hash'=>hash_hmac('sha256',$event['webhookEventId'],config('app.key')),
            'status'=>'processing','created_at'=>now(),'updated_at'=>now()]);
        $this->send([$event])->assertStatus(503);
        self::assertCount(0,$this->messaging->replies);
        $this->travel(15)->minutes();
        $this->send([$event])->assertOk();
        self::assertSame('FOLLOW',$receipts->sole()->result_code);
        $this->travel(30)->minutes();
        $this->send([$event])->assertOk();
        self::assertCount(1,$this->messaging->replies);
        self::assertSame('done',$receipts->sole()->status);
        Http::assertNothingSent();
    }

    public function test_unexpected_exception_releases_receipt_and_redelivery_skips_completed_sibling(): void
    {
        $this->setupWebhook();
        $events=[$this->event(),$this->event()];
        $worker=$this->mock(\App\Services\Ppb\Line\LineWebhook::class);
        $worker->shouldReceive('realm')->andReturn('synthetic');
        $worker->shouldReceive('event')->once()->ordered()->andReturn('FIRST');
        $worker->shouldReceive('event')->once()->ordered()->andThrow(new \RuntimeException('private'));
        $worker->shouldReceive('event')->once()->ordered()->andReturn('SECOND');
        $this->send($events)->assertStatus(503)->assertDontSee('private');
        $this->assertDatabaseCount('ppb_line_webhook_receipts',1);
        $this->send($events)->assertOk();
        $this->send($events)->assertOk();
        self::assertSame(['FIRST','SECOND'], DB::table('ppb_line_webhook_receipts')->orderBy('id')->pluck('result_code')->all());
        Http::assertNothingSent();
    }


    public function test_both_locks_cover_long_processing_and_do_not_release_a_successor(): void
    {
        $this->setupWebhook();
        $this->send([$this->event(['message'=>['text'=>str_repeat('長',200)]])])->assertOk();
        $realm = app(\App\Services\Ppb\Line\LineWebhook::class)->realm();
        $hash = app(LinePolicy::class)->userHash('U'.str_repeat('a',32));
        $keys = ["ppb-line-dm-lock:$realm:$hash", "ppb-line-dm-long:$realm:1"];
        $busy = $successors = [];
        $effects = \Mockery::mock(\App\Services\Ppb\Line\LineManuscriptEffects::class);
        $effects->shouldReceive('run')->once()->andReturnUsing(function () use ($keys, &$busy, &$successors) {
            $this->travel(210)->seconds();
            foreach ($keys as $key) $busy[] = Cache::lock($key, 5)->get();
            $this->travel(151)->seconds();
            foreach ($keys as $key) {
                $lock = Cache::lock($key, 360);
                if ($lock->get()) $successors[] = $lock;
            }
            return null;
        });
        $this->app->instance(\App\Services\Ppb\Line\LineManuscriptEffects::class, $effects);
        $this->click($this->option());
        self::assertSame([false,false], $busy);
        self::assertCount(2, $successors);
        foreach ($successors as $lock) self::assertTrue($lock->release());
        Http::assertNothingSent();
    }
}
