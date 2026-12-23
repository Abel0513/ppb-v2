<?php
namespace Tests\Feature;
use App\Services\Ppb\Line\{StandalonePosts,ManuscriptArchive};
use Illuminate\Support\Facades\{DB,Http};
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Str;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;
class StandalonePostTest extends TestCase
{
    use LineBusinessFixture;
    private function submitPost(array $extra=[]){return $this->postJson('https://v2.csdatw.xyz/liff/longtext/standalone',$extra+['category'=>376,'mode'=>'text','request_id'=>(string)Str::uuid(),'text'=>"\r\n運彩分析解盤》獨立文章\r\n賽事時間：12/31 23:00\r\n原稿內容。\r\n"]);}
    private function production():void{config(['ppb_line.mode'=>'production','ppb_line.provider_id'=>'200','ppb_line.channel_id'=>'201','ppb_line.production_analyst_ids'=>[7],'ppb_line.wp_publish_enabled'=>true,'ppb_line.wp_site'=>'https://csdatw.com','ppb_line.wp_user'=>'synthetic','ppb_line.wp_app_password'=>'synthetic']);}
    public function test_standalone_has_no_game_side_effects_and_preserves_metadata_and_original():void
    {
        $this->businessDatabase();$snapshot=$this->businessSnapshot();$assignments=DB::table('ppb_assignments')->count();$request=(string)Str::uuid();
        $first=$this->submitPost(['request_id'=>$request])->assertOk()->json('id');$this->submitPost(['request_id'=>$request])->assertOk()->assertJsonPath('id',$first);
        self::assertSame($snapshot,$this->businessSnapshot());self::assertSame($assignments,DB::table('ppb_assignments')->count());self::assertSame(1,DB::table('ppb_standalone_posts')->count());
        $row=DB::table('ppb_standalone_posts')->sole();self::assertSame(27624,$row->template_id);self::assertSame('submitted',$row->status);
        $v=app(ManuscriptArchive::class)->latest('standalone',$first);self::assertStringStartsWith("\r\n",$v->raw_text);self::assertStringNotContainsString('賽事時間：12/31 23:00',$v->render_html);self::assertStringNotContainsString('ppb-long-start',$v->render_html);self::assertNull($v->adjusted_text);Http::assertNothingSent();
        $this->submitPost(['request_id'=>$request,'text'=>'不同的稿件'])->assertStatus(409);self::assertSame(1,DB::table('ppb_manuscript_versions')->count());
        $this->submitPost(['category'=>117])->assertOk();self::assertSame(20855,DB::table('ppb_standalone_posts')->orderByDesc('id')->value('template_id'));
    }
    public function test_picker_maps_legacy_ids_and_configuration_controls_permission():void
    {
        $this->businessDatabase();DB::statement('CREATE TABLE ppb_legacy_analyst_links (legacy_analyst_id INT,analyst_id INT)');DB::table('ppb_legacy_analyst_links')->insert(['legacy_analyst_id'=>3,'analyst_id'=>7]);DB::table('ppb_analysts')->where('id',8)->update(['author_id'=>18]);
        config(['ppb_line.standalone_author_picker_analyst_ids'=>[7]]);$this->submitPost(['author_analyst_id'=>8])->assertStatus(422);
        config(['ppb_line.standalone_author_picker_analyst_ids'=>[3]]);$this->get('https://v2.csdatw.xyz/liff/longtext?mode=standalone')->assertOk()->assertSee('指定作者')->assertDontSee('name="pick_id"',false);
        $this->submitPost(['author_analyst_id'=>8])->assertOk();self::assertSame(8,DB::table('ppb_standalone_posts')->sole()->author_analyst_id);
        config(['ppb_line.standalone_author_picker_analyst_ids'=>[5]]);$this->submitPost(['author_analyst_id'=>8])->assertStatus(422);Http::assertNothingSent();
    }
    public function test_published_payload_and_update_target_are_verified_and_archived():void
    {
        $this->businessDatabase();$id=$this->submitPost()->assertOk()->json('id');$this->production();$payloads=[];
        Http::swap((new Factory)->preventStrayRequests()->fake(function($r)use(&$payloads){if($r->method()==='POST'){$payloads[]=$r->data();return Http::response(['post_id'=>123]);}return Http::response(['id'=>123,'status'=>'publish','author'=>17,'content'=>['raw'=>'','rendered'=>$payloads[0]['replacements']['{{content}}']],'link'=>'https://csdatw.com/123']);}));
        $s=app(StandalonePosts::class);$s->publish($id);$s->publish($id);self::assertCount(1,$payloads);$p=$payloads[0];self::assertSame(27624,$p['template_id']);self::assertSame([376],$p['categories']);self::assertSame([145,151,119],$p['tags']);self::assertSame(17,$p['post_author']);self::assertSame('1231_L230000',$p['slug']);self::assertStringNotContainsString('賽事時間',$p['replacements']['{{content}}']);self::assertSame('published',DB::table('ppb_standalone_posts')->sole()->status);
        $v=app(ManuscriptArchive::class)->latest('standalone',$id);self::assertSame(123,$v->published_wp_id);
        DB::table('ppb_standalone_posts')->where('id',$id)->update(['status'=>'submitted']);$s->publish($id);self::assertSame(123,$payloads[1]['target_post_id']);self::assertArrayNotHasKey('slug',$payloads[1]);Http::assertSentCount(4);
    }
    public static function invalidReadbacks(): array
    {
        return [['gateway'], ['missing'], ['blank'], ['old'], ['template'], ['lost']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidReadbacks')]
    public function test_unverified_create_reconciles_by_candidate_or_slug_without_another_post(string $case): void
    {
        $this->businessDatabase();
        $id = $this->submitPost()->assertOk()->json('id');
        $this->production();
        $remote = null;
        $requests = [];
        $fixed = false;
        Http::swap((new Factory)->preventStrayRequests()->fake(function ($r) use (&$remote,&$requests,&$fixed,$case) {
            $requests[] = $r->method();
            if ($r->method() === 'POST') {
                $remote = ['id'=>321,'author'=>17,'status'=>'publish','slug'=>strtolower($r['slug']).'-2','link'=>'https://csdatw.com/321',
                    'date_gmt'=>now('UTC')->format('Y-m-d\TH:i:s'), 'title'=>['raw'=>$r['post_title']],
                    'content'=>['raw'=>$r['replacements']['{{content}}']]];
                if ($case === 'lost') throw new \Illuminate\Http\Client\ConnectionException('中斷');
                return Http::response(['post_id'=>321]);
            }
            if ($case === 'lost') {
                if ((int)$r['author'] !== 17) return Http::response([],400);
                return Http::response($fixed ? [$remote] : [$remote,array_replace($remote,['id'=>322,'slug'=>'1231_l230000-3'])]);
            }
            if (!str_contains($r->url(), '/posts/321?')) return Http::response([],400);
            if ($fixed) {
                if ($case === 'gateway') {
                    $html = $remote['content']['raw'];
                    $remote['content'] = ['raw'=>'','rendered'=>'<div>'.$html.'</div>'];
                    $remote['meta'] = ['_elementor_data'=>json_encode([['settings'=>['editor'=>$html]]])];
                }
                return Http::response($remote);
            }
            if ($case === 'gateway') return Http::response([],502);
            return Http::response(array_replace($remote,['content'=>match ($case) {
                'missing'=>[], 'blank'=>['raw'=>' ','rendered'=>''], 'old'=>['raw'=>'<p>舊版</p>'],
                'template'=>['raw'=>'{{content}}','rendered'=>$remote['content']['raw']],
            }]));
        }));
        $service = app(StandalonePosts::class);
        $service->publish($id);
        $service->publish($id);
        $this->artisan('ppb:reconcile-standalone', ['id'=>$id])->assertFailed();
        $this->assertDatabaseHas('ppb_standalone_posts',['id'=>$id,'status'=>'uncertain','wp_post_id'=>null]);
        self::assertNull(app(ManuscriptArchive::class)->latest('standalone',$id)->published_wp_id);
        $fixed = true;
        $this->artisan('ppb:reconcile-standalone', ['id'=>$id])->assertSuccessful();
        $this->assertDatabaseHas('ppb_standalone_posts',['id'=>$id,'status'=>'published','wp_post_id'=>321,'wp_url'=>$remote['link']]);
        self::assertSame(321, app(ManuscriptArchive::class)->latest('standalone',$id)->published_wp_id);
        self::assertSame(1, count(array_keys($requests,'POST')));
    }

    public function test_same_second_submissions_share_slug_but_keep_distinct_request_ids(): void
    {
        $this->businessDatabase();
        $ids = [$this->submitPost()->json('id'), $this->submitPost()->json('id')];
        $this->production();
        $slugs = [];
        Http::swap((new Factory)->preventStrayRequests()->fake(function ($r) use (&$slugs) {
            $slugs[] = $r['slug'];
            return Http::response([],502);
        }));
        foreach ($ids as $id) app(StandalonePosts::class)->publish($id);
        self::assertSame(['1231_L230000','1231_L230000'],$slugs);
        self::assertCount(2, DB::table('ppb_standalone_posts')->pluck('wp_request_id')->unique());
    }

    public function test_wrong_wp_author_is_uncertain_and_never_retried():void
    {
        $this->businessDatabase();$id=$this->submitPost()->assertOk()->json('id');$this->production();Http::swap((new Factory)->preventStrayRequests()->fake(fn($r)=>Http::response($r->method()==='POST'?['post_id'=>123]:['id'=>123,'status'=>'publish','author'=>999])));
        $s=app(StandalonePosts::class);$s->publish($id);$s->publish($id);self::assertSame('uncertain',DB::table('ppb_standalone_posts')->sole()->status);Http::assertSentCount(2);
    }
    public function test_master_switch_and_test_realm_block_every_standalone_request():void
    {
        $this->businessDatabase();$id=$this->submitPost()->assertOk()->json('id');config(['ppb_line.wp_publish_enabled'=>true]);app(StandalonePosts::class)->publish($id);$this->production();config(['ppb_line.wp_publish_enabled'=>false]);app(StandalonePosts::class)->publish($id);Http::assertNothingSent();
    }

    private function authorPickerDatabase():void
    {
        $this->businessDatabase();
        DB::statement('CREATE TABLE ppb_legacy_analyst_links (legacy_analyst_id INT,analyst_id INT)');
        DB::table('ppb_legacy_analyst_links')->insert(['legacy_analyst_id'=>3,'analyst_id'=>7]);
        config(['ppb_line.standalone_author_picker_analyst_ids'=>[3,5,35,49]]);
        DB::table('ppb_analysts')->where('id',8)->update(['author_id'=>18,'user_type'=>1]);
        // Insert out of order: display order must be by id, never name or insertion order.
        DB::table('ppb_analysts')->insert([
            ['id'=>30,'name'=>'Type other','status'=>'active','user_type'=>2,'author_id'=>30],
            ['id'=>20,'name'=>'Type zero','status'=>'active','user_type'=>0,'author_id'=>20],
            ['id'=>19,'name'=>'Inactive','status'=>'inactive','user_type'=>0,'author_id'=>19],
            ['id'=>18,'name'=>'No WP author','status'=>'active','user_type'=>1,'author_id'=>0],
        ]);
    }
    public function test_ulf_219_author_picker_only_lists_active_wp_authors_of_type_zero_or_one_in_id_order():void
    {
        $this->authorPickerDatabase();
        $page=$this->get('https://v2.csdatw.xyz/liff/longtext?mode=standalone')->assertOk();
        preg_match('~<select[^>]+id="standalone-author"[^>]*>(.*?)</select>~s',$page->getContent(),$matches);
        self::assertArrayHasKey(1,$matches);preg_match_all('~<option value="([^"]*)">([^<]*)</option>~',$matches[1],$options);
        self::assertSame(['','7','8','20'],$options[1]);self::assertSame('— 請選擇作者 —',$options[2][0]);
        foreach([8,20] as $id)$this->submitPost(['author_analyst_id'=>$id])->assertOk();
        self::assertSame([8,20],DB::table('ppb_standalone_posts')->orderBy('id')->pluck('author_analyst_id')->all());Http::assertNothingSent();
    }
    public static function unavailableAuthorTypes():array{return [[2],[3],[-1],[null]];}
    #[\PHPUnit\Framework\Attributes\DataProvider('unavailableAuthorTypes')]
    public function test_selected_author_outside_ulf_types_is_hidden_and_rejected_before_any_store_or_http(?int $type):void
    {
        $this->authorPickerDatabase();DB::table('ppb_analysts')->where('id',30)->update(['user_type'=>$type]);
        $this->get('https://v2.csdatw.xyz/liff/longtext?mode=standalone')->assertOk()->assertDontSee('value="30"',false);
        $this->submitPost(['author_analyst_id'=>30])->assertUnprocessable()->assertJsonPath('message','LINE_AUTHOR_UNAVAILABLE');
        self::assertSame(0,DB::table('ppb_standalone_posts')->count());self::assertSame(0,DB::table('ppb_manuscript_versions')->count());Http::assertNothingSent();
    }
    public function test_non_picker_analyst_has_no_author_field_and_forged_selection_is_denied():void
    {
        $this->authorPickerDatabase();DB::table('ppb_legacy_analyst_links')->delete();
        $this->get('https://v2.csdatw.xyz/liff/longtext?mode=standalone')->assertOk()->assertDontSee('name="author_analyst_id"',false);
        $this->submitPost(['author_analyst_id'=>8])->assertUnprocessable()->assertJsonPath('message','LINE_AUTHOR_PICKER_DENIED');
        self::assertSame(0,DB::table('ppb_standalone_posts')->count());Http::assertNothingSent();
    }
    public static function articleLinks():array
    {
        return [['https://csdatw.com/123','https://csdatw.com/123'],['',''],['https://other.invalid/123',''],['http://csdatw.com/123',''],['https://csdatw.com.evil.invalid/123','']];
    }
    #[\PHPUnit\Framework\Attributes\DataProvider('articleLinks')]
    public function test_response_returns_only_the_saved_verified_article_link_without_another_wp_call(string $link,string $expected):void
    {
        $this->businessDatabase();$request=(string)Str::uuid();$id=$this->submitPost(['request_id'=>$request])->assertOk()->assertJsonPath('view','')->json('id');
        $this->production();Http::swap((new Factory)->preventStrayRequests()->fake(fn($r)=>Http::response($r->method()==='POST'?['post_id'=>123]:['id'=>123,'status'=>'publish','author'=>17,'content'=>['raw'=>'','rendered'=>app(ManuscriptArchive::class)->latest('standalone',$id)->render_html],'link'=>$link])));
        app(StandalonePosts::class)->publish($id);
        config(['ppb_line.mode'=>'test','ppb_line.provider_id'=>'100','ppb_line.channel_id'=>'101']);$this->withSession(['ppb_line_identity'=>$this->lineIdentity()]);
        $this->submitPost(['request_id'=>$request])->assertOk()->assertJsonPath('id',$id)->assertJsonPath('status','published')->assertJsonPath('view',$expected);
        Http::assertSentCount(2);self::assertSame(1,DB::table('ppb_standalone_posts')->count());
    }
    public function test_unpublished_or_uncertain_standalone_never_exposes_a_link_and_server_limits_remain():void
    {
        $this->businessDatabase();$request=(string)Str::uuid();$id=$this->submitPost(['request_id'=>$request])->assertOk()->assertJsonPath('view','')->json('id');
        DB::table('ppb_standalone_posts')->where('id',$id)->update(['status'=>'uncertain','wp_site'=>'https://csdatw.com','wp_post_id'=>123,'wp_url'=>'https://csdatw.com/123']);
        $this->submitPost(['request_id'=>$request])->assertOk()->assertJsonPath('view','');
        $this->submitPost(['text'=>str_repeat('文',60001)])->assertUnprocessable()->assertJsonValidationErrors('text');
        $this->postJson('https://v2.csdatw.xyz/liff/upload/autosave',['pick_id'=>3,'recommend_pick'=>str_repeat('推',3001),'short_analysis'=>'短文'])->assertUnprocessable()->assertJsonValidationErrors('recommend_pick');
        $this->postJson('https://v2.csdatw.xyz/liff/upload/autosave',['pick_id'=>3,'recommend_pick'=>'推薦','short_analysis'=>str_repeat('文',60001)])->assertUnprocessable()->assertJsonValidationErrors('short_analysis');
        Http::assertNothingSent();
    }

}
