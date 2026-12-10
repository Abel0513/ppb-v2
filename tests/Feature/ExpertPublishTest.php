<?php
namespace Tests\Feature;
use App\Models\{PpbAssignment,PpbGame};
use App\Services\Ppb\Line\{ExpertPublisher,LineManuscriptEffects,WpId};
use App\Services\Ppb\VerifiedWpRecorder;
use Illuminate\Support\Facades\{DB,Http};
use Illuminate\Http\Client\Factory;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;
class ExpertPublishTest extends TestCase
{
    use LineBusinessFixture;
    private function production():void{config(['ppb_line.mode'=>'production','ppb_line.provider_id'=>'200','ppb_line.channel_id'=>'201','ppb_line.production_analyst_ids'=>[7],'ppb_line.wp_publish_enabled'=>true,'ppb_line.wp_expert_publish_enabled'=>true,'ppb_line.wp_expert_rest_base'=>'experts','ppb_line.wp_site'=>'https://csdatw.com','ppb_line.wp_user'=>'synthetic','ppb_line.wp_app_password'=>'synthetic']);}
    public static function gates():array{return [[false,true,'experts'],[true,false,'experts'],[true,true,''],[true,true,'../posts'],[true,true,'posts']];}
    #[\PHPUnit\Framework\Attributes\DataProvider('gates')]
    public function test_both_flags_and_explicit_safe_rest_base_are_required(bool $master,bool $expert,string $base):void
    {
        $this->businessDatabase();$this->sendManuscript(3)->assertOk();$this->production();config(['ppb_line.wp_publish_enabled'=>$master,'ppb_line.wp_expert_publish_enabled'=>$expert,'ppb_line.wp_expert_rest_base'=>$base]);app(LineManuscriptEffects::class)->run(3,'short');Http::assertNothingSent();self::assertSame(0,DB::table('ppb_expert_publications')->count());
    }
    public static function kinds():array{return [['pick'],['bonus']];}
    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function test_short_and_bonus_publish_only_experts_and_latch_number(string $kind):void
    {
        $this->businessDatabase();DB::table('ppb_assignments')->where('id',3)->update(['kind'=>$kind]);DB::table('ppb_submissions')->where('id',3)->update(['kind'=>$kind]);$this->sendManuscript(3)->assertOk();$this->production();
        Http::swap((new Factory)->preventStrayRequests()->fake(fn($r)=>Http::response($r->method()==='POST'?['id'=>321]:['id'=>321,'status'=>'publish','author'=>17,'type'=>'expert'])));
        app(LineManuscriptEffects::class)->run(3,'short');app(LineManuscriptEffects::class)->run(3,'short');Http::assertSentCount(2);Http::assertSent(fn($r)=>$r->method()==='POST'&&$r->url()==='https://csdatw.com/wp-json/wp/v2/experts'&&$r['acf']['is_bonus']===($kind==='bonus'));
        Http::assertNotSent(fn($r)=>str_contains($r->url(),'clone-from-template'));self::assertSame('published',DB::table('ppb_expert_publications')->sole()->status);self::assertSame(321,DB::table('ppb_expert_publications')->sole()->wp_expert_id);self::assertSame(0,DB::table('ppb_publications')->count());self::assertNull(DB::table('ppb_line_manuscript_states')->where('assignment_id',3)->value('wp_post_id'));self::assertNotNull(PpbGame::find(1)->wp_locked_at);
    }
    public function test_uncertain_expert_claim_blocks_game_operations_and_does_not_retry():void
    {
        $this->businessDatabase();$this->sendManuscript(3)->assertOk();$this->production();Http::swap((new Factory)->preventStrayRequests()->fake(fn()=>Http::response([],502)));app(LineManuscriptEffects::class)->run(3);app(LineManuscriptEffects::class)->run(3);self::assertSame('uncertain',DB::table('ppb_expert_publications')->sole()->status);self::assertTrue(PpbGame::find(1)->hasUnresolvedWp());Http::assertSentCount(1);
    }
    public function test_cross_type_ids_are_rejected_in_both_directions():void
    {
        $this->businessDatabase();foreach(['post','expert']as$kind){try{if($kind==='expert')app(VerifiedWpRecorder::class)->recordVerifiedPublication(PpbGame::find(1),'https://csdatw.com',new WpId($kind,123));else app(ExpertPublisher::class)->acceptId(new WpId($kind,123));self::fail('Cross-type ID was accepted');}catch(\InvalidArgumentException $e){self::assertSame($kind==='expert'?'POST_ID_REQUIRED':'EXPERT_ID_REQUIRED',$e->getMessage());}}self::assertSame(0,DB::table('ppb_publications')->count());
    }
    public function test_processing_claim_prevents_a_concurrent_overwrite():void
    {
        $this->businessDatabase();$this->sendManuscript(3)->assertOk();DB::table('ppb_expert_publications')->insert(['assignment_id'=>3,'wp_site'=>'https://csdatw.com','status'=>'processing','payload_sha256'=>str_repeat('a',64),'created_at'=>now(),'updated_at'=>now()]);$before=$this->businessSnapshot();$this->sendManuscript(3,false,['short_analysis'=>'不可覆寫'])->assertStatus(409);self::assertSame($before,$this->businessSnapshot());self::assertSame(1,DB::table('ppb_manuscript_versions')->count());Http::assertNothingSent();
    }
    public function test_site_expert_id_unique_constraint_prevents_duplicate_mapping():void
    {
        $this->businessDatabase();$row=['assignment_id'=>3,'wp_site'=>'https://csdatw.com','wp_expert_id'=>123,'status'=>'published','payload_sha256'=>str_repeat('a',64),'created_at'=>now(),'updated_at'=>now()];DB::table('ppb_expert_publications')->insert($row);$row['assignment_id']=1;$this->expectException(\Illuminate\Database\QueryException::class);DB::table('ppb_expert_publications')->insert($row);
    }
}
