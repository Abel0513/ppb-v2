<?php
namespace Tests\Feature;

use App\Models\{PpbAccount,PpbGame};
use App\Services\Ppb\{ScheduleManager,ScheduleVersion};
use App\Services\Ppb\Line\{LineManuscriptEffects,LineOperations,LineMessaging,LongTextFormatter,LongTextReader};
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\{DB,Http,Cache};
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;
use Tests\Support\ManuscriptRevision;

class LongPostFormatTest extends TestCase
{
    use ManuscriptRevision;
    use LineBusinessFixture;
    private array $payloads=[];
    private function production(): void
    {
        config(['ppb_line.mode'=>'production','ppb_line.provider_id'=>'200','ppb_line.channel_id'=>'201',
            'ppb_line.production_analyst_ids'=>[7],'ppb_line.wp_publish_enabled'=>true,
            'ppb_line.wp_site'=>'https://csdatw.com','ppb_line.wp_user'=>'synthetic','ppb_line.wp_app_password'=>'synthetic']);
    }
    private function wp(?callable $raw=null,?string $adjusted=null): void
    {
        $post=null;
        $tree=[['id'=>'a','elType'=>'section','elements'=>[]],['id'=>'b','elType'=>'section','elements'=>[[],['id'=>'2fbce247','elType'=>'widget','widgetType'=>'text-editor','settings'=>['editor'=>'{{content}}']]]]];
        Http::swap((new Factory)->preventStrayRequests()->fake(function($request)use($raw,$adjusted,&$post,$tree){
            if(str_contains($request->url(),'api.openai.com')) return Http::response(['choices'=>[['message'=>['content'=>$adjusted]]]]);
            if(str_contains($request->url(),'elementor_library'))return Http::response(['id'=>20855,'meta'=>['_elementor_data'=>json_encode($tree)]]);
            if($request->method()==='POST'){
                $this->payloads[]=$request->data();$content=$request['replacements']['{{content}}'];$tree[1]['elements'][1]['settings']['editor']=$content;
                $post=['id'=>123,'status'=>'publish','author'=>17,'slug'=>$request['slug'] ?? 'synthetic','link'=>'https://csdatw.com/synthetic/','date'=>'2026-12-01T11:00:00','date_gmt'=>'2026-12-01T03:00:00','title'=>['raw'=>$request['post_title']],
                    'content'=>['raw'=>$raw?$raw($content):'','rendered'=>$content],'meta'=>['_elementor_data'=>json_encode($tree)]];
                return Http::response(['post_id'=>123]);
            }
            return Http::response($post);
        }));
    }

    private function pending(): void {DB::table('ppb_line_manuscript_states')->where('assignment_id',1)->update(['wp_status'=>'pending']);}
    private function state(): object {return DB::table('ppb_line_manuscript_states')->where('assignment_id',1)->sole();}
    private function staff(): void
    {
        $account=Mockery::mock(PpbAccount::class)->makePartial();$account->forceFill(['id'=>71,'is_active'=>true,'name'=>'Synthetic staff']);
        $roles=Mockery::mock(\Illuminate\Database\Eloquent\Relations\BelongsToMany::class);$roles->shouldReceive('where')->andReturnSelf();$roles->shouldReceive('exists')->andReturn(false);$account->shouldReceive('roles')->andReturn($roles);
        $account->shouldReceive('hasPpbPermission')->andReturn(true);$this->actingAs($account,'ppb');
    }
    private function fillNumber(string $number='12345',array $extra=[])
    {
        if(!\Illuminate\Support\Facades\Schema::hasColumn('ppb_games','has_long_article'))DB::statement('ALTER TABLE ppb_games ADD COLUMN has_long_article INT DEFAULT 1');
        $this->staff();$game=PpbGame::findOrFail(1);
        return $this->putJson('https://v2.csdatw.xyz/admin/games/1', $extra+['revision_token'=>ScheduleVersion::game($game),'play_type'=>1,'play_value'=>'2.5','market_type'=>1,'lottery_no'=>$number]);
    }
    public function test_webhook_preserves_normalized_bytes_and_number_correction_replaces_same_post(): void
    {
        $this->businessDatabase();Cache::flush();
        config(['ppb_line.webhook_enabled'=>true,'ppb_line.messaging_channel_id'=>'102','ppb_line.production_messaging_channel_id'=>'202',
            'ppb_line.messaging_channel_secret'=>'synthetic','ppb_line.webhook_destination'=>'U'.str_repeat('c',32)]);
        DB::statement('CREATE TABLE ppb_line_pending_contacts (id INTEGER PRIMARY KEY,realm_hash TEXT,user_hash TEXT,line_user_id_encrypted TEXT,line_display_name_encrypted TEXT,status TEXT,created_at DATETIME,updated_at DATETIME)');
        DB::statement('CREATE TABLE ppb_line_webhook_receipts (id INTEGER PRIMARY KEY,realm_hash TEXT,event_hash TEXT,status TEXT,result_code TEXT,created_at DATETIME,updated_at DATETIME)');
        $messages=new class extends LineMessaging {
            public array $replies=[];
            public function reply(string $token,array $message): bool {$this->replies[]=$message;return true;}
            public function push(string $user,string $text): bool {return true;}
        };$this->app->instance(LineMessaging::class,$messages);
        $text="\r\n運彩分析解盤》A<B & C\r\n\r\n▍ 第一段\r".str_repeat('原文分析內容。',30)."\r\n  \r\n本場推薦\r\n<script>alert(1)</script>\r\n";
        $sequence=0;
        $send=function(array $fields)use(&$sequence){
            $event=$fields+['webhookEventId'=>'format-'.++$sequence,'replyToken'=>'synthetic','source'=>['type'=>'user','userId'=>'U'.str_repeat('a',32)]];
            $body=json_encode(['destination'=>config('ppb_line.webhook_destination'),'events'=>[$event]],JSON_UNESCAPED_UNICODE);
            $this->call('POST','https://v2.csdatw.xyz/api/line/webhook',[],[],[],['CONTENT_TYPE'=>'application/json','HTTP_ACCEPT'=>'application/json','HTTP_X_LINE_SIGNATURE'=>base64_encode(hash_hmac('sha256',$body,'synthetic',true))],$body)->assertOk();
        };
        $send(['type'=>'message','message'=>['type'=>'text','text'=>$text]]);
        $send(['type'=>'postback','postback'=>['data'=>$messages->replies[0]['quickReply']['items'][0]['action']['data']]]);
        $normalized=LongTextFormatter::normalize($text);
        self::assertSame($normalized,DB::table('ppb_submissions')->where('assignment_id',1)->value('analysis_text'));
        $originalVersion=app(\App\Services\Ppb\Line\ManuscriptArchive::class)->latest('assignment',1);
        self::assertSame($text,$originalVersion->raw_text);self::assertSame('line_dm',$originalVersion->source);
        $this->production();$this->wp();app(LineManuscriptEffects::class)->run(1,'long');
        self::assertSame('published',$this->state()->wp_status);self::assertStringContainsString('運彩編號8888',$this->payloads[0]['replacements']['{{content}}']);
        $this->fillNumber()->assertRedirect();self::assertSame('12345',PpbGame::find(1)->lotteryNumber());
        self::assertCount(2,$this->payloads);$content=$this->payloads[1]['replacements']['{{content}}'];
        self::assertSame(123,$this->payloads[1]['target_post_id']);self::assertStringContainsString('運彩編號12345',$content);self::assertStringNotContainsString('8888',$content);
        self::assertSame((new \Tests\Support\LegacyLongTextOracle)->format($normalized,'Synthetic 7','運彩編號12345｜&thinsp;A&thinsp;@&thinsp;H','1月1日 00:00')['content'],$content);
        $blank=count(array_filter(explode("\n",$normalized),fn($line)=>trim($line)===''));
        self::assertSame(0,substr_count($content,'class="ppb-long-gap"'));
        self::assertStringNotContainsString('<style',$content);self::assertStringNotContainsString('yl-post-card {',$content);
        self::assertStringNotContainsString('<script>',$content);self::assertStringContainsString('&lt;script&gt;',$content);
        app(\App\Services\Ppb\Line\ManuscriptArchive::class)->republish(1);$this->pending();Cache::flush();app(LineManuscriptEffects::class)->run(1,'long');
        self::assertSame($content,$this->payloads[2]['replacements']['{{content}}']);self::assertSame(123,$this->payloads[2]['target_post_id']);
        self::assertSame($normalized,DB::table('ppb_submissions')->where('assignment_id',1)->value('analysis_text'));
        Http::assertSentCount(12);
    }
    public static function badContents(): array {return [['duplicate'],['css'],['two_cards']];}
    #[DataProvider('badContents')]
    public function test_invalid_wp_content_is_uncertain_and_never_reposted(string $kind): void
    {
        $this->businessDatabase();$this->sendManuscript(1,true)->assertOk();$this->production();
        $this->wp(fn($content)=>match($kind){'duplicate'=>$content.$content,'css'=>$content.'yl-post-card { color:red; }','two_cards'=>'<div class="yl-post-card"></div><div class="yl-post-card">'.$content.'</div>',default=>'<p>Missing content</p>'});
        app(LineManuscriptEffects::class)->run(1,'long');app(LineManuscriptEffects::class)->run(1,'long');
        self::assertSame('uncertain',$this->state()->wp_status);self::assertNull(DB::table('ppb_games')->value('wp_locked_at'));
        self::assertSame(1,DB::table('ppb_schedule_events')->where('event','line.publish_content_mismatch')->count());Http::assertSentCount(2);
    }
    public function test_liff_trims_only_blank_edge_lines_and_preserves_literal_markup_and_inner_blanks(): void
    {
        $this->businessDatabase();$text=" \r\n<p>正文</p>\r\n\r最後\r\n ";
        $this->sendManuscript(1,true,['text'=>$text])->assertOk();
        self::assertSame(LongTextFormatter::normalize($text),DB::table('ppb_submissions')->where('assignment_id',1)->value('analysis_text'));
    }
    public function test_durable_adjustment_snapshot_survives_cache_clear_and_number_correction(): void
    {
        $this->businessDatabase();$text="運彩分析解盤》12/31 A @ H By作者\n".str_repeat('原文',40);$adjusted="運彩分析解盤》12/31 GPT @ H By作者\n".str_repeat('校正',40);
        $this->sendManuscript(1,true,['text'=>$text])->assertOk();$this->production();
        config(['ppb_line.gpt_adjustment_enabled'=>true,'ppb_line.gpt_api_key'=>'synthetic','ppb_line.gpt_adjustment_model'=>'synthetic']);$this->wp(null,$adjusted);
        app(LineManuscriptEffects::class)->run(1,'long');$first=$this->payloads[0]['replacements']['{{content}}'];
        self::assertStringContainsString('校正校正',$first);self::assertSame('運彩分析解盤》12/31 A @ H By作者',$this->payloads[0]['post_title']);
        Cache::flush();$this->pending();app(LineManuscriptEffects::class)->run(1,'long');self::assertSame($first,$this->payloads[1]['replacements']['{{content}}']);
        $this->fillNumber()->assertRedirect();self::assertCount(3,$this->payloads);self::assertStringContainsString('校正校正',$this->payloads[2]['replacements']['{{content}}']);
        Http::assertSent(fn($r)=>str_contains($r->url(),'api.openai.com'));self::assertCount(1,Http::recorded(fn($r)=>str_contains($r->url(),'api.openai.com')));
        self::assertStringNotContainsString('校正',DB::table('ppb_schedule_events')->where('event','like','line.render.%')->value('detail_json'));
        self::assertSame($text,DB::table('ppb_submissions')->where('assignment_id',1)->value('analysis_text'));
    }
    public static function lineCounts(): array {return [[10,11,true],[10,9,true],[10,12,true],[10,8,true],[1,2,true]];}
    #[DataProvider('lineCounts')]
    public function test_wpf_1159_has_no_adjustment_line_count_guard(int $before,int $after,bool $accepted): void
    {
        $this->businessDatabase();config(['ppb_line.gpt_adjustment_enabled'=>true,'ppb_line.gpt_api_key'=>'synthetic','ppb_line.gpt_adjustment_model'=>'synthetic']);
        $original=implode("\n",array_fill(0,$before,str_repeat('原',20)));$adjusted=implode("\n",array_fill(0,$after,str_repeat('改',20)));
        // Keep character ratio valid even when testing one-to-two lines.
        if($after===2)$adjusted=implode("\n",array_fill(0,$after,str_repeat('改',10)));
        Http::swap((new Factory)->preventStrayRequests()->fake(['*'=>Http::response(['choices'=>[['message'=>['content'=>$adjusted]]]])]));
        self::assertSame($accepted?$adjusted:$original,(new \ReflectionMethod(LineManuscriptEffects::class,'adjust'))->invoke(app(LineManuscriptEffects::class),$original));
    }
    public function test_raw_crlf_manuscript_admin_preview_is_one_escaped_pre_wrap_container(): void
    {
        $this->businessDatabase();$this->sendManuscript(1,true)->assertOk();$raw="第一段\r\n\r\n<script>第二段</script>\r末段";
        DB::table('ppb_submissions')->where('assignment_id',1)->update(['analysis_text'=>$raw,'status'=>'approved']);
        // Owner 2026-12-16 removed the per-game review page; the stored raw text stays untouched.
        $this->staff();$this->get('https://v2.csdatw.xyz/admin/games/1/manuscripts')->assertNotFound();
        self::assertSame($raw,DB::table('ppb_submissions')->where('assignment_id',1)->value('analysis_text'));
    }
    public function test_number_exception_does_not_unlock_matchup_dates_or_existing_number(): void
    {
        $this->businessDatabase();$this->sendManuscript(1,true)->assertOk();$this->production();$this->wp();app(LineManuscriptEffects::class)->run(1,'long');
        $old=DB::table('ppb_games')->where('id',1)->first();$this->fillNumber('13579',['manual_matchup'=>'UNAUTHORIZED'])->assertUnprocessable()->assertJsonValidationErrors('lottery_no');
        $this->fillNumber('13579',['starts_at'=>'2027-01-10 00:00:00','notes'=>'erase','game_number'=>99])->assertRedirect();
        $new=DB::table('ppb_games')->where('id',1)->first();foreach(['matchup_text','starts_at','recommended_at','game_number','wp_locked_at']as$key)self::assertSame($old->$key,$new->$key);
        self::assertSame('published',$this->state()->wp_status);$this->fillNumber('24680')->assertRedirect();self::assertSame('24680',PpbGame::find(1)->lotteryNumber());self::assertCount(3,$this->payloads);
    }
    public static function unprovenNumbers(): array
    {
        return [['missing_audit',true],['explicit_false',true],['other_publication',true],['uncertain',false],['real_number',false],['cancelled',false]];
    }
    #[DataProvider('unprovenNumbers')]
    public function test_manual_number_sync_uses_current_wp_checks_instead_of_placeholder_audit(string $reason,bool $allowed): void
    {
        $this->businessDatabase();$this->sendManuscript(1,true)->assertOk();$this->production();$this->wp();app(LineManuscriptEffects::class)->run(1,'long');
        switch($reason){
            case 'missing_audit': DB::table('ppb_schedule_events')->where('event','line.publish_verified')->delete();break;
            case 'explicit_false': DB::table('ppb_schedule_events')->where('event','line.publish_verified')->update(['detail_json'=>json_encode(['assignment_id'=>1,'post_id'=>123,'placeholder_number'=>false])]);break;
            case 'other_publication': DB::table('ppb_publications')->insert(['game_id'=>1,'wp_site'=>'https://csdatw.com','wp_post_id'=>'456','status'=>'published','verified_at'=>now()]);break;
            case 'uncertain': DB::table('ppb_line_manuscript_states')->where('assignment_id',1)->update(['wp_status'=>'uncertain']);break;
            case 'real_number': DB::table('ppb_games')->where('id',1)->update(['notes'=>'{"lottery_no":"7777"}']);break;
            case 'cancelled': DB::table('ppb_games')->where('id',1)->update(['status'=>'cancelled']);break;
        }
        self::assertFalse(app(LineOperations::class)->canFillLotteryNumber(PpbGame::find(1)));
        if($allowed){$this->fillNumber()->assertRedirect();self::assertCount(2,$this->payloads);self::assertSame('published',$this->state()->wp_status);}
        else{$this->fillNumber()->assertUnprocessable();self::assertCount(1,$this->payloads);}
    }
    public function test_existing_native_without_number_audit_syncs_even_when_upload_publish_flag_is_off(): void
    {
        $this->businessDatabase();$this->sendManuscript(1,true)->assertOk();$this->production();$this->wp();app(LineManuscriptEffects::class)->run(1,'long');
        // Before this change, payload always used 8888 when the locked game's number was absent.
        DB::table('ppb_schedule_events')->where('event','line.publish_verified')->update(['detail_json'=>'{"assignment_id":1,"post_id":123}']);
        self::assertTrue(app(LineOperations::class)->canFillLotteryNumber(PpbGame::find(1)));
        config(['ppb_line.wp_publish_enabled'=>false]);$this->fillNumber()->assertRedirect();
        self::assertSame('published',$this->state()->wp_status);self::assertSame(123,(int)$this->state()->wp_post_id);Http::assertSentCount(9);
        app(LineOperations::class)->republishAfterNumberChange(PpbGame::find(1));Http::assertSentCount(9);
        config(['ppb_line.wp_publish_enabled'=>true,'ppb_line.mode'=>'test']);app(LineOperations::class)->republishAfterNumberChange(PpbGame::find(1));Http::assertSentCount(9);
    }
    public function test_corrupt_render_snapshot_fails_closed_before_any_wp_post(): void
    {
        $this->businessDatabase();$this->sendManuscript(1,true)->assertOk();$this->production();$this->wp();app(LineManuscriptEffects::class)->run(1,'long');
        DB::table('ppb_schedule_events')->where('event','like','line.render.%')->update(['detail_json'=>'{"part":0,"count":1,"data":"corrupt"}']);
        $this->pending();app(LineManuscriptEffects::class)->run(1,'long');
        self::assertSame('pending',$this->state()->wp_status);
        self::assertNull($this->state()->wp_request_id);
        Http::assertSentCount(3);
    }
    public function test_adm_1433_backend_cannot_edit_long_manuscript_content(): void
    {
        $this->businessDatabase();$this->staff();$before=DB::table('ppb_submissions')->where('assignment_id',1)->sole()->analysis_text;
        $this->get('https://v2.csdatw.xyz/admin/games/1/manuscripts')->assertNotFound();
        $this->postJson('https://v2.csdatw.xyz/admin/manuscripts/assignments/1/save',['revision_token'=>$this->manuscriptToken(1),'mode'=>'save','analysis_text'=>'不允許覆寫'])->assertUnprocessable();
        self::assertSame($before,DB::table('ppb_submissions')->where('assignment_id',1)->value('analysis_text'));
    }

    public function test_number_correction_republishes_approved_verified_long_but_cannot_first_publish_approved(): void
    {
        $this->businessDatabase();$this->sendManuscript(1,true)->assertOk();$this->production();$this->wp();
        DB::table('ppb_submissions')->where('assignment_id',1)->update(['status'=>'approved']);
        app(LineManuscriptEffects::class)->run(1,'long');Http::assertNothingSent();
        DB::table('ppb_submissions')->where('assignment_id',1)->update(['status'=>'submitted']);app(LineManuscriptEffects::class)->run(1,'long');
        DB::table('ppb_submissions')->where('assignment_id',1)->update(['status'=>'approved']);$this->fillNumber()->assertRedirect();
        self::assertCount(2,$this->payloads);self::assertSame(123,$this->payloads[1]['target_post_id']);self::assertSame('published',$this->state()->wp_status);
        self::assertSame('approved',DB::table('ppb_submissions')->where('assignment_id',1)->value('status'));Http::assertSentCount(9);
    }
    public function test_title_protection_cannot_make_an_oversized_snapshot(): void
    {
        $this->businessDatabase();$source="運彩分析解盤》".str_repeat('標',149)."\n".str_repeat('文',59800);
        $adjusted=str_repeat('改',60010);config(['ppb_line.gpt_adjustment_enabled'=>true,'ppb_line.gpt_api_key'=>'synthetic','ppb_line.gpt_adjustment_model'=>'synthetic']);
        // Two lines keep the independent 10% line guard valid.
        $adjusted=substr_replace($adjusted,"\n",strlen(str_repeat('改',30000)),0);
        Http::swap((new Factory)->preventStrayRequests()->fake(['*'=>Http::response(['choices'=>[['message'=>['content'=>$adjusted]]]])]));
        self::assertSame($source,(new \ReflectionMethod(LineManuscriptEffects::class,'renderInput'))->invoke(app(LineManuscriptEffects::class),$source));
    }

    public function test_automatic_number_republish_recomputes_header_when_fixture_arrives_after_first_post(): void
    {
        $this->businessDatabase();
        $this->sendManuscript(1,true)->assertOk();
        $this->production();
        $this->wp();
        config(['ppb_line.long_number_swap_enabled'=>false, 'ppb_schedule.jbot_enabled'=>true, 'ppb_schedule.jbot_token'=>'synthetic']);
        foreach (['fixture_id INT','matchup_mode TEXT','league TEXT','sport TEXT'] as $column) {
            DB::statement('ALTER TABLE ppb_games ADD COLUMN '.$column);
        }
        DB::statement('CREATE TABLE ppb_sport_fixtures (id INT, starts_at DATETIME, league TEXT, away_team TEXT, home_team TEXT)');
        DB::table('ppb_games')->update(['league'=>'美國職籃', 'matchup_mode'=>'manual', 'away_team'=>'金州勇士',
            'home_team'=>'洛杉磯快艇', 'recommended_at'=>'2026-12-23 08:00:00', 'matchup_text'=>'美國職籃 金州勇士@洛杉磯快艇']);
        app(LineManuscriptEffects::class)->run(1, 'long');
        self::assertStringContainsString('賽事時間：12月23日 16:00', $this->payloads[0]['replacements']['{{content}}']);
        DB::table('ppb_sport_fixtures')->insert(['id'=>939, 'league'=>'美國職籃', 'away_team'=>'金州勇士',
            'home_team'=>'洛杉磯快艇', 'starts_at'=>'2026-12-24 03:30:00']);
        Cache::put('ppb:jbot:v1:NBA:2026-12-24', ['status'=>'data','rows'=>[
            ['id'=>367,'away'=>'金州勇士','home'=>'洛杉磯快艇','time'=>'2026-12-24 11:30:00'],
        ]]);
        self::assertTrue(app(\App\Services\Ppb\Schedule\UploadLotteryNumber::class)->fill(1));
        self::assertSame(123, $this->payloads[1]['target_post_id']);
        $content = $this->payloads[1]['replacements']['{{content}}'];
        self::assertStringContainsString('運彩編號367｜', $content);
        self::assertStringContainsString('賽事時間：12月24日 11:30', $content);
        self::assertSame('published', $this->state()->wp_status);
    }

    public function test_number_republish_never_first_publishes_an_unpublished_pending_long(): void
    {
        $this->businessDatabase();$this->sendManuscript(1,true)->assertOk();$this->production();$this->wp();
        DB::table('ppb_games')->where('id',1)->update(['notes'=>'{"lottery_no":"12345"}']);
        app(LineOperations::class)->republishAfterNumberChange(PpbGame::find(1));
        Http::assertNothingSent();self::assertSame('pending',$this->state()->wp_status);self::assertCount(0,$this->payloads);
    }

    public function test_synthetic_header_word_regression_survives_storage_render_and_fake_publication(): void
    {
        $this->businessDatabase();
        $paragraph=str_repeat('先談談湖人這端，前場比賽與上場時間構成人工回歸探針。',8);
        $text="運彩分析解盤》12/31 A @ H By作者\n第一小標\n".str_repeat('第一段內文。',25)."\n第二小標\n".$paragraph."\n第三小標\n".str_repeat('第三段內文。',25)."\n本場推薦：人工推薦";
        $this->sendManuscript(1,true,['text'=>$text])->assertOk();
        self::assertSame($text,DB::table('ppb_submissions')->where('assignment_id',1)->value('analysis_text'));
        $this->production();$this->wp();app(LineManuscriptEffects::class)->run(1,'long');
        self::assertSame('published',$this->state()->wp_status);self::assertCount(1,$this->payloads);
        self::assertStringContainsString(e($paragraph),$this->payloads[0]['replacements']['{{content}}']);
        self::assertStringContainsString('第三段內文',$this->payloads[0]['replacements']['{{content}}']);
        self::assertStringContainsString('本場推薦',$this->payloads[0]['replacements']['{{content}}']);
        $version=app(\App\Services\Ppb\Line\ManuscriptArchive::class)->latest('assignment',1);
        self::assertSame($text,$version->raw_text);
        self::assertStringContainsString(e($paragraph),$version->render_html);
        self::assertStringContainsString(e($paragraph),$version->published_html);
    }

}
