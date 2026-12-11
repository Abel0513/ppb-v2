<?php
namespace Tests\Feature;
use App\Models\PpbGame;
use App\Services\Ppb\ScheduleVersion;
use App\Services\Ppb\Line\LongPostDeletion;
use Illuminate\Support\Facades\{DB,Http};
use Illuminate\Http\Client\Factory;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

class LongPostDeletionTest extends TestCase
{
    use LineBusinessFixture;
    private function published(): void
    {
        $this->businessDatabase();DB::statement('ALTER TABLE ppb_games ADD COLUMN has_long_article INTEGER DEFAULT 1');
        DB::table('ppb_line_manuscript_states')->insert(['assignment_id'=>1,'wp_site'=>'https://csdatw.com','wp_post_id'=>123,'wp_status'=>'published']);
        DB::table('ppb_publications')->insert(['game_id'=>1,'wp_site'=>'https://csdatw.com','wp_post_id'=>'123','status'=>'published','verified_at'=>now()]);
        DB::table('ppb_game_expert_publications')->insert(['game_id'=>1,'wp_site'=>'https://csdatw.com','wp_expert_id'=>321,'status'=>'published']);
        config(['ppb_line.mode'=>'production','ppb_line.provider_id'=>'200','ppb_line.channel_id'=>'201','ppb_line.wp_site'=>'https://csdatw.com','ppb_line.wp_user'=>'synthetic','ppb_line.wp_app_password'=>'synthetic','ppb_line.wp_delete_enabled'=>true]);
    }
    public function test_clear_long_uses_exact_legacy_endpoint_body_and_leaves_expert_untouched(): void
    {
        $this->published();Http::swap((new Factory)->preventStrayRequests()->fake(fn($r)=>Http::response(['ok'=>true])));
        $game=PpbGame::find(1);self::assertTrue(app(LongPostDeletion::class)->remove($game,ScheduleVersion::game($game),false));
        Http::assertSentCount(1);Http::assertSent(fn($r)=>$r->method()==='POST'&&$r->url()==='https://csdatw.com/wp-json/yl/v1/delete-post'&&$r->data()===['post_id'=>123,'force'=>true]);
        self::assertSame(0,DB::table('ppb_assignments')->where('kind','long')->count());self::assertSame(1,DB::table('ppb_game_expert_publications')->count());self::assertSame(321,DB::table('ppb_game_expert_publications')->value('wp_expert_id'));
        self::assertSame(1,(int)PpbGame::find(1)->has_long_article);self::assertSame(1,DB::table('ppb_schedule_events')->where('event','line.long_deleted')->count());
    }
    public function test_delete_game_deletes_long_post_but_never_the_expert_article(): void
    {
        $this->published();$this->staff();
        DB::table('ppb_assignments')->insert(['id'=>4,'game_id'=>1,'kind'=>'bonus','slot_no'=>1,'current_analyst_id'=>7,'original_analyst_id'=>7,'status'=>'active']);
        DB::table('ppb_submissions')->insert(['id'=>4,'assignment_id'=>4,'game_id'=>1,'kind'=>'bonus','submitted_analyst_id'=>7,'analysis_text'=>'保留 BONUS']);
        DB::table('ppb_substitutions')->insert(['assignment_id'=>3,'from_analyst_id'=>8,'to_analyst_id'=>7,'reason'=>'Synthetic history','changed_at'=>now()]);
        DB::table('ppb_evaluation_attendance')->insert(['subject_type'=>'v2','subject_id'=>8,'game_id'=>1,'attendance_status'=>2]);
        $tables=['ppb_games','ppb_assignments','ppb_submissions','ppb_substitutions','ppb_evaluation_attendance','ppb_publications','ppb_game_expert_publications'];
        $before=[];foreach($tables as $table)$before[$table]=DB::table($table)->orderBy('id')->get()->toJson();
        $scopeTouched=false;DB::listen(function($query)use(&$scopeTouched){if(str_contains($query->sql,'ppb_schedule_scopes'))$scopeTouched=true;});
        Http::swap((new Factory)->preventStrayRequests()->fake(fn($r)=>Http::response(['ok'=>true])));$game=PpbGame::find(1);
        $this->deleteJson('https://v2.csdatw.xyz/admin/games/1',['revision_token'=>ScheduleVersion::game($game)])
            ->assertUnprocessable()->assertJsonPath('errors.schedule.0','已有 WP 紀錄或投稿的賽事不能刪除，請使用「取消賽事」。');
        foreach($tables as $table)self::assertSame($before[$table],DB::table($table)->orderBy('id')->get()->toJson(),$table);
        self::assertTrue($scopeTouched);self::assertSame(0,DB::table('ppb_schedule_events')->where('event','game.deleted')->count());
        self::assertSame('deleted',DB::table('ppb_line_manuscript_states')->where('assignment_id',1)->value('wp_status'));
        Http::assertSentCount(1);Http::assertSent(fn($r)=>$r->method()==='POST'&&$r->url()==='https://csdatw.com/wp-json/yl/v1/delete-post'&&$r->data()===['post_id'=>123,'force'=>true]);
        Http::assertNotSent(fn($r)=>($r['post_id']??null)===321);
    }
    public function test_whole_game_wp_deletion_does_not_release_the_original_cancel_number_gate(): void
    {
        $this->published();DB::statement('ALTER TABLE ppb_games ADD COLUMN cancel_reason TEXT');DB::statement('ALTER TABLE ppb_games ADD COLUMN cancelled_at DATETIME');
        DB::table('ppb_games')->insert(['id'=>2,'status'=>'scheduled','month_key'=>'2026-12','game_type'=>1,'game_number'=>2,'active_number'=>2]);
        Http::swap((new Factory)->preventStrayRequests()->fake(fn()=>Http::response(['ok'=>true])));$game=PpbGame::find(1);$version=ScheduleVersion::game($game);
        self::assertTrue(app(LongPostDeletion::class)->remove($game,$version,true));
        app(\App\Services\Ppb\ScheduleManager::class)->cancel($game,'保留歷史',$version);
        self::assertSame('cancelled',PpbGame::find(1)->status);self::assertSame(1,(int)PpbGame::find(1)->active_number);self::assertSame(2,(int)PpbGame::find(2)->game_number);
        self::assertSame('published',DB::table('ppb_publications')->value('status'));self::assertNotNull(DB::table('ppb_publications')->value('verified_at'));
        self::assertSame(1,DB::table('ppb_schedule_events')->where('event','game.cancelled')->count());self::assertSame(3,DB::table('ppb_assignments')->count());Http::assertSentCount(1);
    }
    public static function disabled():array{return [['flag'],['test realm']];}
    #[\PHPUnit\Framework\Attributes\DataProvider('disabled')]
    public function test_disabled_or_test_realm_cannot_delete_or_mutate(string $reason): void
    {
        $this->published();config([$reason==='flag'?'ppb_line.wp_delete_enabled':'ppb_line.mode'=>$reason==='flag'?false:'test']);
        $game=PpbGame::find(1);$before=$this->businessSnapshot();self::assertFalse(app(LongPostDeletion::class)->remove($game,ScheduleVersion::game($game),true));
        self::assertSame($before,$this->businessSnapshot());Http::assertNothingSent();
    }
    public function test_false_ok_is_uncertain_and_no_retry_or_local_deletion(): void
    {
        $this->published();Http::swap((new Factory)->preventStrayRequests()->fake(fn()=>Http::response(['ok'=>false])));$game=PpbGame::find(1);
        foreach(range(1,2) as $attempt){try{app(LongPostDeletion::class)->remove($game,ScheduleVersion::game($game),true);self::fail('Deletion accepted');}catch(\Illuminate\Validation\ValidationException $expected){self::assertNotEmpty($expected->errors());}}
        self::assertNotNull(PpbGame::find(1));self::assertSame('uncertain',DB::table('ppb_line_manuscript_states')->value('wp_status'));Http::assertSentCount(1);
    }
    public function test_waiver_reference_is_rejected_before_any_remote_deletion(): void
    {
        $this->published();DB::table('ppb_evaluation_attendance')->insert(['subject_type'=>'v2','subject_id'=>7,'game_id'=>1,'waived_submission_id'=>1]);$game=PpbGame::find(1);
        try{app(LongPostDeletion::class)->remove($game,ScheduleVersion::game($game),false);self::fail('Waiver ignored');}catch(\Illuminate\Validation\ValidationException $expected){self::assertStringContainsString('豁免',$expected->getMessage());}
        self::assertSame('published',DB::table('ppb_line_manuscript_states')->value('wp_status'));Http::assertNothingSent();
    }
    private function staff():void
    {
        $account=\Mockery::mock(\App\Models\PpbAccount::class)->makePartial();$account->forceFill(['id'=>71,'is_active'=>true,'name'=>'Synthetic staff']);
        $roles=\Mockery::mock(\Illuminate\Database\Eloquent\Relations\BelongsToMany::class);$roles->shouldReceive('where')->andReturnSelf();$roles->shouldReceive('exists')->andReturn(false);$account->shouldReceive('roles')->andReturn($roles);$account->shouldReceive('hasPpbPermission')->andReturn(true);$this->actingAs($account,'ppb');
    }
    public function test_admin_clear_long_uses_the_gated_delete_and_keeps_expert_identity():void
    {
        $this->published();$this->staff();DB::table('ppb_games')->where('id',1)->update(['wp_locked_at'=>now()]);
        Http::swap((new Factory)->preventStrayRequests()->fake(fn()=>Http::response(['ok'=>true])));$game=PpbGame::find(1);
        $this->putJson('https://v2.csdatw.xyz/admin/games/1',['revision_token'=>ScheduleVersion::game($game),'play_type'=>1,'play_value'=>'2.5','market_type'=>1,'long_id'=>''])->assertRedirect();
        self::assertSame(0,DB::table('ppb_assignments')->where('kind','long')->count());self::assertSame(321,DB::table('ppb_game_expert_publications')->value('wp_expert_id'));Http::assertSentCount(1);
    }
    public function test_invalid_admin_form_is_rejected_before_delete_request():void
    {
        $this->published();$this->staff();$game=PpbGame::find(1);$before=$this->businessSnapshot();
        $this->putJson('https://v2.csdatw.xyz/admin/games/1',['revision_token'=>ScheduleVersion::game($game),'play_type'=>0,'long_id'=>''])->assertUnprocessable();
        self::assertSame($before,$this->businessSnapshot());Http::assertNothingSent();
    }

}
