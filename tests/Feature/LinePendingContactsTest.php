<?php
namespace Tests\Feature;

use App\Models\PpbAccount;
use App\Services\Ppb\Line\{LinePolicy,LineWebhook,LinePendingContacts};
use Illuminate\Support\Facades\{DB,Schema,Crypt,Cache,Http};
use Illuminate\Database\Schema\Blueprint;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

class LinePendingContactsTest extends TestCase
{
    use \Tests\Support\LineAdminFixture;
    private const INDEX='https://v2.csdatw.xyz/admin/analysts';
    private const URL='https://v2.csdatw.xyz/admin/line-analysts';
    public function test_existing_directory_renders_only_current_pending_unbound_identities_with_escape_and_no_store(): void
    {
        $this->database();$this->staff();$this->contact(1,'d','<script>LINE</script>');$this->contact(2,'e',null);
        $this->contact(3,'f','Processed','resolved');$this->contact(4,'b','Bound inactive');DB::table('ppb_analysts')->where('id',8)->update(['status'=>'inactive']);config(['ppb_line.test_analyst_ids'=>[7]]);
        $this->contact(5,'0','Other realm');DB::table('ppb_line_pending_contacts')->where('id',5)->update(['realm_hash'=>str_repeat('f',64)]);
        $before=DB::table('ppb_line_pending_contacts')->get()->toJson();
        $res=$this->get(self::INDEX)->assertOk()->assertSee('LINE 待綁定清單')->assertSee('&lt;script&gt;LINE&lt;/script&gt;',false)->assertDontSee('<script>LINE</script>',false)
            ->assertSee('Uddd…dddd')->assertSee('Ueee…eeee')->assertDontSee('U'.str_repeat('d',32))->assertDontSee('U'.str_repeat('e',32))->assertSee('名稱未取得')->assertDontSee('Processed')->assertDontSee('Other realm');
        self::assertStringContainsString('no-store',$res->headers->get('Cache-Control'));self::assertSame($before,DB::table('ppb_line_pending_contacts')->get()->toJson());
        Http::assertNothingSent();
    }
    public static function boundRestrictions(): array {return [['inactive'],['allowlist']];}
    #[DataProvider('boundRestrictions')]
    public function test_bound_but_restricted_identity_is_not_a_pending_contact(string $reason): void
    {
        $this->database();$this->staff();$this->contact(1,'b','Already bound');
        if($reason==='inactive')DB::table('ppb_analysts')->where('id',8)->update(['status'=>'inactive']);else config(['ppb_line.test_analyst_ids'=>[7]]);
        self::assertSame(0,app(LinePendingContacts::class)->listing()['contacts']->total());
        $this->get(self::INDEX)->assertOk()->assertDontSee('Already bound')->assertDontSee('U'.str_repeat('b',32));
    }
    public function test_directory_and_binding_require_login_active_owner_even_with_master_permissions(): void
    {
        $this->database();$row=$this->contact();$this->getJson(self::URL)->assertUnauthorized();$this->bind($row)->assertUnauthorized();
        foreach([[false,true],[true,false]] as [$private,$manage]){
            $this->staff($private,$manage,true,false);$this->get(self::URL)->assertForbidden();$this->bind($row)->assertForbidden();
        }
        $this->staff(true,true,false);$this->bind($row)->assertForbidden();self::assertSame('pending',DB::table('ppb_line_pending_contacts')->value('status'));
    }
    public function test_binding_works_with_all_feature_flags_off_and_never_creates_analyst_or_updates_formal_binding(): void
    {
        $this->database();$this->staff();$row=$this->contact();$formal=DB::table('ppb_analysts')->get()->toJson();$business=$this->businessSnapshot();
        DB::table('ppb_line_pending_contacts')->where('id',$row->id)->update(['updated_at'=>now()->addSecond()]);
        $this->bind($row)->assertRedirect(self::INDEX);self::assertSame('resolved',DB::table('ppb_line_pending_contacts')->value('status'));
        self::assertSame(7,(int)DB::table('ppb_line_bindings')->where('user_hash',$row->user_hash)->value('analyst_id'));self::assertSame($formal,DB::table('ppb_analysts')->get()->toJson());self::assertSame($business,$this->businessSnapshot());
        $audit=DB::table('ppb_auth_audits')->value('event');self::assertSame('line#1:7',$audit);self::assertStringNotContainsString('U'.str_repeat('d',32),$audit);
        $this->get(self::INDEX)->assertOk()->assertDontSee('Synthetic LINE contact');$this->bind($row)->assertConflict();Http::assertNothingSent();
        $this->mock(\App\Services\Ppb\Line\LineMessaging::class)
            ->shouldReceive('reply')->twice()->andReturn(true);
        // The very next signed DM from this identity can select and save, without clearing anything else.
        config(['ppb_line.enabled'=>true,'ppb_line.webhook_enabled'=>true]);$seq=0;
        $send=function(array $fields=[])use(&$seq){$event=array_replace_recursive(['type'=>'message','webhookEventId'=>'synthetic-ui-'.++$seq,'replyToken'=>'synthetic','source'=>['type'=>'user','userId'=>'U'.str_repeat('d',32)],'message'=>['type'=>'text','text'=>"推薦\n".str_repeat('文',30)]],$fields);$body=json_encode(['destination'=>config('ppb_line.webhook_destination'),'events'=>[$event]]);$sig=base64_encode(hash_hmac('sha256',$body,'synthetic',true));return $this->call('POST','https://v2.csdatw.xyz/api/line/webhook',[],[],[],['CONTENT_TYPE'=>'application/json','HTTP_ACCEPT'=>'application/json','HTTP_X_LINE_SIGNATURE'=>$sig],$body);};
        $send()->assertOk();self::assertSame('MENU_READY',DB::table('ppb_line_webhook_receipts')->value('result_code'));
        $key='ppb-line-dm:'.app(LineWebhook::class)->realm().':'.app(LinePolicy::class)->context().':'.$row->user_hash;$menu=json_decode(Crypt::decryptString(Cache::get($key)),true);
        $send(['type'=>'postback','postback'=>['data'=>'dm:'.$menu['menu'].':s:'.$menu['choices'][0]['token']]])->assertOk();self::assertSame('SAVED',DB::table('ppb_line_webhook_receipts')->orderByDesc('id')->value('result_code'));Http::assertNothingSent();
    }
    public function test_optional_formal_name_updates_only_that_existing_profile(): void
    {
        $this->database();$this->staff();$row=$this->contact();config(['ppb_line.temporary_names'=>['Synthetic 7']]);DB::table('ppb_analysts')->where('id',7)->update(['display_name'=>'Synthetic 7']);$count=DB::table('ppb_analysts')->count();
        $this->bind($row,['formal_name'=>'Synthetic 7'])->assertUnprocessable();
        $this->bind($row,['formal_name'=>'Verified name'])->assertRedirect();self::assertSame('Verified name',DB::table('ppb_analysts')->where('id',7)->value('name'));
        self::assertSame('Verified name',DB::table('ppb_analysts')->where('id',7)->value('display_name'));self::assertSame($count,DB::table('ppb_analysts')->count());self::assertNull(DB::table('ppb_analysts')->where('id',7)->value('line_id'));
    }
    public static function conflicts(): array {return [['resolved'],['realm'],['version'],['bound_user'],['bound_target'],['inactive'],['formal'],['corrupt_id'],['wrong_hash']];}
    #[DataProvider('conflicts')]
    public function test_forged_stale_foreign_and_unavailable_targets_cannot_bind(string $case): void
    {
        $this->database();$this->staff();$row=$this->contact();$status=409;$extra=[];
        if($case==='resolved')DB::table('ppb_line_pending_contacts')->where('id',1)->update(['status'=>'resolved']);
        if($case==='realm')DB::table('ppb_line_pending_contacts')->where('id',1)->update(['realm_hash'=>str_repeat('f',64)]);
        if($case==='version')$extra['revision_token']=str_repeat('0',64);
        if($case==='bound_user')DB::table('ppb_line_bindings')->insert(['provider_id'=>'100','channel_id'=>'101','user_hash'=>$row->user_hash,'analyst_id'=>9]);
        if($case==='bound_target')DB::table('ppb_line_bindings')->insert(['provider_id'=>'100','channel_id'=>'101','user_hash'=>str_repeat('0',64),'analyst_id'=>7]);
        if($case==='inactive'){DB::table('ppb_analysts')->where('id',7)->update(['status'=>'inactive']);$status=422;}
        if($case==='formal')DB::table('ppb_analysts')->where('id',7)->update(['line_id'=>'Imported']);
        if($case==='corrupt_id')DB::table('ppb_line_pending_contacts')->where('id',1)->update(['line_user_id_encrypted'=>'invalid']);
        if($case==='wrong_hash')DB::table('ppb_line_pending_contacts')->where('id',1)->update(['line_user_id_encrypted'=>Crypt::encryptString('U'.str_repeat('e',32))]);
        if(in_array($case,['corrupt_id','wrong_hash'],true))$row=DB::table('ppb_line_pending_contacts')->where('id',1)->first();
        $before=[DB::table('ppb_analysts')->get()->toJson(),DB::table('ppb_line_bindings')->get()->toJson(),DB::table('ppb_line_pending_contacts')->get()->toJson()];
        $this->bind($row,$extra)->assertStatus($status)->assertDontSee('U'.str_repeat('d',32));self::assertSame($before,[DB::table('ppb_analysts')->get()->toJson(),DB::table('ppb_line_bindings')->get()->toJson(),DB::table('ppb_line_pending_contacts')->get()->toJson()]);self::assertSame(0,DB::table('ppb_auth_audits')->count());
    }
    public function test_production_mode_missing_schema_csrf_and_private_input_are_denied(): void
    {
        $this->database();$this->staff();$row=$this->contact();config(['ppb_line.mode'=>'production']);$this->bind($row)->assertConflict();
        config(['ppb_line.mode'=>'test']);$this->bind($row,['line_id'=>'U'.str_repeat('d',32)])->assertUnprocessable()->assertDontSee('U'.str_repeat('d',32));
        $this->app->instance('env','local');$this->bind($row)->assertStatus(419);$this->app->instance('env','testing');Schema::drop('ppb_line_bindings');$this->bind($row)->assertConflict();
    }
    public function test_audit_failure_rolls_back_name_binding_and_pending_and_error_has_no_private_data(): void
    {
        $this->database();$this->staff();$row=$this->contact();config(['ppb_line.temporary_names'=>['Synthetic 7']]);Schema::drop('ppb_auth_audits');$before=DB::table('ppb_analysts')->get()->toJson();
        $this->withoutExceptionHandling();try{$this->bind($row,['formal_name'=>'Verified name']);self::fail('Audit must be atomic');}catch(\RuntimeException $e){self::assertSame('LINE_PENDING_WRITE_FAILED',$e->getMessage());self::assertNull($e->getPrevious());}
        self::assertSame($before,DB::table('ppb_analysts')->get()->toJson());self::assertFalse(DB::table('ppb_line_bindings')->where('user_hash',$row->user_hash)->exists());self::assertSame('pending',DB::table('ppb_line_pending_contacts')->value('status'));
    }
}
