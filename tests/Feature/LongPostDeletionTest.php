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
        $game=PpbGame::find(1);
        $revision = LongPostDeletion::revision($game);
        DB::table('ppb_submissions')->where('id',3)->update(['analysis_text'=>'另一席存稿']);
        self::assertTrue(app(LongPostDeletion::class)->remove($game,$revision,false));
        $this->assertDatabaseHas('ppb_submissions',['id'=>3,'analysis_text'=>'另一席存稿']);
        Http::assertSentCount(1);Http::assertSent(fn($r)=>$r->method()==='POST'&&$r->url()==='https://csdatw.com/wp-json/yl/v1/delete-post'&&$r->data()===['post_id'=>123,'force'=>true]);
        self::assertSame(0,DB::table('ppb_assignments')->where('kind','long')->count());self::assertSame(1,DB::table('ppb_game_expert_publications')->count());self::assertSame(321,DB::table('ppb_game_expert_publications')->value('wp_expert_id'));
        self::assertSame(1,(int)PpbGame::find(1)->has_long_article);self::assertSame(1,DB::table('ppb_schedule_events')->where('event','line.long_deleted')->count());
    }
    public function test_d20_game_deletes_local_expert_and_attendance_but_never_the_wp_expert_article(): void
    {
        $this->published();$this->staff();
        DB::table('ppb_assignments')->insert(['id'=>4,'game_id'=>1,'kind'=>'bonus','slot_no'=>1,'current_analyst_id'=>7,'original_analyst_id'=>7,'status'=>'active']);
        DB::table('ppb_submissions')->insert(['id'=>4,'assignment_id'=>4,'game_id'=>1,'kind'=>'bonus','submitted_analyst_id'=>7,'analysis_text'=>'保留 BONUS']);
        DB::table('ppb_substitutions')->insert(['assignment_id'=>3,'from_analyst_id'=>8,'to_analyst_id'=>7,'reason'=>'Synthetic history','changed_at'=>now()]);
        DB::table('ppb_evaluation_attendance')->insert(['subject_type'=>'v2','subject_id'=>8,'game_id'=>1,'attendance_status'=>2]);
        $tables=['ppb_games','ppb_assignments','ppb_submissions','ppb_substitutions','ppb_evaluation_attendance','ppb_publications','ppb_game_expert_publications'];
        $scopeTouched=false;DB::listen(function($query)use(&$scopeTouched){if(str_contains($query->sql,'ppb_schedule_scopes'))$scopeTouched=true;});
        Http::swap((new Factory)->preventStrayRequests()->fake(fn($r)=>Http::response(['ok'=>true])));$game=PpbGame::find(1);
        $this->deleteJson('https://v2.csdatw.xyz/admin/games/1',['revision_token'=>ScheduleVersion::game($game)])
            ->assertRedirect();
        foreach($tables as $table)self::assertSame(0,DB::table($table)->count(),$table);
        self::assertTrue($scopeTouched);self::assertSame(1,DB::table('ppb_schedule_events')->where('event','game.deleted')->count());
        self::assertSame(0,DB::table('ppb_line_manuscript_states')->count());
        Http::assertSentCount(1);
        Http::assertSent(fn($r)=>$r['post_id']===123);
        Http::assertNotSent(fn($r)=>($r['post_id']??null)===321);
    }
    public function test_whole_game_wp_deletion_does_not_cancel_or_renumber_the_game(): void
    {
        $this->published();DB::statement('ALTER TABLE ppb_games ADD COLUMN cancel_reason TEXT');DB::statement('ALTER TABLE ppb_games ADD COLUMN cancelled_at DATETIME');
        DB::table('ppb_games')->insert(['id'=>2,'status'=>'scheduled','month_key'=>'2026-12','game_type'=>1,'game_number'=>2,'active_number'=>2]);
        Http::swap((new Factory)->preventStrayRequests()->fake(fn()=>Http::response(['ok'=>true])));$game=PpbGame::find(1);$version=LongPostDeletion::revision($game);
        self::assertTrue(app(LongPostDeletion::class)->remove($game,$version,true));
        self::assertSame('scheduled',PpbGame::find(1)->status);self::assertSame(1,(int)PpbGame::find(1)->active_number);self::assertSame(2,(int)PpbGame::find(2)->game_number);
        self::assertSame('published',DB::table('ppb_publications')->value('status'));self::assertNotNull(DB::table('ppb_publications')->value('verified_at'));
        self::assertSame(0,DB::table('ppb_schedule_events')->where('event','game.cancelled')->count());self::assertSame(3,DB::table('ppb_assignments')->count());Http::assertSentCount(1);
    }
    public static function disabled():array{return [['flag'],['test realm']];}
    #[\PHPUnit\Framework\Attributes\DataProvider('disabled')]
    public function test_disabled_or_test_realm_cannot_delete_or_mutate(string $reason): void
    {
        $this->published();config([$reason==='flag'?'ppb_line.wp_delete_enabled':'ppb_line.mode'=>$reason==='flag'?false:'test']);
        $game=PpbGame::find(1);$before=$this->businessSnapshot();self::assertFalse(app(LongPostDeletion::class)->remove($game,LongPostDeletion::revision($game),true));
        self::assertSame($before,$this->businessSnapshot());Http::assertNothingSent();
    }
    public function test_false_ok_is_uncertain_and_no_retry_or_local_deletion(): void
    {
        $this->published();Http::swap((new Factory)->preventStrayRequests()->fake(fn()=>Http::response(['ok'=>false])));$game=PpbGame::find(1);
        foreach(range(1,2) as $attempt){try{app(LongPostDeletion::class)->remove($game,LongPostDeletion::revision($game),true);self::fail('Deletion accepted');}catch(\Illuminate\Validation\ValidationException $expected){self::assertNotEmpty($expected->errors());}}
        self::assertNotNull(PpbGame::find(1));self::assertSame('uncertain',DB::table('ppb_line_manuscript_states')->value('wp_status'));Http::assertSentCount(1);
    }
    public function test_waiver_reference_is_rejected_before_any_remote_deletion(): void
    {
        $this->published();DB::table('ppb_evaluation_attendance')->insert(['subject_type'=>'v2','subject_id'=>7,'game_id'=>1,'waived_submission_id'=>1]);$game=PpbGame::find(1);
        try{app(LongPostDeletion::class)->remove($game,LongPostDeletion::revision($game),false);self::fail('Waiver ignored');}catch(\Illuminate\Validation\ValidationException $expected){self::assertStringContainsString('豁免',$expected->getMessage());}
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


    public static function editModes(): array
    {
        return [[true, ''], [true, '?modal=1'], [false, ''], [false, '?modal=1']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('editModes')]
    public function test_clear_long_only_contacts_wp_after_outer_commit(bool $published, string $query): void
    {
        $this->published();
        $this->staff();
        $this->travelTo(now()->parse('2026-12-01 00:00:00'));
        if (!$published) DB::table('ppb_publications')->delete();
        foreach (['league TEXT','matchup_mode TEXT','sport TEXT','fixture_id INT','reviewer_analyst_id INT'] as $col) {
            DB::statement("ALTER TABLE ppb_games ADD COLUMN $col");
        }
        foreach (range(9,13) as $id) {
            DB::table('ppb_analysts')->insert(['id'=>$id,'name'=>"Author $id",'status'=>'active','user_type'=>$id===13?2:0]);
        }
        DB::table('ppb_assignments')->where('id',2)->delete();
        DB::table('ppb_submissions')->where('assignment_id',2)->delete();
        DB::table('ppb_games')->update(['recommended_at'=>'2026-12-20 03:00:00']);
        foreach ([1=>8, 2=>9, 4=>10, 5=>11, 6=>12] as $slot=>$author) {
            DB::table('ppb_assignments')->insert(['game_id'=>1,'kind'=>$slot===6?'bonus':'pick',
                'slot_no'=>$slot===6?1:$slot,'current_analyst_id'=>$author,'original_analyst_id'=>$author,'status'=>'active']);
        }
        $url = 'https://v2.csdatw.xyz/admin/games/1'.$query;
        $data = ['game_type'=>1,'match_date'=>'2026-12-20','match_time'=>'11:00','matchup_mode'=>'manual',
            'manual_league'=>'League','manual_matchup'=>'A @ H','play_type'=>1,'play_value'=>'2.5','market_type'=>1,
            'reviewer_analyst_id'=>13,'short'=>[1=>8,2=>9,3=>7,4=>10,5=>11],'bonus_id'=>12,'has_long_article'=>1,'long_id'=>''];
        Http::swap((new Factory)->preventStrayRequests()->fake(fn()=>Http::response(['ok'=>true])));
        $this->put($url, $data + ['revision_token'=>str_repeat('0',64)])->assertConflict();
        Http::assertNothingSent();

        $data['revision_token'] = ScheduleVersion::game(PpbGame::findOrFail(1));
        foreach ([false, true] as $commit) {
            DB::beginTransaction();
            $this->put($url, $data)->assertSessionHasNoErrors()->assertRedirect();
            $this->assertDatabaseMissing('ppb_assignments',['kind'=>'long']);
            Http::assertNothingSent();
            if ($commit) {
                DB::commit();
            } else {
                DB::rollBack();
                $this->assertDatabaseHas('ppb_line_manuscript_states',['wp_post_id'=>123]);
                Http::assertNothingSent();
            }
        }
        Http::assertSentCount(1);
        Http::assertSent(fn($r)=>str_ends_with($r->url(),'/delete-post') && $r['post_id']===123);
    }
}
