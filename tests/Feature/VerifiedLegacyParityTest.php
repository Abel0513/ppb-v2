<?php
namespace Tests\Feature;
use App\Models\{PpbAssignment,PpbGame};
use App\Services\Ppb\Line\{LineManuscriptEffects,LegacyGptPrompts,LongTextFormatter,StandalonePosts};
use Illuminate\Support\Facades\{DB,Http};
use Illuminate\Http\Client\Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

class VerifiedLegacyParityTest extends TestCase
{
    use LineBusinessFixture;
    private function production():void
    {
        config(['ppb_line.mode'=>'production','ppb_line.provider_id'=>'200','ppb_line.channel_id'=>'201','ppb_line.gpt_api_key'=>'synthetic',
            'ppb_line.gpt_scoring_enabled'=>true,'ppb_line.gpt_adjustment_model'=>'gpt-5.4','ppb_line.gpt_adjustment_enabled'=>true]);
    }
    public static function scoring(): array
    {
        return [[false,['tone'=>5],20,10,'gpt-4o'],[true,['typo'=>10],20,10,'gpt-5.4'],[false,['typo'=>0,'tone'=>0],0,0,'gpt-4o'],[true,[],20,10,'gpt-5.4']];
    }
    #[DataProvider('scoring')]
    public function test_llf_964_and_wpf_1412_scoring_prompt_models_defaults_and_nonblocking_low_scores(bool $dm,array $scores,int $typo,int $tone,string $model):void
    {
        $this->businessDatabase();$this->sendManuscript(3)->assertOk();$this->production();$timeouts=[];
        Http::swap((new Factory)->preventStrayRequests()->fake(function($r,$options)use($scores,&$timeouts){$timeouts[]=$options['timeout'];return Http::response(['choices'=>[['message'=>['content'=>"```json\n".json_encode($scores)."\n```"]]]]);}));
        app(LineManuscriptEffects::class)->run(3,'short',$dm);$row=DB::table('ppb_line_manuscript_states')->where('assignment_id',3)->sole();
        self::assertSame($typo,$row->score_typos);self::assertSame($tone,$row->score_tone);self::assertSame('submitted',DB::table('ppb_submissions')->where('assignment_id',3)->value('status'));
        $record = app(\App\Services\Ppb\Evaluation\LocalEvaluationData::class)->records()->first();
        self::assertSame(180.0 + $typo + $tone, (new \App\Services\Ppb\Evaluation\LegacyScheduleCalculator)->monthlyRecordTotal($record));
        $expected=include base_path('tests/Fixtures/legacy/scoring-prompt.php');
        Http::assertSent(fn($r)=>$r['model']===$model&&$r['temperature']===0&&$r['messages']===[['role'=>'user','content'=>$expected."\n本人短文"]]);
        self::assertSame([20],$timeouts);Http::assertSentCount(1);
    }
    public static function adjustmentResponses():array{return [[200,'短','短'],[201,'短',null],[500,'短',null],[200,null,null]];}
    #[DataProvider('adjustmentResponses')]
    public function test_wpf_1098_adjustment_json_is_exact_and_timeout_120_without_ratio_guard(int $status,?string $answer,?string $expected):void
    {
        $this->businessDatabase();$this->production();$text='原稿'.str_repeat('分析',100);$timeouts=[];
        Http::swap((new Factory)->preventStrayRequests()->fake(function($r,$options)use($status,$answer,&$timeouts){$timeouts[]=$options['timeout'];return Http::response(['choices'=>[['message'=>['content'=>$answer]]]],$status);}));
        self::assertSame($expected??$text,app(LineManuscriptEffects::class)->adjust($text));$userPrompt=include base_path('tests/Fixtures/legacy/adjustment-prompt.php');
        Http::assertSent(fn($r)=>$r['model']==='gpt-5.4'&&$r['messages'][0]['content']==='你是一位專業的運動彩券分析文編輯。請嚴格依照用戶提供的規則處理文章。只輸出處理後的文章內容，不加任何說明、備註或前言。'&&$r['messages'][1]['content']===json_encode($userPrompt,JSON_UNESCAPED_UNICODE));
        self::assertSame([120],$timeouts);
    }
    public function test_llf_upload_has_24_hour_ceiling_while_message_foreign_offers_remain_unbounded():void
    {
        $this->businessDatabase();DB::table('ppb_games')->where('id',1)->update(['recommended_at'=>now('UTC')->addHours(30)]);
        $p=app(\App\Services\Ppb\Line\AnalystPortal::class);self::assertNotContains(3,array_column($p->picks(7,'2026-12','upload'),'pick_id'));self::assertNotContains(3,array_column($p->messagePicks(7,'short'),'id'));
        DB::table('ppb_assignments')->where('id',3)->update(['current_analyst_id'=>8,'original_analyst_id'=>8]);DB::table('ppb_submissions')->where('assignment_id',3)->update(['submitted_analyst_id'=>8]);
        DB::table('ppb_line_manuscript_states')->insert(['assignment_id'=>3,'open_substitute'=>true]);
        self::assertNotContains(3,array_column($p->picks(7,'2026-12','upload'),'pick_id'));self::assertContains(3,array_column($p->messagePicks(7,'short'),'id'));
        DB::table('ppb_games')->where('id',1)->update(['recommended_at'=>now('UTC')->addHour()]);
        self::assertContains(3,array_column($p->picks(7,'2026-12','upload'),'pick_id'));Http::assertNothingSent();
    }
    public function test_standalone_category_select_has_only_owner_confirmed_options_and_empty_is_rejected():void
    {
        $this->businessDatabase();$html=$this->get('https://v2.csdatw.xyz/liff/longtext?mode=standalone')->assertOk()->getContent();
        $dom=new \DOMDocument;@$dom->loadHTML('<?xml encoding="UTF-8">'.$html);$xpath=new \DOMXPath($dom);$options=$xpath->query('//select[@id="standalone-category"]/option');
        self::assertCount(3,$options);self::assertSame(['','117','376'],array_map(fn($o)=>$o->getAttribute('value'),iterator_to_array($options)));
        self::assertStringContainsString('文章分類',$html);$before=DB::table('ppb_standalone_posts')->count();
        $this->postJson('https://v2.csdatw.xyz/liff/longtext/standalone',['category'=>'','request_id'=>(string)\Illuminate\Support\Str::uuid(),'text'=>'原稿'])->assertUnprocessable()->assertJsonPath('errors.category.0','請選擇文章分類');self::assertSame($before,DB::table('ppb_standalone_posts')->count());
    }
    public function test_llf_348_standalone_slug_is_taipei_date_and_time():void
    {
        $this->businessDatabase();$this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-11 01:05:09','Asia/Taipei'));$this->withSession(['ppb_line_identity'=>$this->lineIdentity()]);
        $id=$this->postJson('https://v2.csdatw.xyz/liff/longtext/standalone',['category'=>117,'mode'=>'text','request_id'=>(string)\Illuminate\Support\Str::uuid(),'text'=>'原稿'])->assertOk()->json('id');
        $this->production();config(['ppb_line.wp_publish_enabled'=>true,'ppb_line.wp_site'=>'https://csdatw.com','ppb_line.wp_user'=>'synthetic','ppb_line.wp_app_password'=>'synthetic']);
        Http::swap((new Factory)->preventStrayRequests()->fake(fn($r)=>Http::response($r->method()==='POST'?['post_id'=>123]:['id'=>123,'status'=>'publish','author'=>17,'content'=>[]])));
        app(StandalonePosts::class)->publish($id);
        $post = DB::table('ppb_standalone_posts')->where('id', $id)->sole();
        self::assertSame('uncertain', $post->status);
        self::assertTrue(\Illuminate\Support\Str::isUuid($post->wp_request_id));
        Http::assertSent(fn ($r) => $r->method() === 'POST' && $r['slug'] === '1211_L010509');
    }
    public function test_wpf_924_today_long_serials_and_update_omits_slug():void
    {
        $this->businessDatabase();$this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-11 13:05:09','Asia/Taipei'));$this->withSession(['ppb_line_identity'=>$this->lineIdentity()]);
        DB::table('ppb_games')->where('id',1)->update(['recommended_at'=>now('UTC')]);
        $job=['game'=>PpbGame::find(1),'a'=>PpbAssignment::find(1),'analyst'=>\App\Models\PpbAnalyst::find(7),'s'=>(object)['analysis_text'=>'原文'],'state'=>(object)['wp_post_id'=>null]];
        $method=new \ReflectionMethod(LineManuscriptEffects::class,'payload');$effects=app(LineManuscriptEffects::class);
        $slug = new \ReflectionMethod(LineManuscriptEffects::class, 'newSlug');
        DB::table('ppb_submissions')->where('kind','long')->update(['recommend_pick'=>null]);
        self::assertSame('1211_L01', $slug->invoke($effects));
        // One native, one archived with a V2 copy, and one archive without a submission.
        DB::table('ppb_submissions')->where('id',1)->update(['recommend_pick'=>'https://csdatw.com/1211_l01/']);
        DB::table('ppb_submissions')->where('id',2)->update(['recommend_pick'=>'https://csdatw.com/1211_l02/', 'legacy_source_pick_id'=>71]);
        foreach ([71=>'2026-12-11 00:00:00',72=>'2026-12-11 23:59:59',73=>'2026-12-12 00:00:00',74=>'2026-12-10 23:59:59'] as $id=>$time) {
            DB::table('ppb_legacy_pick_contents')->insert(['source_pick_id'=>$id,'game_id'=>1,'kind'=>'long',
                'legacy_recommended_time'=>$time,'recommend_pick'=>'https://csdatw.com/legacy/']);
        }
        self::assertSame('1211_L04', $slug->invoke($effects));
        DB::table('ppb_submissions')->where('id',2)->update(['recommend_pick'=>'']);
        self::assertSame('1211_L04', $slug->invoke($effects));
        DB::table('ppb_games')->update(['recommended_at'=>'2026-12-11 16:00:00']);
        self::assertSame('1211_L03', $slug->invoke($effects));
        DB::table('ppb_games')->update(['recommended_at'=>'2026-12-10 16:00:00']);
        $job['slug']=$slug->invoke($effects);
        self::assertSame('1211_L04', $job['slug']);
        self::assertSame($job['slug'],$method->invoke($effects,$job)['slug']);
        $job['state']->wp_post_id=123;$payload=$method->invoke($effects,$job);self::assertArrayNotHasKey('slug',$payload);self::assertSame(123,$payload['target_post_id']);Http::assertNothingSent();
    }
    public function test_llf_330_standalone_correction_runs_once_and_reuses_its_immutable_render():void
    {
        $this->businessDatabase();$this->production();$render='';$calls=0;
        Http::swap((new Factory)->preventStrayRequests()->fake(function($r)use(&$calls,&$render){
            if(str_contains($r->url(),'api.openai.com')){$calls++;return Http::response(['choices'=>[['message'=>['content'=>'校正後短文']]]]);}
            if($r->method()==='POST'){$render=$r['replacements']['{{content}}'];return Http::response(['post_id'=>123]);}
            return Http::response(['id'=>123,'status'=>'publish','author'=>17,'content'=>['raw'=>$render]]);
        }));
        $service=app(StandalonePosts::class);$raw=str_repeat('原始分析。',60);$data=['category'=>117,'request_id'=>(string)\Illuminate\Support\Str::uuid()];
        $post=$service->submit(7,$data,$raw,$raw);$same=$service->submit(7,$data,$raw,$raw);self::assertSame($post->id,$same->id);self::assertSame(1,$calls);
        config(['ppb_line.wp_publish_enabled'=>true,'ppb_line.wp_site'=>'https://csdatw.com','ppb_line.wp_user'=>'synthetic','ppb_line.wp_app_password'=>'synthetic']);
        $service->publish($post->id);$service->publish($post->id);self::assertSame(1,$calls);self::assertStringContainsString('校正後短文',$render);
        $version=app(\App\Services\Ppb\Line\ManuscriptArchive::class)->latest('standalone',$post->id);self::assertSame($raw,$version->raw_text);self::assertSame('校正後短文',$version->adjusted_text);self::assertSame($render,$version->render_html);Http::assertSentCount(3);
    }
    public function test_wpf_900_header_is_exact_legacy_html_and_uses_matchup_split_without_fixture():void
    {
        $this->businessDatabase();DB::table('ppb_games')->where('id',1)->update(['matchup_text'=>'聯盟 真客隊 @ 真主隊','away_team'=>'不同儲存值','home_team'=>'不同儲存值']);
        $job=['slug'=>'reserved-uuid','game'=>PpbGame::find(1),'a'=>PpbAssignment::find(1),'analyst'=>\App\Models\PpbAnalyst::find(7),'s'=>(object)['analysis_text'=>'原文'],'state'=>(object)['wp_post_id'=>null]];
        $payload=(new \ReflectionMethod(LineManuscriptEffects::class,'payload'))->invoke(app(LineManuscriptEffects::class),$job);
        $style="font-size:16px; font-weight:600; color:#800000; line-height:16px; font-family:'Noto Sans TC', sans-serif; margin-bottom:10px;";
        $expected='<div style="'.$style.'">運彩編號8888｜&thinsp;真客隊&thinsp;@&thinsp;真主隊</div>'
            .'<div style="'.$style.'">賽事時間：1月1日 00:00</div>'.'<div style="'.$style.'">文／Synthetic 7</div>';
        self::assertStringStartsWith($expected,$payload['replacements']['{{content}}']);Http::assertNothingSent();
    }

    public function test_invalid_scoring_json_uses_both_legacy_defaults_without_blocking_submission():void
    {
        $this->businessDatabase();$this->sendManuscript(3)->assertOk();$this->production();Http::swap((new Factory)->preventStrayRequests()->fake(fn()=>Http::response(['choices'=>[['message'=>['content'=>'not JSON']]]])));
        app(LineManuscriptEffects::class)->run(3,'short');$row=DB::table('ppb_line_manuscript_states')->where('assignment_id',3)->sole();
        self::assertSame(20,$row->score_typos);self::assertSame(10,$row->score_tone);self::assertSame('submitted',DB::table('ppb_submissions')->where('assignment_id',3)->value('status'));Http::assertSentCount(1);
    }

    public static function titlePaths():array{return [[false],[true]];}
    #[DataProvider('titlePaths')]
    public function test_wpf_907_first_line_date_matchup_by_becomes_wp_title_without_prefix(bool $standalone):void
    {
        $this->businessDatabase();$title='NBA 12/11 湖人 @ 勇士 By一萬哥';$text=$title."\n本文內容。";
        if($standalone){
            $id=$this->postJson('https://v2.csdatw.xyz/liff/longtext/standalone',['category'=>117,'mode'=>'text','request_id'=>(string)\Illuminate\Support\Str::uuid(),'text'=>$text])->assertOk()->json('id');
        }else $this->sendManuscript(1,true,['text'=>$text])->assertOk();
        $this->production();config(['ppb_line.wp_publish_enabled'=>true,'ppb_line.gpt_adjustment_enabled'=>false,'ppb_line.wp_site'=>'https://csdatw.com','ppb_line.wp_user'=>'synthetic','ppb_line.wp_app_password'=>'synthetic']);$sent=[];
        Http::swap((new Factory)->preventStrayRequests()->fake(function($r)use(&$sent){if($r->method()==='POST'){$sent[]=$r->data();return Http::response(['post_id'=>123]);}return Http::response(['id'=>123,'status'=>'publish','author'=>17,'content'=>['raw'=>$sent[0]['replacements']['{{content}}']]]);}));
        if($standalone)app(StandalonePosts::class)->publish($id);else app(LineManuscriptEffects::class)->run(1,'long');
        self::assertCount(1,$sent);self::assertSame($title,$sent[0]['post_title']);self::assertStringNotContainsString($title,$sent[0]['replacements']['{{content}}']);
        $oracle=(new \Tests\Support\LegacyLongTextOracle)->format($text,'作者','賽事','時間');self::assertSame($title,$oracle['title']);
        self::assertSame($oracle,(new LongTextFormatter)->format($text,'作者','賽事','時間'));Http::assertSentCount(2);
    }

}
