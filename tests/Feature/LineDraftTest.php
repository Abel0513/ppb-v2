<?php
namespace Tests\Feature;
use App\Services\Ppb\Line\AnalystPortal;
use Illuminate\Support\Facades\{DB,Http};
use Illuminate\Support\Str;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;
class LineDraftTest extends TestCase
{
    use LineBusinessFixture;
    private function saveDraft(array $extra=[]){return $this->postJson('https://v2.csdatw.xyz/liff/upload/draft',$extra+['pick_id'=>3,'revision_token'=>$this->token(3),'draft_seq'=>1,'recommend_pick'=>'大分','short_analysis'=>" 草稿\r\n內容 "]);}
    public function test_only_draft_changes_out_of_order_is_ignored_and_revision_is_stable():void
    {
        $this->businessDatabase();$before=$this->businessSnapshot();$token=$this->token(3);$this->saveDraft(['draft_seq'=>5])->assertOk()->assertJsonPath('saved',true);$this->saveDraft(['draft_seq'=>4,'short_analysis'=>'較舊'])->assertOk()->assertJsonPath('saved',false);$this->saveDraft(['draft_seq'=>5,'short_analysis'=>'重送'])->assertOk()->assertJsonPath('saved',false);self::assertSame(" 草稿\r\n內容 ",DB::table('ppb_manuscript_drafts')->sole()->body);self::assertSame($before,$this->businessSnapshot());self::assertSame(0,DB::table('ppb_line_manuscript_states')->count());self::assertSame(0,DB::table('ppb_manuscript_versions')->count());self::assertSame($token,$this->token(3));Http::assertNothingSent();
        $this->get('https://v2.csdatw.xyz/liff/upload')->assertOk()->assertSee('AUTOSAVE_DEBOUNCE_MS=800',false)->assertSee('✓ 已儲存');
    }
    public function test_stale_draft_is_returned_and_successful_submit_deletes_atomically():void
    {
        $this->businessDatabase();$this->saveDraft(['revision_token'=>str_repeat('a',64)])->assertOk();$pick=collect(app(AnalystPortal::class)->picks(7,'2026-12','upload'))->firstWhere('pick_id',3);self::assertTrue($pick['draft']['stale']);self::assertSame(1,$pick['draft']['seq']);
        $request=(string)Str::uuid();$token=$this->token(3);$this->sendManuscript(3,false,['request_id'=>$request,'revision_token'=>$token])->assertOk();$this->sendManuscript(3,false,['request_id'=>$request,'revision_token'=>$token])->assertOk();self::assertSame(0,DB::table('ppb_manuscript_drafts')->count());self::assertSame(1,DB::table('ppb_manuscript_versions')->count());Http::assertNothingSent();
    }
    public function test_failed_archive_rolls_back_submission_and_keeps_draft():void
    {
        $this->businessDatabase();$this->saveDraft()->assertOk();$before=$this->businessSnapshot();$this->mock(\App\Services\Ppb\Line\ManuscriptArchive::class)->shouldReceive('record')->once()->andThrow(new \Symfony\Component\HttpKernel\Exception\HttpException(503,'LINE_ARCHIVE_UNAVAILABLE'));$this->sendManuscript(3)->assertStatus(503);self::assertSame($before,$this->businessSnapshot());self::assertSame(1,DB::table('ppb_manuscript_drafts')->count());self::assertSame(0,DB::table('ppb_line_manuscript_states')->count());
    }
    public function test_draft_rechecks_authority_and_session_but_allows_started_games():void
    {
        $this->businessDatabase();
        DB::table('ppb_assignments')->where('id',2)->update(['kind'=>'pick']);
        DB::table('ppb_submissions')->where('id',2)->update(['kind'=>'pick']);
        $this->saveDraft(['pick_id'=>2])->assertNotFound();
        $this->saveDraft(['pick_id'=>1])->assertNotFound();
        $this->saveDraft(['analyst_id'=>8])->assertStatus(422);
        DB::table('ppb_games')->where('id',1)->update(['starts_at'=>now()->toDateTimeString()]);
        $this->saveDraft()->assertOk()->assertJsonPath('saved',true);
        self::assertSame(1,DB::table('ppb_manuscript_drafts')->count());
        $this->withSession(['ppb_line_identity'=>null]);
        $this->saveDraft()->assertForbidden();
        Http::assertNothingSent();
    }
    public function test_failed_draft_write_does_not_expose_manuscript_in_query_errors():void
    {
        $this->businessDatabase();$before=$this->businessSnapshot();DB::statement("CREATE TRIGGER refuse_draft BEFORE INSERT ON ppb_manuscript_drafts BEGIN SELECT RAISE(ABORT, 'PRIVATE_DRAFT_SENTINEL'); END");
        $this->saveDraft(['short_analysis'=>'PRIVATE_DRAFT_SENTINEL'])->assertStatus(503)->assertJsonPath('message','LINE_DRAFT_UNAVAILABLE')->assertDontSee('PRIVATE_DRAFT_SENTINEL');self::assertSame($before,$this->businessSnapshot());self::assertSame(0,DB::table('ppb_manuscript_drafts')->count());Http::assertNothingSent();
    }
    public function test_ninety_per_analyst_limiter_is_independent_of_portal_limit():void
    {
        $this->businessDatabase();for($seq=1;$seq<=90;$seq++)$this->saveDraft(['draft_seq'=>$seq])->assertOk();$this->saveDraft(['draft_seq'=>91])->assertStatus(429);self::assertSame(90,DB::table('ppb_manuscript_drafts')->sole()->draft_seq);$this->get('https://v2.csdatw.xyz/liff/upload')->assertOk();Http::assertNothingSent();
    }
}
