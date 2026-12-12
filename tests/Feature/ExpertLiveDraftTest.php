<?php
namespace Tests\Feature;

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\{Artisan,DB,Http};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ExpertLiveDraftTest extends TestCase
{
    private string $output='';
    private array $post=[];
    private array $fields=[];
    private array $acfOverrides=[];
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
                $fields=array_replace($fields,$this->acfOverrides);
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
        self::assertSame(0,$this->runCommand());
        self::assertStringContainsString('DRY-RUN',$this->output);Http::assertNothingSent();self::assertSame([],$queries);
    }
    public static function successModes():array {return [['success'],['fields_wrapper']];}
    #[DataProvider('successModes')]
    public function test_confirm_roundtrip_is_synthetic_draft_only_and_no_game_or_gpt_or_flag_changes(string $case):void
    {
        $this->fake($case);$before=hash('sha256',serialize(config('ppb_line')));$queries=[];DB::listen(function($q)use(&$queries){$queries[]=$q->sql;});
        self::assertSame(0,$this->runCommand(['--confirm'=>true]));
        self::assertStringContainsString('RESULT PASS EXPERT_DRAFT_POST_ACF_PUT_DELETE',$this->output);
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
        self::assertSame(1,$this->runCommand(['--confirm'=>true]));
        self::assertStringNotContainsString('RESULT PASS',$this->output);self::assertSame(1,$this->creates);self::assertSame($deletes,$this->deletes);$this->safeOutput();
        if(in_array($case,['post_http','post_network','ownership'],true))self::assertSame(0,$this->puts);
        if(str_starts_with($case,'post_'))Http::assertNotSent(fn($r)=>$r->method()==='GET'||str_contains($r->url(),'/acf/v3/'));
        if($case==='ownership')Http::assertNotSent(fn($r)=>str_contains($r->url(),'/acf/v3/'));
    }
    public function test_invalid_destination_or_missing_credentials_never_make_a_request():void
    {
        foreach(['wp_site'=>'https://other.invalid','wp_user'=>'','wp_app_password'=>''] as $key=>$value){
            $original=config('ppb_line.'.$key);config(['ppb_line.'.$key=>$value]);
            self::assertSame(1,$this->runCommand(['--confirm'=>true]));Http::assertNothingSent();
            config(['ppb_line.'.$key=>$original]);
        }
    }
    public static function dateReadbacks():array
    {
        return [
            'original write format'=>['2026-01-01 00:00:00',true,'string'],
            'observed Chinese ACF display format'=>['1月1日 上午 12:00',true,'string'],
            'padded display components'=>['01月01日 上午 12:00',true,'string'],
            'wrong month'=>['2月1日 上午 12:00',false,'string'],
            'wrong day'=>['1月2日 上午 12:00',false,'string'],
            'wrong AM PM'=>['1月1日 下午 12:00',false,'string'],
            'wrong hour'=>['1月1日 上午 11:00',false,'string'],
            'wrong minute'=>['1月1日 上午 12:01',false,'string'],
            'wrong year in full datetime'=>['2027-01-01 00:00:00',false,'string'],
            'wrong seconds in full datetime'=>['2026-01-01 00:00:01',false,'string'],
            'unsupported format'=>['20260101',false,'string'],
            'trailing text'=>['1月1日 上午 12:00 extra',false,'string'],
            'invalid hour'=>['1月1日 上午 0:00',false,'string'],
            'invalid minute'=>['1月1日 上午 12:60',false,'string'],
            'null'=>[null,false,'null'],
            'array'=>[['private'=>'not printed'],false,'array'],
            'boolean'=>[false,false,'bool'],
        ];
    }
    #[DataProvider('dateReadbacks')]
    public function test_date_readback_accepts_only_exact_or_evidence_backed_display_components(mixed $read,bool $pass,string $type):void
    {
        $this->acfOverrides=['日期'=>$read];$this->fake();
        self::assertSame($pass?0:1,$this->runCommand(['--confirm'=>true]));
        self::assertSame('2026-01-01 00:00:00',$this->fields['日期'],'Write format and synthetic date must remain unchanged.');
        if($pass){self::assertSame(1,$this->puts);self::assertStringContainsString('RESULT PASS',$this->output);}
        else{self::assertSame(0,$this->puts);self::assertStringContainsString('EXPERT_DRAFT_READBACK_MISMATCH field=日期 type='.$type,$this->output);self::assertStringContainsString('RESULT FAIL EXPERT_DRAFT_READBACK_FAILED',$this->output);}
        self::assertTrue($this->deleted);self::assertStringContainsString('PASS EXPERT_DRAFT_DELETED',$this->output);$this->safeOutput();
    }
    public static function diagnosticCases():array
    {
        return [['acf_mismatch','聯盟','string'],['acf_missing','賽事編號','missing'],['acf_shape','acf','null'],['update_mismatch','post.title.raw','string']];
    }
    #[DataProvider('diagnosticCases')]
    public function test_readback_failure_reports_expected_field_name_and_original_type_only(string $case,string $field,string $type):void
    {
        $this->fake($case);self::assertSame(1,$this->runCommand(['--confirm'=>true]));
        self::assertStringContainsString('EXPERT_DRAFT_READBACK_MISMATCH field='.$field.' type='.$type,$this->output);
        self::assertTrue($this->deleted);$this->safeOutput();
    }
    public function test_other_fields_still_reject_arrays_and_sensitive_values_without_printing_them():void
    {
        $this->acfOverrides=['日期'=>'1月1日 上午 12:00','聯盟'=>['sensitive'=>$this->password]];$this->fake();
        self::assertSame(1,$this->runCommand(['--confirm'=>true]));
        self::assertStringContainsString('EXPERT_DRAFT_READBACK_MISMATCH field=聯盟 type=array',$this->output);
        self::assertSame(0,$this->puts);self::assertTrue($this->deleted);$this->safeOutput();
    }
    public static function hourDisplays():array
    {
        return [
            ['2026-12-12 23:00:00','12月12日 下午 11:00',true],
            ['2026-12-12 23:00:00','12月12日 上午 11:00',false],
            ['2026-12-12 12:00:00','12月12日 下午 12:00',true],
            ['2026-12-12 12:00:00','12月12日 上午 12:00',false],
            ['2026-12-12 00:00:00','12月12日 上午 12:00',true],
        ];
    }
    #[DataProvider('hourDisplays')]
    public function test_observed_date_display_uses_correct_twelve_hour_components(string $expected,string $read,bool $same):void
    {
        $method=new \ReflectionMethod(\App\Console\Commands\PpbExpertLiveDraftTest::class,'sameAcfDate');
        self::assertSame($same,$method->invoke(new \App\Console\Commands\PpbExpertLiveDraftTest,$expected,$read));Http::assertNothingSent();
    }

    private function runCommand(array $options=[]):int
    {
        $exit=Artisan::call('ppb:expert-live-draft-test',$options);
        // BufferedOutput::fetch consumes its buffer: snapshot once so every assertion really checks it.
        $this->output=Artisan::output();return $exit;
    }
    private function safeOutput():void
    {
        self::assertStringNotContainsString($this->password,$this->output);self::assertStringNotContainsString($this->user,$this->output);
        self::assertStringNotContainsString(base64_encode($this->user.':'.$this->password),$this->output);
    }
}
