<?php
namespace Tests\Feature;
use App\Models\{PpbGame,PpbAccount};
use App\Services\Ppb\{ScheduleManager,ScheduleVersion};
use Illuminate\Support\Facades\{DB,Http,Schema};
use Illuminate\Http\Client\Factory;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;
class OwnerScheduleRemovalTest extends TestCase
{
    use LineBusinessFixture;
    private function prepare():void
    {
        $this->businessDatabase();DB::statement('ALTER TABLE ppb_games ADD COLUMN has_long_article INTEGER DEFAULT 1');
        config(['ppb_line.mode'=>'production','ppb_line.provider_id'=>'200','ppb_line.channel_id'=>'201','ppb_line.wp_site'=>'https://csdatw.com','ppb_line.wp_user'=>'synthetic','ppb_line.wp_app_password'=>'synthetic','ppb_line.wp_delete_enabled'=>true]);
    }
    private function staff():void
    {
        $a=\Mockery::mock(PpbAccount::class)->makePartial();$a->forceFill(['id'=>71,'name'=>'Synthetic','is_active'=>true]);$a->shouldReceive('hasPpbPermission')->andReturn(true);
        $roles=\Mockery::mock(\Illuminate\Database\Eloquent\Relations\BelongsToMany::class);$roles->shouldReceive('where')->andReturnSelf();$roles->shouldReceive('exists')->andReturn(false);$a->shouldReceive('roles')->andReturn($roles);$this->actingAs($a,'ppb');
    }
    private function published():void
    {
        DB::table('ppb_line_manuscript_states')->insert(['assignment_id'=>1,'wp_status'=>'published','wp_site'=>'https://csdatw.com','wp_post_id'=>123]);
        DB::table('ppb_publications')->insert(['game_id'=>1,'status'=>'published','verified_at'=>now(),'wp_site'=>'https://csdatw.com','wp_post_id'=>'123']);
    }
    public static function experts():array{return [[false],[true]];}
    #[DataProvider('experts')]
    public function test_d19_reassignment_keeps_same_manuscript_and_text_with_or_without_expert(bool $expert):void
    {
        $this->prepare();if($expert)DB::table('ppb_game_expert_publications')->insert(['game_id'=>1,'wp_site'=>'https://csdatw.com','wp_expert_id'=>321,'status'=>'published']);
        DB::table('ppb_line_manuscript_states')->insert(['assignment_id'=>3,'open_substitute'=>true]);
        $before=DB::table('ppb_submissions')->where('id',3)->sole();
        app(ScheduleManager::class)->update(PpbGame::find(1),['month_key'=>'2026-12','game_type'=>1],['short'=>[3=>8],'long'=>7],ScheduleVersion::game(PpbGame::find(1)));
        self::assertFalse((bool) DB::table('ppb_line_manuscript_states')->where('assignment_id',3)->value('open_substitute'));
        $after=DB::table('ppb_submissions')->where('id',3)->sole();self::assertSame($before->id,$after->id);self::assertSame($before->analysis_text,$after->analysis_text);self::assertSame($before->recommend_pick,$after->recommend_pick);self::assertSame(8,$after->submitted_analyst_id);
        self::assertSame(0,DB::table('ppb_evaluation_attendance')->count());Http::assertNothingSent();
    }
    public function test_d19_clear_pick_and_bonus_deletes_their_submissions_and_never_attendance():void
    {
        $this->prepare();DB::table('ppb_assignments')->insert(['id'=>4,'game_id'=>1,'kind'=>'bonus','slot_no'=>1,'status'=>'active','original_analyst_id'=>8,'current_analyst_id'=>8]);
        DB::table('ppb_submissions')->insert(['id'=>4,'assignment_id'=>4,'game_id'=>1,'kind'=>'bonus','analysis_text'=>'BONUS']);
        DB::table('ppb_evaluation_attendance')->insert(['game_id'=>1,'subject_type'=>'v2','subject_id'=>7,'attendance_status'=>2]);$attendance=DB::table('ppb_evaluation_attendance')->get()->toJson();
        app(ScheduleManager::class)->update(PpbGame::find(1),['month_key'=>'2026-12','game_type'=>1],['short'=>[],'bonus'=>null,'long'=>7]);
        self::assertSame(0,DB::table('ppb_submissions')->whereIn('id',[3,4])->count());self::assertSame(0,DB::table('ppb_assignments')->whereIn('id',[3,4])->count());self::assertSame($attendance,DB::table('ppb_evaluation_attendance')->get()->toJson());
    }
    public static function deleteResults():array{return [['ok'],['false'],['http'],['exception'],['flag_off']];}
    #[DataProvider('deleteResults')]
    public function test_d20_deletes_all_manuscripts_assignments_and_game_compacts_only_same_scope_ignoring_wp_result(string $result):void
    {
        $this->prepare();$this->published();$this->staff();
        if($result==='flag_off')config(['ppb_line.wp_delete_enabled'=>false]);
        $attempts = [];
        Http::swap((new Factory)->preventStrayRequests()->fake(function($r)use($result,&$attempts){
            // Assert outside the callback: the best-effort caller catches all throwables.
            $attempts[] = [DB::transactionLevel(), PpbGame::find(1), $r->data()];
            if($result==='exception')throw new \Illuminate\Http\Client\ConnectionException('synthetic');
            return Http::response(['ok'=>$result==='ok'],$result==='http'?500:200);
        }));
        foreach([[2,'2026-12',1,2],[3,'2026-12',2,2],[4,'2027-01',1,2]] as [$id,$month,$type,$num])DB::table('ppb_games')->insert(['id'=>$id,'month_key'=>$month,'game_type'=>$type,'game_number'=>$num,'active_number'=>$num,'status'=>'scheduled']);
        $revision = ScheduleVersion::roster(PpbGame::findOrFail(1));
        DB::table('ppb_submissions')->where('id', 3)->update(['analysis_text'=>'刪場確認期間自動存稿','updated_at'=>now()]);
        $this->deleteJson('https://v2.csdatw.xyz/admin/games/1',['revision_token'=>$revision])->assertRedirect();
        self::assertNull(PpbGame::find(1));foreach(['ppb_assignments','ppb_submissions','ppb_publications','ppb_line_manuscript_states'] as $table)self::assertSame(0,DB::table($table)->count(),$table);
        self::assertSame(1,PpbGame::find(2)->game_number);self::assertSame(2,PpbGame::find(3)->game_number);self::assertSame(2,PpbGame::find(4)->game_number);
        self::assertSame(1,DB::table('ppb_schedule_events')->where('event','game.deleted')->count());self::assertSame($result==='flag_off' ? [] : [[0, null, ['post_id'=>123,'force'=>true]]], $attempts);
        if($result==='flag_off')Http::assertNothingSent();elseif($result!=='exception')Http::assertSentCount(1);
    }
    private function seedHistory(): void
    {
        Schema::create('ppb_legacy_wp_articles', function ($table) {
            $table->integer('source_pick_id')->primary();
            $table->integer('game_id');
        });
        foreach ([1, 2] as $game) {
            $row = ['source_pick_id' => 100 + $game, 'game_id' => $game];
            DB::table('ppb_legacy_wp_articles')->insert($row);
            DB::table('ppb_legacy_pick_contents')->insert($row + ['kind' => 'long']);
        }
        DB::table('ppb_assignments')->insert(['id'=>10, 'game_id'=>2, 'kind'=>'long', 'status'=>'active']);
        foreach ([['assignment',1,1], ['assignment',1,2], ['assignment',3,1], ['standalone',1,1], ['assignment',10,1]] as [$type,$id,$version]) {
            DB::table('ppb_manuscript_versions')->insert([
                'subject_type'=>$type, 'subject_id'=>$id, 'version_no'=>$version, 'analyst_id'=>7,
                'kind'=>$type === 'standalone' ? 'standalone' : ($id === 3 ? 'pick' : 'long'),
                'source'=>'liff', 'raw_text'=>'fixture', 'raw_sha256'=>hash('sha256','fixture'), 'created_at'=>now(),
            ]);
        }
    }

    public function test_delete_cleans_only_the_games_history_and_preserves_standalone_with_same_id(): void
    {
        $this->prepare();
        $this->staff();
        $this->finalDecisionRelations();
        $this->seedHistory();
        $this->deleteJson('https://v2.csdatw.xyz/admin/games/1', ['revision_token'=>ScheduleVersion::game(PpbGame::find(1))])->assertRedirect();
        foreach (['ppb_legacy_pick_contents', 'ppb_legacy_wp_articles'] as $table) {
            self::assertSame([2], DB::table($table)->pluck('game_id')->all());
        }
        self::assertSame(['standalone'=>1, 'assignment'=>10], DB::table('ppb_manuscript_versions')
            ->orderBy('id')->pluck('subject_id','subject_type')->all());
        $this->assertDatabaseCount('ppb_manuscript_versions', 2);
        Http::assertNothingSent();
    }

    public function test_stale_revision_and_late_conflict_never_send_wp_delete_and_restore_history(): void
    {
        $this->prepare();
        $this->staff();
        $this->published();
        $this->finalDecisionRelations();
        $this->seedHistory();
        Http::fake();
        $url = 'https://v2.csdatw.xyz/admin/games/1';
        $stale = ScheduleVersion::game(PpbGame::find(1));
        DB::table('ppb_games')->where('id', 1)->update(['play_value'=>'changed']);
        $this->deleteJson($url, ['revision_token'=>$stale])->assertConflict();
        Http::assertNothingSent();

        // Force a second conflict after the dependent deletes, just before the game DELETE.
        PpbGame::deleting(static fn () => abort(409));
        $this->deleteJson($url, ['revision_token'=>ScheduleVersion::game(PpbGame::find(1))])->assertConflict();
        Http::assertNothingSent();
        self::assertNotNull(PpbGame::find(1));
        $this->assertDatabaseCount('ppb_manuscript_versions', 5);
        $this->assertDatabaseCount('ppb_legacy_pick_contents', 2);
        $this->assertDatabaseCount('ppb_legacy_wp_articles', 2);
        $this->assertDatabaseHas('ppb_line_manuscript_states', ['assignment_id'=>1, 'wp_post_id'=>123]);
    }

    public function test_wp_delete_is_discarded_if_an_outer_transaction_rolls_back(): void
    {
        $this->prepare();
        $this->staff();
        $this->published();
        Http::fake();
        DB::beginTransaction();
        try {
            $this->deleteJson('https://v2.csdatw.xyz/admin/games/1', [
                'revision_token' => ScheduleVersion::game(PpbGame::find(1)),
            ])->assertRedirect();
            self::assertNull(PpbGame::find(1));
            Http::assertNothingSent();
        } finally {
            DB::rollBack();
        }
        self::assertNotNull(PpbGame::find(1));
        Http::assertNothingSent();
    }

    public static function protectedRefs():array{return [['cancelled'],['score'],['orphan_score'],['foreign_waiver']];}
    #[DataProvider('protectedRefs')]
    public function test_d20_undecided_relations_and_cancelled_games_fail_before_wp_with_clear_reason(string $case):void
    {
        $this->prepare();$this->published();$this->staff();
        if($case==='foreign_waiver'){
            DB::table('ppb_games')->insert(['id'=>2,'month_key'=>'2026-12','game_type'=>1,'status'=>'scheduled']);
            DB::table('ppb_evaluation_attendance')->insert(['game_id'=>2,'subject_type'=>'v2','subject_id'=>7,'attendance_status'=>null,'waived_submission_id'=>1]);
        }
        if($case==='cancelled')DB::table('ppb_games')->where('id',1)->update(['status'=>'cancelled']);
        if(in_array($case,['score','orphan_score'])){
            if($case==='orphan_score')DB::table('ppb_submissions')->insert(['id'=>9,'game_id'=>1,'assignment_id'=>null,'kind'=>'pick']);
            Schema::create('ppb_fixture_score_refs',function($t){$t->id();$t->foreignId('submission_id')->constrained('ppb_submissions')->restrictOnDelete();});DB::table('ppb_fixture_score_refs')->insert(['submission_id'=>$case==='orphan_score'?9:1]);
        }
        $before=$this->businessSnapshot();$this->deleteJson('https://v2.csdatw.xyz/admin/games/1',['revision_token'=>ScheduleVersion::game(PpbGame::find(1))])->assertUnprocessable()->assertJsonValidationErrors('schedule');
        self::assertSame($before,$this->businessSnapshot());self::assertNotNull(PpbGame::find(1));Http::assertNothingSent();
    }
    #[DataProvider('deleteResults')]
    public function test_d19_admin_clear_long_deletes_locally_even_when_wp_fails_or_flag_is_off(string $result):void
    {
        $this->prepare();$this->published();$this->staff();DB::table('ppb_games')->where('id',1)->update(['play_value'=>'2.5']);config(['ppb_line.long_number_swap_enabled'=>true]);if($result==='flag_off')config(['ppb_line.wp_delete_enabled'=>false]);
        Http::swap((new Factory)->preventStrayRequests()->fake(function($r)use($result){if($result==='exception')throw new \Illuminate\Http\Client\ConnectionException('synthetic');return Http::response(['ok'=>$result==='ok'],$result==='http'?500:200);}));
        $this->putJson('https://v2.csdatw.xyz/admin/games/1',['revision_token'=>ScheduleVersion::game(PpbGame::find(1)),'play_type'=>1,'play_value'=>'2.5','market_type'=>1,'lottery_no'=>null,'long_id'=>''])->assertRedirect();
        self::assertSame(0,DB::table('ppb_assignments')->where('kind','long')->count());self::assertSame(0,DB::table('ppb_submissions')->where('kind','long')->count());self::assertSame(0,DB::table('ppb_evaluation_attendance')->count());
        if($result==='flag_off')Http::assertNothingSent();elseif($result!=='exception')Http::assertSentCount(1);
    }
    public static function slotReferences():array{return [['waiver'],['score']];}
    #[DataProvider('slotReferences')]
    public function test_d19_clearing_referenced_manuscripts_is_rejected_without_touching_wp_or_attendance(string $case):void
    {
        $this->prepare();$this->published();$this->staff();
        if($case==='waiver')DB::table('ppb_evaluation_attendance')->insert(['game_id'=>1,'subject_type'=>'v2','subject_id'=>7,'waived_submission_id'=>1]);
        else {Schema::create('ppb_fixture_score_refs',function($t){$t->id();$t->foreignId('submission_id')->constrained('ppb_submissions')->restrictOnDelete();});DB::table('ppb_fixture_score_refs')->insert(['submission_id'=>1]);}
        $before=$this->businessSnapshot();$attendance=DB::table('ppb_evaluation_attendance')->get()->toJson();
        $this->putJson('https://v2.csdatw.xyz/admin/games/1',['revision_token'=>ScheduleVersion::game(PpbGame::find(1)),'play_type'=>1,'play_value'=>'2.5','market_type'=>1,'lottery_no'=>null,'long_id'=>''])->assertUnprocessable()->assertJsonValidationErrors('schedule');
        self::assertSame($before,$this->businessSnapshot());self::assertSame($attendance,DB::table('ppb_evaluation_attendance')->get()->toJson());Http::assertNothingSent();
    }
    private function expert():void
    {
        config(['ppb_line.wp_publish_enabled'=>true,'ppb_line.wp_expert_rest_base'=>'expert']);
        DB::table('ppb_game_expert_publications')->insert(['game_id'=>1,'wp_site'=>'https://csdatw.com','wp_expert_id'=>321,'status'=>'published']);
        Http::swap((new Factory)->preventStrayRequests()->fake(fn($r)=>Http::response(['ok'=>false],200)));
    }
    public function test_d19_clear_long_keeps_existing_expert_id_and_republishes_even_if_wp_deletion_fails():void
    {
        $this->prepare();$this->published();$this->staff();$this->expert();
        $this->putJson('https://v2.csdatw.xyz/admin/games/1',['revision_token'=>ScheduleVersion::game(PpbGame::find(1)),'play_type'=>1,'play_value'=>'2.5','market_type'=>1,'long_id'=>''])->assertRedirect();
        Http::assertSent(fn($r)=>str_ends_with($r->url(),'/yl/v1/delete-post')&&$r['post_id']===123);
        Http::assertSent(fn($r)=>$r->method()==='PUT'&&str_ends_with($r->url(),'/wp/v2/expert/321'));
        Http::assertSent(fn($r)=>str_ends_with($r->url(),'/acf/v3/expert/321')&&$r['fields']['有長文']===0);Http::assertSentCount(3);
        self::assertSame(321,DB::table('ppb_game_expert_publications')->sole()->wp_expert_id);
    }
    public function test_d19_admin_reassignment_keeps_text_and_republishes_the_existing_expert():void
    {
        $this->prepare();$this->published();$this->staff();$this->expert();        $before=DB::table('ppb_submissions')->where('id',3)->sole();
        $this->putJson('https://v2.csdatw.xyz/admin/games/1',['revision_token'=>ScheduleVersion::game(PpbGame::find(1)),'play_type'=>1,'play_value'=>'2.5','market_type'=>1,'short'=>[3=>8]])->assertRedirect();
        $after=DB::table('ppb_submissions')->where('id',3)->sole();self::assertSame(8,$after->submitted_analyst_id);self::assertSame($before->analysis_text,$after->analysis_text);self::assertSame($before->recommend_pick,$after->recommend_pick);
        Http::assertSent(fn($r)=>$r->method()==='PUT'&&str_ends_with($r->url(),'/expert/321'));
        Http::assertSent(fn($r)=>str_ends_with($r->url(),'/acf/v3/expert/321'));Http::assertSentCount(2);
        self::assertSame(0,DB::table('ppb_evaluation_attendance')->count());
    }
    public function test_verified_d19_full_form_closes_offer_but_preserves_raw_text_and_scores_on_reassignment():void
    {
        $this->prepare();$this->published();$this->staff();        DB::table('ppb_line_manuscript_states')->insert(['assignment_id'=>3,'open_substitute'=>true,'score_typos'=>17,'score_tone'=>6,'content_sha256'=>str_repeat('a',64)]);
        $state=DB::table('ppb_line_manuscript_states')->where('assignment_id',3)->sole();
        $rec=' 推薦 <&> ';$body=" \r\n第一段\n\n第二段 ";DB::table('ppb_submissions')->where('id',3)->update(['recommend_pick'=>$rec,'analysis_text'=>$body]);
        $this->putJson('https://v2.csdatw.xyz/admin/games/1',['revision_token'=>ScheduleVersion::game(PpbGame::find(1)),'play_type'=>1,'play_value'=>'2.5','market_type'=>1,'short'=>[3=>8],'recommend_pick3'=>$rec,'short_analysis3'=>$body])->assertRedirect();
        $after=DB::table('ppb_submissions')->where('id',3)->sole();self::assertSame(8,$after->submitted_analyst_id);self::assertSame($rec,$after->recommend_pick);self::assertSame($body,$after->analysis_text);
        $state->open_substitute = 0;
        $state->updated_at = now()->toDateTimeString();
        self::assertSame((array)$state,(array)DB::table('ppb_line_manuscript_states')->where('assignment_id',3)->sole());Http::assertNothingSent();
    }

    public function test_published_swap_uses_two_phases_and_keeps_each_manuscript_on_its_seat(): void
    {
        $this->prepare();
        $this->published();
        $this->staff();
        DB::statement('CREATE UNIQUE INDEX ppb_assign_unique_origin ON ppb_assignments(game_id, original_analyst_id, kind)');
        DB::table('ppb_assignments')->insert(['id'=>4,'game_id'=>1,'kind'=>'pick','slot_no'=>4,
            'current_analyst_id'=>8,'original_analyst_id'=>8,'status'=>'active']);
        DB::table('ppb_submissions')->insert(['id'=>4,'assignment_id'=>4,'game_id'=>1,'kind'=>'pick',
            'submitted_analyst_id'=>8,'status'=>'submitted','analysis_text'=>'第四席']);
        $update = fn ($short) => $this->putJson('https://v2.csdatw.xyz/admin/games/1', [
            'revision_token'=>ScheduleVersion::game(PpbGame::findOrFail(1)), 'play_type'=>1, 'play_value'=>'2.5', 'market_type'=>1, 'short'=>$short,
        ]);
        $update([3=>8,4=>7])->assertRedirect();
        $update([3=>7])->assertUnprocessable();
        foreach ([3=>8,4=>7] as $seat=>$id) {
            $this->assertDatabaseHas('ppb_assignments',['id'=>$seat,'kind'=>'pick','current_analyst_id'=>$id,'original_analyst_id'=>$id]);
            $this->assertDatabaseHas('ppb_submissions',['assignment_id'=>$seat,'submitted_analyst_id'=>$id,
                'analysis_text'=>$seat===3?'PRIVATE_7':'第四席']);
        }
        Http::assertNothingSent();
    }

    private function finalDecisionRelations():void
    {
        // Real restrict FKs prove attendance is removed before its waived manuscript.
        Schema::drop('ppb_evaluation_attendance');
        Schema::create('ppb_evaluation_attendance',function($t){
            $t->id();$t->foreignId('game_id')->constrained('ppb_games')->restrictOnDelete();
            $t->string('subject_type');$t->unsignedBigInteger('subject_id');$t->integer('attendance_status')->nullable();
            $t->foreignId('waived_submission_id')->nullable()->constrained('ppb_submissions')->restrictOnDelete();
        });
        foreach([[2,'2026-12',1,2],[3,'2026-12',2,2],[4,'2027-01',1,2]] as [$id,$month,$type,$num])
            DB::table('ppb_games')->insert(['id'=>$id,'month_key'=>$month,'game_type'=>$type,'game_number'=>$num,'active_number'=>$num,'status'=>'scheduled']);
        foreach([1,2] as $id)DB::table('ppb_game_expert_publications')->insert(['game_id'=>$id,'wp_site'=>'https://csdatw.com','wp_expert_id'=>320+$id,'status'=>'published']);
        foreach([[1,7,1,null],[1,8,2,null],[1,9,null,1],[2,7,2,null]] as [$game,$subject,$status,$waiver])
            DB::table('ppb_evaluation_attendance')->insert(['game_id'=>$game,'subject_type'=>'v2','subject_id'=>$subject,'attendance_status'=>$status,'waived_submission_id'=>$waiver]);
    }
    public function test_final_d20_deletes_expert_attendance_and_waiver_without_wp_and_compacts_same_month_type_only():void
    {
        $this->prepare();$this->staff();$this->finalDecisionRelations();
        config(['ppb_line.wp_publish_enabled'=>true]);
        $foreignExpert=(array)DB::table('ppb_game_expert_publications')->where('game_id',2)->sole();
        $foreignAttendance=(array)DB::table('ppb_evaluation_attendance')->where('game_id',2)->sole();
        $this->deleteJson('https://v2.csdatw.xyz/admin/games/1',['revision_token'=>ScheduleVersion::game(PpbGame::find(1))])->assertRedirect();
        foreach(['ppb_games','ppb_assignments','ppb_submissions','ppb_game_expert_publications','ppb_evaluation_attendance'] as $table)
            self::assertSame(0,DB::table($table)->where($table==='ppb_games'?'id':'game_id',1)->count(),$table);
        self::assertSame($foreignExpert,(array)DB::table('ppb_game_expert_publications')->where('game_id',2)->sole());
        self::assertSame($foreignAttendance,(array)DB::table('ppb_evaluation_attendance')->where('game_id',2)->sole());
        self::assertSame(1,PpbGame::find(2)->game_number);
        self::assertSame(2,PpbGame::find(3)->game_number);self::assertSame(2,PpbGame::find(4)->game_number);
        self::assertSame(2,PpbGame::find(4)->active_number);Http::assertNothingSent();
    }
    public function test_final_d20_expert_attendance_and_manuscripts_all_roll_back_on_game_delete_failure():void
    {
        $this->prepare();$this->finalDecisionRelations();
        $tables=['ppb_games','ppb_assignments','ppb_submissions','ppb_game_expert_publications','ppb_evaluation_attendance','ppb_schedule_events'];
        $before=[];foreach($tables as $table)$before[$table]=DB::table($table)->orderBy('id')->get()->toJson();
        // A real restrict FK fails after dependent cleanup, proving the existing transaction restores all rows.
        Schema::create('ppb_fixture_game_refs',function($t){$t->id();$t->foreignId('game_id')->constrained('ppb_games')->restrictOnDelete();});
        DB::table('ppb_fixture_game_refs')->insert(['game_id'=>1]);
        try{app(ScheduleManager::class)->delete(PpbGame::find(1));self::fail('Restrict FK ignored');}
        catch(\Illuminate\Database\QueryException $expected){self::assertStringContainsString('FOREIGN KEY',$expected->getMessage());}
        foreach($tables as $table)self::assertSame($before[$table],DB::table($table)->orderBy('id')->get()->toJson(),$table);
        Http::assertNothingSent();
    }


    public static function uploadChannels(): array
    {
        return [['liff'], ['workbench'], ['line_dm']];
    }

    #[DataProvider('uploadChannels')]
    public function test_old_edit_form_cannot_overwrite_a_new_submission(string $channel): void
    {
        $this->prepare();
        $this->staff();
        DB::table('ppb_games')->update(['starts_at'=>now('UTC')->addHours(2)]);
        $this->published();
        config(['ppb_line.mode'=>'test','ppb_line.provider_id'=>'100','ppb_line.channel_id'=>'101']);
        $url = 'https://v2.csdatw.xyz/admin/games/1';
        $page = $this->get($url.'/edit?modal=1')->assertOk();
        self::assertSame(1, preg_match('/name="revision_token" value="([a-f0-9]{64})"/', $page->getContent(), $matches));
        $data = ['short_analysis'=>'最新分析', 'recommend_pick'=>'最新推薦'];
        $response = match ($channel) {
            'liff' => $this->sendManuscript(3, false, $data),
            'workbench' => $this->postJson('https://v2.csdatw.xyz/liff/upload/autosave',
                $data + ['pick_id'=>3, 'revision_token'=>$this->token(3)]),
            'line_dm' => $this->sendMessageManuscript(3, false, $data),
        };
        $response->assertOk();
        $before = DB::table('ppb_submissions')->where('id', 3)->sole();
        self::assertSame('最新分析', $before->analysis_text);
        self::assertSame('最新推薦', $before->recommend_pick);
        $this->putJson($url, ['revision_token'=>$matches[1], 'play_type'=>1, 'play_value'=>'2.5',
            'market_type'=>1, 'short'=>[3=>7], 'recommend_pick3'=>'original', 'short_analysis3'=>'PRIVATE_7'])->assertConflict();
        self::assertEquals($before, DB::table('ppb_submissions')->where('id', 3)->sole());
        Http::assertNothingSent();
    }

    public static function unresolvedPublications(): array
    {
        return [['long','processing'], ['long','uncertain'], ['expert','processing'], ['expert','uncertain']];
    }

    #[DataProvider('unresolvedPublications')]
    public function test_delete_refuses_unresolved_publications(string $kind, string $status): void
    {
        $this->prepare();
        $this->staff();
        $this->published();
        $token = ScheduleVersion::game(PpbGame::find(1));
        if ($kind === 'long') {
            DB::table('ppb_line_manuscript_states')->where('assignment_id', 1)->update(['wp_status'=>$status]);
        } else {
            DB::table('ppb_game_expert_publications')->insert(['game_id'=>1, 'wp_site'=>'https://csdatw.com', 'status'=>$status]);
        }
        $tables = ['ppb_games','ppb_assignments','ppb_submissions','ppb_line_manuscript_states','ppb_game_expert_publications','ppb_publications'];
        $snapshot = fn () => array_map(fn ($table) => DB::table($table)->get()->toJson(), $tables);
        $before = $snapshot();
        $this->deleteJson('https://v2.csdatw.xyz/admin/games/1', ['revision_token'=>$token])
            ->assertUnprocessable()->assertJsonPath('errors.schedule.0', $status === 'processing'
                ? '目前有官網發布作業進行中，請稍後再試。' : '官網發布結果尚待核對，請先完成對帳再刪除賽事。');
        self::assertSame($before, $snapshot());
        Http::assertNothingSent();
    }

    public function test_orphaned_requests_and_unverified_publications_independently_block_deletion(): void
    {
        $this->prepare();
        $this->staff();
        $token = ScheduleVersion::game(PpbGame::findOrFail(1));
        $delete = fn () => $this->deleteJson('https://v2.csdatw.xyz/admin/games/1', ['revision_token'=>$token]);
        DB::table('ppb_line_manuscript_states')->insert(['assignment_id'=>1, 'wp_status'=>'pending', 'wp_request_id'=>'lost']);
        $delete()->assertUnprocessable()->assertJsonValidationErrors('schedule');
        DB::table('ppb_line_manuscript_states')->update(['wp_request_id'=>null]);
        DB::table('ppb_publications')->insert(['game_id'=>1, 'wp_site'=>'https://csdatw.com',
            'wp_post_id'=>'line-lost', 'status'=>'uploading']);
        $delete()->assertUnprocessable()->assertJsonValidationErrors('schedule');
        DB::table('ppb_publications')->update(['status'=>'published']);
        $delete()->assertUnprocessable()->assertJsonValidationErrors('schedule');
        DB::table('ppb_publications')->update(['status'=>'failed']);
        DB::table('ppb_line_manuscript_states')->update(['wp_request_id'=>'lost', 'wp_status'=>'idle']);
        $delete()->assertRedirect();
        $this->assertDatabaseMissing('ppb_games', ['id'=>1]);
        Http::assertNothingSent();
    }

    public function test_game_expert_lock_blocks_metadata_reassignment_and_manuscript_changes(): void
    {
        $this->prepare();
        $this->staff();
        $game = PpbGame::findOrFail(1);
        $token = ScheduleVersion::game($game);
        DB::table('ppb_game_expert_publications')->insert(['game_id'=>1, 'wp_site'=>'https://csdatw.com', 'status'=>'processing']);
        foreach (['processing', 'uncertain'] as $status) {
            DB::table('ppb_game_expert_publications')->update(['status'=>$status]);
            self::assertTrue($game->hasUnresolvedWp());
            $this->putJson('https://v2.csdatw.xyz/admin/games/1', [
                'revision_token'=>$token, 'play_type'=>1, 'play_value'=>'2.5', 'market_type'=>1,
                'short'=>[3=>8], 'recommend_pick3'=>'新推薦', 'short_analysis3'=>'新分析',
            ])->assertUnprocessable()->assertJsonValidationErrors('schedule');
            self::assertSame($token, ScheduleVersion::game($game->fresh()));
        }
        Http::assertNothingSent();
    }

    public function test_metadata_only_edit_preserves_scored_submission_and_unlinked_import(): void
    {
        $this->prepare();
        $this->staff();
        $this->published();
        DB::table('ppb_submissions')->where('id', 3)->update(['status'=>'submitted', 'updated_at'=>now()->subHour()]);
        DB::table('ppb_line_manuscript_states')->insert(['assignment_id'=>3, 'score_typos'=>20, 'score_tone'=>10,
            'content_sha256'=>hash('sha256', 'PRIVATE_7')]);
        DB::table('ppb_assignments')->insert(['id'=>4, 'game_id'=>1, 'kind'=>'bonus', 'slot_no'=>1, 'status'=>'active',
            'current_analyst_id'=>8, 'original_analyst_id'=>8]);
        DB::table('ppb_submissions')->insert(['id'=>4, 'game_id'=>1, 'submitted_analyst_id'=>8,
            'kind'=>'bonus', 'legacy_source_pick_id'=>40, 'status'=>'legacy_imported']);
        DB::table('ppb_legacy_pick_contents')->insert(['source_pick_id'=>40, 'game_id'=>1, 'kind'=>'bonus',
            'recommend_pick'=>"推薦\n內容", 'short_analysis'=>'原文']);
        $before = DB::table('ppb_submissions')->orderBy('id')->get();
        $scores = DB::table('ppb_line_manuscript_states')->orderBy('assignment_id')->get();
        $this->putJson('https://v2.csdatw.xyz/admin/games/1', [
            'revision_token'=>ScheduleVersion::game(PpbGame::find(1)), 'play_type'=>1, 'play_value'=>'2.5',
            'market_type'=>1, 'recommend_pick3'=>'original', 'short_analysis3'=>'PRIVATE_7',
            'recommend_pickb'=>'推薦內容', 'short_analysisb'=>'原文',
        ])->assertRedirect();
        self::assertSame('2.5', PpbGame::find(1)->play_value);
        self::assertEquals($before, DB::table('ppb_submissions')->orderBy('id')->get());
        self::assertEquals($scores, DB::table('ppb_line_manuscript_states')->orderBy('assignment_id')->get());
        Http::assertNothingSent();
    }

    private function unlinkedPick(): void
    {
        $this->prepare();
        DB::table('ppb_submissions')->where('id',3)->update(['assignment_id'=>null,'status'=>'legacy_imported','legacy_source_pick_id'=>30]);
        DB::table('ppb_legacy_pick_contents')->insert(['source_pick_id'=>30,'game_id'=>1,'kind'=>'pick',
            'recommend_pick'=>'歷史推薦','short_analysis'=>'歷史稿']);
    }

    public function test_expert_binds_unique_legacy_manuscript_before_reading_content(): void
    {
        $this->unlinkedPick();
        $rows = app(\App\Services\Ppb\Line\ExpertPublisher::class)->picks(PpbGame::find(1));
        self::assertSame('歷史推薦',collect($rows)->firstWhere('id',3)->recommend_pick);
        $this->assertDatabaseHas('ppb_submissions',['id'=>3,'assignment_id'=>null]);
        $this->expert();
        app(\App\Services\Ppb\Line\ExpertPublisher::class)->publish(PpbGame::find(1));
        $this->assertDatabaseHas('ppb_submissions',['id'=>3,'assignment_id'=>3]);
    }

    public function test_reassignment_binds_before_author_changes_and_preserves_original_source(): void
    {
        $this->unlinkedPick();
        app(ScheduleManager::class)->update(PpbGame::find(1),['month_key'=>'2026-12','game_type'=>1],['short'=>[3=>8],'long'=>7]);
        $this->assertDatabaseHas('ppb_submissions',['id'=>3,'assignment_id'=>3,'submitted_analyst_id'=>8]);
        $this->assertDatabaseHas('ppb_line_manuscript_states',['assignment_id'=>3,'source_analyst_id'=>7,'legacy_source_pick_id'=>30]);
    }

    public function test_disabling_long_article_removes_duty_and_preserves_manuscript(): void
    {
        $this->prepare();
        $before = DB::table('ppb_submissions')->where('kind','long')->get();
        app(ScheduleManager::class)->update(PpbGame::find(1),['month_key'=>'2026-12','game_type'=>1,'has_long_article'=>false],['short'=>[3=>7]]);
        $portal = app(\App\Services\Ppb\Line\AnalystPortal::class);
        self::assertSame([], $portal->picks(8,'2026-12','longtext'));
        self::assertSame([], $portal->messagePicks(8,'long'));
        self::assertSame(0,app(\App\Services\Ppb\Line\AnalystWorkbench::class)->page(8,1)['total']);
        $seat = \App\Models\PpbAssignment::findOrFail(2);
        self::assertFalse($portal->accessible($seat,8,'long'));
        self::assertFalse(app(\App\Services\Ppb\Line\SubmissionDeadline::class)->missing($seat));
        self::assertEquals($before, DB::table('ppb_submissions')->where('kind','long')->get());
        Http::assertNothingSent();
    }
}
