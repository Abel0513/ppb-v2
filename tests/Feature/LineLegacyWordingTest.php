<?php
namespace Tests\Feature;

use App\Models\{PpbAssignment,PpbAnalyst};
use App\Services\Ppb\Line\{LineMessaging,LinePolicy,LineWebhook,LineBindings,LineManuscriptEffects};
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{DB,Cache,Crypt,Http};
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

class LineLegacyWordingTest extends TestCase
{
    use LineBusinessFixture;
    private $messages;private int $sequence=0;
    private function setupBot(): void
    {
        $this->businessDatabase();Cache::flush();$this->travelTo(CarbonImmutable::parse('2026-12-10 03:20:00','UTC'));
        DB::table('ppb_games')->where('id',1)->update(['recommended_at'=>'2026-12-10 04:30:00','matchup_text'=>'MLB 測試上傳A @ 測試上傳B']);
        config(['ppb_line.webhook_enabled'=>true,'ppb_line.messaging_channel_id'=>'102','ppb_line.production_messaging_channel_id'=>'202',
            'ppb_line.messaging_channel_secret'=>'synthetic','ppb_line.webhook_destination'=>'U'.str_repeat('c',32)]);
        DB::statement('CREATE TABLE ppb_line_pending_contacts (id INTEGER PRIMARY KEY,realm_hash TEXT,user_hash TEXT,line_user_id_encrypted TEXT,line_display_name_encrypted TEXT,status TEXT,created_at DATETIME,updated_at DATETIME,UNIQUE(realm_hash,user_hash))');
        DB::statement('CREATE TABLE ppb_line_webhook_receipts (id INTEGER PRIMARY KEY,realm_hash TEXT,event_hash TEXT,status TEXT,result_code TEXT,created_at DATETIME,updated_at DATETIME,UNIQUE(realm_hash,event_hash))');
        $this->messages=new class extends LineMessaging {
            public array $replies=[],$pushes=[],$order=[];public $onReply=null;
            public function reply(string $token,array $message): bool {$this->replies[]=$message;$this->order[]='reply';if($this->onReply)($this->onReply)($message);return true;}
            public function push(string $user,string $text): bool {$this->pushes[]=$text;$this->order[]='push';return true;}
            public function profile(string $user): ?string {return 'Synthetic profile';}
        };$this->app->instance(LineMessaging::class,$this->messages);
    }
    private function send(array $fields=[],string $char='a'): void
    {
        $event=array_replace_recursive(['type'=>'message','webhookEventId'=>'wording-'.++$this->sequence,'replyToken'=>'synthetic',
            'source'=>['type'=>'user','userId'=>'U'.str_repeat($char,32)],'message'=>['type'=>'text','text'=>"我的推薦\n".str_repeat('分析',25)]],$fields);
        $body=json_encode(['destination'=>config('ppb_line.webhook_destination'),'events'=>[$event]],JSON_UNESCAPED_UNICODE);
        $sig=base64_encode(hash_hmac('sha256',$body,'synthetic',true));
        $this->call('POST','https://v2.csdatw.xyz/api/line/webhook',[],[],[],['CONTENT_TYPE'=>'application/json','HTTP_ACCEPT'=>'application/json','HTTP_X_LINE_SIGNATURE'=>$sig],$body)->assertOk();
    }
    private function state(string $char='a'): ?array
    {
        $key='ppb-line-dm:'.app(LineWebhook::class)->realm().':'.app(LinePolicy::class)->context().':'.app(LinePolicy::class)->userHash('U'.str_repeat($char,32));$raw=Cache::get($key);
        return is_string($raw)?json_decode(Crypt::decryptString($raw),true):null;
    }
    private function choose(int $id): void
    {
        $state=$this->state();$choice=array_values(array_filter($state['choices'],fn($r)=>$r['id']===$id))[0];
        $this->send(['type'=>'postback','postback'=>['data'=>'dm:'.$state['menu'].':s:'.$choice['token']]]);
    }
    private function replyText(): string {return end($this->messages->replies)['text'];}
    public function test_unbound_every_message_and_follow_use_exact_welcome_and_one_pending_contact(): void
    {
        $this->setupBot();config(['ppb_line.webhook_menu_keyword'=>'synthetic-menu']);
        $count=0;foreach([['message'=>['text'=>'synthetic-menu']],[],['type'=>'follow']] as $event){$this->send($event,'d');self::assertCount(++$count,$this->messages->replies);self::assertSame('歡迎加入CSDA運彩協會，請通知管理者綁定分析師編號。',$this->replyText());}
        self::assertSame(1,DB::table('ppb_line_pending_contacts')->count());self::assertSame(2,DB::table('ppb_analysts')->count());self::assertNull($this->state('d'));Http::assertNothingSent();
    }
    public function test_temporary_name_and_bound_follow_text_are_exact(): void
    {
        $this->setupBot();config(['ppb_line.temporary_names'=>['Synthetic 7']]);$this->send();self::assertSame('未綁定!!請通知管理者綁定分析師編號。',$this->replyText());
        $this->send(['type'=>'follow']);self::assertSame('歡迎回到CSDA運彩協會。',$this->replyText());self::assertSame(0,DB::table('ppb_line_pending_contacts')->count());
    }
    public static function rejectedText(): array
    {
        return [[str_repeat('文',17),'不要和我聊天.. 我沒空😦'],[str_repeat('文',18),"🚫上傳推薦+短文，請【換行】將推薦與短文區隔。\n\n範例:\n我的推薦\n響尾蛇Nelson近期回穩，近2場都繳出優質先發，在主場防禦率僅2字頭，對手打擊率才2，本場要單隊打大不容易"],[str_repeat('文',120),'短文長度限制為120字。'],[str_repeat('文',199),'短文長度限制為120字。']];
    }
    #[DataProvider('rejectedText')]
    public function test_rejection_messages_match_legacy_exactly(string $text,string $expected): void
    {
        $this->setupBot();$before=$this->businessSnapshot();$this->send(['message'=>['text'=>$text]]);self::assertSame($expected,$this->replyText());self::assertSame($before,$this->businessSnapshot());self::assertNull($this->state());
    }
    public function test_menu_paging_keeps_cancel_last_under_thirteen_and_cancel_invalidates_only_sender_menu(): void
    {
        $this->setupBot();
        // Exercise pagination while the morning assignments are still open.
        $this->travelTo(CarbonImmutable::parse('2026-12-10 11:20:00', 'Asia/Taipei'));
        DB::table('ppb_submissions')->delete();DB::table('ppb_assignments')->delete();
        foreach(range(10,34) as $id)DB::table('ppb_assignments')->insert(['id'=>$id,'game_id'=>1,'current_analyst_id'=>7,'original_analyst_id'=>7,'kind'=>'pick','slot_no'=>$id,'status'=>'active']);
        $this->send();self::assertSame('請選擇要上傳的場次：',$this->replyText());$old=$this->messages->replies[0]['quickReply']['items'][0]['action']['data'];
        foreach([12,13,7] as $page=>$count){
            $items=end($this->messages->replies)['quickReply']['items'];self::assertCount($count,$items);self::assertSame(['type'=>'postback','label'=>'取消上傳','data'=>'dm:'.$this->state()['menu'].':cancel_upload'],end($items)['action']);
            if($page<2){$next=array_values(array_filter($items,fn($r)=>$r['action']['label']==='下一頁'))[0];$this->send(['type'=>'postback','postback'=>['data'=>$next['action']['data']]]);}
        }
        $cancel=end($items)['action']['data'];
        $this->send(['type'=>'postback','postback'=>['data'=>$cancel]],'b');self::assertNotNull($this->state());
        $this->send(['type'=>'postback','postback'=>['data'=>$cancel]]);self::assertSame('已取消上傳。',$this->replyText());self::assertNull($this->state());
        $this->send(['type'=>'postback','postback'=>['data'=>$old]]);self::assertSame('已取消上傳。',$this->replyText());self::assertSame(0,DB::table('ppb_submissions')->count());
    }
    public function test_no_offer_and_no_schedule_share_exact_legacy_message(): void
    {
        $this->setupBot();DB::table('ppb_assignments')->update(['status'=>'cancelled']);$this->send();self::assertSame('目前沒有安排您的班次，請聯繫排班人員確認。',$this->replyText());self::assertArrayNotHasKey('quickReply',end($this->messages->replies));
        config(['ppb_line.webhook_schedule_keyword'=>'synthetic-schedule']);$this->send(['message'=>['text'=>'synthetic-schedule']]);self::assertSame('目前沒有安排您的班次，請聯繫排班人員確認。',$this->replyText());
    }
    public static function shortKinds(): array {return [['pick','推薦+短文'],['bonus','BONUS']];}
    #[DataProvider('shortKinds')]
    public function test_short_success_formats_date_type_and_normalized_matchup(string $kind,string $label): void
    {
        $this->setupBot();DB::table('ppb_assignments')->where('id',3)->update(['kind'=>$kind]);DB::table('ppb_submissions')->where('id',3)->update(['kind'=>$kind]);
        $this->send();$this->choose(3);self::assertSame("12/10(四) ".$label."\n【測試上傳A@測試上傳B】\n上傳成功。✅",$this->replyText());self::assertSame([],$this->messages->pushes);
    }
    public function test_empty_matchup_success_uses_unknown_game(): void
    {
        $this->setupBot();DB::table('ppb_games')->where('id',1)->update(['matchup_text'=>'']);$this->send();$this->choose(3);self::assertSame("12/10(四) 推薦+短文\n【未知賽事】\n上傳成功。✅",$this->replyText());
    }
    public function test_long_progress_precedes_save_and_completion_is_push_without_link_when_wp_off(): void
    {
        $this->setupBot();$text=str_repeat('長',200);$this->send(['message'=>['text'=>$text]]);
        $this->messages->onReply=function($message){if($message['text']==='⏳ 分析文上傳中，請稍候...')self::assertSame('PRIVATE_7',DB::table('ppb_submissions')->where('id',1)->value('analysis_text'));};
        $this->choose(1);self::assertSame('⏳ 分析文上傳中，請稍候...',$this->replyText());self::assertSame(['reply','reply','push'],$this->messages->order);
        self::assertSame(['長文已儲存，非正式模式，未開放官網發布。請聯絡管理員，請勿重複上傳。'],$this->messages->pushes);
        $this->messages->onReply=null;$this->travel(11)->seconds();$this->send(['message'=>['text'=>$text]]);$this->choose(1);self::assertSame('⏳ 分析文上傳中，請稍候...',$this->replyText());self::assertCount(2,$this->messages->pushes);Http::assertNothingSent();
    }
    public function test_schedule_format_marks_only_missing_submissions_and_separates_items_by_blank_line(): void
    {
        $this->setupBot();config(['ppb_line.webhook_schedule_keyword'=>'synthetic-schedule']);
        DB::table('ppb_submissions')->where('id',3)->update(['status'=>'submitted','submitted_at'=>now()]);
        DB::table('ppb_assignments')->insert(['id'=>4,'game_id'=>1,'current_analyst_id'=>7,'original_analyst_id'=>7,'kind'=>'bonus','status'=>'active','slot_no'=>4]);
        DB::table('ppb_submissions')->insert(['id'=>4,'assignment_id'=>4,'game_id'=>1,'submitted_analyst_id'=>7,'kind'=>'bonus','status'=>'legacy_imported','recommend_pick'=>'主勝','analysis_text'=>'理由']);
        $this->send(['message'=>['text'=>'synthetic-schedule']]);
        self::assertSame("12/10(四) BONUS\n【MLB 測試上傳A @ 測試上傳B】\n\n12/10(四) 分析文\n【MLB 測試上傳A @ 測試上傳B】\n🆘未上傳!\n\n12/10(四) 推薦+短文\n【MLB 測試上傳A @ 測試上傳B】",$this->replyText());
    }
    public function test_schedule_marks_blank_or_zero_content_and_unknown_matchup_like_report_schedule(): void
    {
        // PIP:594 未知賽事; PIP:609-611 empty(trim(recommend_pick)) || empty(trim(short_analysis)) => 🆘未上傳!
        $this->setupBot();config(['ppb_line.webhook_schedule_keyword'=>'synthetic-schedule']);
        DB::table('ppb_games')->where('id',1)->update(['matchup_text'=>'']);
        DB::table('ppb_submissions')->where('id',3)->update(['status'=>'submitted','submitted_at'=>now(),'recommend_pick'=>'主勝','analysis_text'=>'0']);
        DB::table('ppb_assignments')->insert(['id'=>4,'game_id'=>1,'current_analyst_id'=>7,'original_analyst_id'=>7,'kind'=>'bonus','status'=>'active','slot_no'=>4]);
        DB::table('ppb_submissions')->insert(['id'=>4,'assignment_id'=>4,'game_id'=>1,'submitted_analyst_id'=>7,'kind'=>'bonus','status'=>'legacy_imported']);
        $this->send(['message'=>['text'=>'synthetic-schedule']]);
        self::assertSame("12/10(四) BONUS\n【未知賽事】\n🆘未上傳!\n\n12/10(四) 分析文\n【未知賽事】\n🆘未上傳!\n\n12/10(四) 推薦+短文\n【未知賽事】\n🆘未上傳!",$this->replyText());
    }
    public static function wpFlag(): array {return [[true],[false]];}
    #[DataProvider('wpFlag')]
    public function test_long_completion_appends_only_returned_link_when_wp_is_enabled(bool $enabled): void
    {
        $this->setupBot();config(['ppb_line.mode'=>'production','ppb_line.provider_id'=>'200','ppb_line.channel_id'=>'201','ppb_line.messaging_channel_id'=>'202','ppb_line.wp_publish_enabled'=>$enabled]);
        $bindings=Mockery::mock(LineBindings::class);$bindings->shouldReceive('lookup')->andReturnUsing(fn()=>['state'=>'bound','analyst'=>PpbAnalyst::findOrFail(7)]);$this->app->instance(LineBindings::class,$bindings);
        $effects=Mockery::mock(LineManuscriptEffects::class);$effects->shouldReceive('run')->once()->with(1,'long',true)->andReturn('https://csdatw.com/?p=123');$this->app->instance(LineManuscriptEffects::class,$effects);
        $this->send(['message'=>['text'=>str_repeat('長',200)]]);$this->choose(1);
        self::assertSame($enabled ? "12/10(四) 分析文\n【測試上傳A@測試上傳B】\n上傳成功。✅\nhttps://csdatw.com/?p=123" : '長文已儲存，官網發布功能未開啟。請聯絡管理員，請勿重複上傳。',$this->messages->pushes[0]);Http::assertNothingSent();
    }
    public static function weekdayCases(): array
    {
        return [['2026-12-05 17:00:00','12/6(日)'],['2026-12-06 17:00:00','12/7(一)'],['2026-12-07 17:00:00','12/8(二)'],['2026-12-08 17:00:00','12/9(三)'],['2026-12-09 17:00:00','12/10(四)'],['2026-12-10 17:00:00','12/11(五)'],['2026-12-11 17:00:00','12/12(六)']];
    }
    #[DataProvider('weekdayCases')]
    public function test_recommended_time_uses_taipei_date_and_exact_weekday(string $utc,string $label): void
    {
        $this->setupBot();$this->travelTo(CarbonImmutable::parse($utc,'UTC')->subMinutes(30));DB::table('ppb_games')->where('id',1)->update(['recommended_at'=>$utc]);
        $this->send();$this->choose(3);self::assertSame($label." 推薦+短文\n【測試上傳A@測試上傳B】\n上傳成功。✅",$this->replyText());
    }
    public function test_d1_errors_use_owner_confirmed_text_and_long_save_failure_does_not_reuse_reply_token(): void
    {
        $this->setupBot();$this->send(['message'=>['type'=>'file','fileName'=>'draft.txt','fileSize'=>5242881,'id'=>'123']]);self::assertSame('檔案下載失敗',$this->replyText());
        $this->send(['message'=>['type'=>'file','fileName'=>'draft.php','fileSize'=>1,'id'=>'123']]);self::assertSame('只支援 docx / odt / txt / pdf',$this->replyText());
        DB::table('ppb_analysts')->where('id',7)->update(['status'=>'inactive']);$this->send();self::assertSame('歡迎加入CSDA運彩協會，請通知管理者綁定分析師編號。',$this->replyText());DB::table('ppb_analysts')->where('id',7)->update(['status'=>'active']);
        $this->send();DB::table('ppb_assignments')->where('id',3)->update(['status'=>'cancelled']);$this->choose(3);self::assertSame('目前沒有安排您的班次，請聯繫排班人員確認。',$this->replyText());
        $this->send(['message'=>['text'=>str_repeat('長',200)]]);DB::table('ppb_assignments')->where('id',1)->update(['status'=>'cancelled']);$before=count($this->messages->replies);$this->choose(1);
        self::assertCount($before+1,$this->messages->replies);self::assertSame('⏳ 分析文上傳中，請稍候...',$this->replyText());self::assertSame(['目前沒有安排您的班次，請聯繫排班人員確認。'],$this->messages->pushes);Http::assertNothingSent();
    }
}
