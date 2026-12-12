<?php
namespace Tests\Feature;

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\{Artisan,DB,Http};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ExpertLiveDraftTest extends TestCase
{
    private array $post=[];
    private array $fields=[];
    private bool $deleted=false;
    private int $creates=0;
    private int $puts=0;
    private int $deletes=0;
    private int $postReads=0;
    private string $password;
    private string $user;

    protected function setUp():void
    {
        parent::setUp();
        $this->password=bin2hex(random_bytes(16));$this->user='synthetic-'.bin2hex(random_bytes(4));
        config(['ppb_line.wp_site'=>'https://csdatw.com','ppb_line.wp_user'=>$this->user,'ppb_line.wp_app_password'=>$this->password,
            'ppb_line.enabled'=>false,'ppb_line.wp_publish_enabled'=>false,'ppb_line.wp_expert_publish_enabled'=>false,'ppb_line.mode'=>'test']);
        Http::swap((new Factory)->preventStrayRequests());
    }
    private function fake(string $case='success'):void
    {
        Http::fake(function($r)use($case){
            self::assertSame('https',parse_url($r->url(),PHP_URL_SCHEME));self::assertSame('csdatw.com',parse_url($r->url(),PHP_URL_HOST));
            self::assertFalse(isset($r['author']));
            $path=parse_url($r->url(),PHP_URL_PATH);
            if($path==='/wp-json/wp/v2/expert'&&$r->method()==='POST'){
                ++$this->creates;self::assertSame('draft',$r['status']);self::assertStringStartsWith('ppb-v2-expert-test-',$r['slug']);
                // The remote side may have created the draft even when its response is unusable.
                $this->post=['id'=>9001,'type'=>'expert','slug'=>$r['slug'],'status'=>'draft','title'=>['raw'=>$r['title']],'content'=>['raw'=>$r['content']]];
                if($case==='post_network')throw new \Illuminate\Http\Client\ConnectionException($this->password);
                if($case==='post_wrong_status')return Http::response(['id'=>9001],200);
                if($case==='post_missing_id')return Http::response([],201);
                if($case==='post_string_id')return Http::response(['id'=>'9001'],201);
                if($case==='post_http')return Http::response(['id'=>9001,'private'=>$this->password],503);
                return Http::response(['id'=>9001],201);
            }
            if($path==='/wp-json/acf/v3/expert/9001'){
                if($r->method()==='POST'){
                    if($case==='acf_http')return Http::response(['password'=>$this->password],500);
                    self::assertSame(['fields'],array_keys($r->data()));$this->fields=$r['fields'];return Http::response([],200);
                }
                $fields=$this->fields;
                if($case==='acf_mismatch')$fields['聯盟']='WRONG';
                if($case==='acf_missing')unset($fields['賽事編號']);
                // Common ACF encodings must compare correctly without dropping required fields.
                $fields['有長文']=false;$fields['分析師1照片']=null;
                if($case==='acf_shape')return Http::response(['unrecognized'=>$fields]);
                return Http::response([$case==='fields_wrapper'?'fields':'acf'=>$fields]);
            }
            if($path==='/wp-json/wp/v2/expert/9001'){
                if($r->method()==='GET'){
                    if($this->deleted)return Http::response([], $case==='deleted_read_forbidden'?403:404);
                    ++$this->postReads;$post=$this->post;
                    if($case==='ownership')$post['slug']='unrelated-existing-article';
                    if($case==='tamper_cleanup'&&$this->postReads>=4)$post['status']='publish';
                    return Http::response($post);
                }
                if($r->method()==='PUT'){
                    ++$this->puts;self::assertSame('draft',$r['status']);
                    if($case==='put_http')return Http::response(['password'=>$this->password],503);
                    if($case!=='update_mismatch'){
                        $this->post['title']['raw']=$r['title'];$this->post['content']['raw']=$r['content'];
                    }
                    return Http::response(['id'=>9001]);
                }
                if($r->method()==='DELETE'){
                    ++$this->deletes;self::assertStringContainsString('force=true',$r->url());
                    if($case==='delete_http')return Http::response(['password'=>$this->password],500);
                    $this->deleted=$case!=='delete_still_exists';
                    return Http::response(['deleted'=>$case!=='delete_false']);
                }
            }
            self::fail('Unexpected outbound endpoint/method');
        });
    }
    public function test_without_confirm_is_zero_http_and_zero_database_even_with_credentials():void
    {
        $this->fake();$queries=[];DB::listen(function($q)use(&$queries){$queries[]=$q->sql;});
        self::assertSame(0,Artisan::call('ppb:expert-live-draft-test'));
        self::assertStringContainsString('DRY-RUN',Artisan::output());Http::assertNothingSent();self::assertSame([],$queries);
    }
    public static function successModes():array {return [['success'],['fields_wrapper']];}
    #[DataProvider('successModes')]
    public function test_confirm_roundtrip_is_synthetic_draft_only_and_no_game_or_gpt_or_flag_changes(string $case):void
    {
        $this->fake($case);$before=hash('sha256',serialize(config('ppb_line')));$queries=[];DB::listen(function($q)use(&$queries){$queries[]=$q->sql;});
        self::assertSame(0,Artisan::call('ppb:expert-live-draft-test',['--confirm'=>true]));
        self::assertStringContainsString('RESULT PASS EXPERT_DRAFT_POST_ACF_PUT_DELETE',Artisan::output());
        self::assertSame([1,1,1],[$this->creates,$this->puts,$this->deletes]);self::assertTrue($this->deleted);
        self::assertSame('TEST HOME',$this->fields['賽事主隊']);self::assertSame(42,count($this->fields));
        self::assertSame($before,hash('sha256',serialize(config('ppb_line'))));self::assertSame([],$queries);$this->safeOutput();
        Http::assertSent(fn($r)=>$r->method()==='GET'&&str_ends_with($r->url(),'expert/9001?context=edit'));
    }
    public static function failures():array
    {
        return [['acf_http',1],['acf_mismatch',1],['acf_missing',1],['acf_shape',1],['put_http',1],['update_mismatch',1],
            ['delete_http',1],['delete_false',1],['delete_still_exists',1],['deleted_read_forbidden',1],['tamper_cleanup',0],['ownership',0],['post_http',0],['post_network',0],['post_wrong_status',0],['post_missing_id',0],['post_string_id',0]];
    }
    #[DataProvider('failures')]
    public function test_failures_never_pass_or_publish_or_leak_credentials_and_cleanup_only_owned_drafts(string $case,int $deletes):void
    {
        $this->fake($case);
        self::assertSame(1,Artisan::call('ppb:expert-live-draft-test',['--confirm'=>true]));
        self::assertStringNotContainsString('RESULT PASS',Artisan::output());self::assertSame(1,$this->creates);self::assertSame($deletes,$this->deletes);$this->safeOutput();
        if(in_array($case,['post_http','post_network','ownership'],true))self::assertSame(0,$this->puts);
        if(str_starts_with($case,'post_'))Http::assertNotSent(fn($r)=>$r->method()==='GET'||str_contains($r->url(),'/acf/v3/'));
        if($case==='ownership')Http::assertNotSent(fn($r)=>str_contains($r->url(),'/acf/v3/'));
    }
    public function test_invalid_destination_or_missing_credentials_never_make_a_request():void
    {
        foreach(['wp_site'=>'https://other.invalid','wp_user'=>'','wp_app_password'=>''] as $key=>$value){
            $original=config('ppb_line.'.$key);config(['ppb_line.'.$key=>$value]);
            self::assertSame(1,Artisan::call('ppb:expert-live-draft-test',['--confirm'=>true]));Http::assertNothingSent();
            config(['ppb_line.'.$key=>$original]);
        }
    }
    private function safeOutput():void
    {
        self::assertStringNotContainsString($this->password,Artisan::output());self::assertStringNotContainsString($this->user,Artisan::output());
        self::assertStringNotContainsString(base64_encode($this->user.':'.$this->password),Artisan::output());
    }
}
