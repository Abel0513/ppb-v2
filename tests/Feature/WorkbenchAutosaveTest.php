<?php
namespace Tests\Feature;
use Illuminate\Support\Facades\{DB,Http};
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

class WorkbenchAutosaveTest extends TestCase
{
    use LineBusinessFixture;
    private function save(array $extra=[]){return $this->postJson('https://v2.csdatw.xyz/liff/upload/autosave',$extra+['revision_token'=>$this->token(3),'pick_id'=>3,'recommend_pick'=>' 推薦 ','short_analysis'=>" \n第一段\n\n第二段 \n"]);}
    public function test_long_publication_after_open_does_not_block_autosave_or_confirmation(): void
    {
        $this->businessDatabase();
        $pick = $this->get('https://v2.csdatw.xyz/liff/upload')->assertOk()->viewData('picks')[0];
        DB::table('ppb_games')->where('id', 1)->update(['wp_locked_at'=>now(), 'updated_at'=>now()]);
        $saved = $this->save(['revision_token'=>$pick['revision_token']])->assertOk()->json();
        $this->sendManuscript(3, false, ['revision_token'=>$saved['revision_token']])->assertOk();
        $this->assertDatabaseHas('ppb_submissions', ['assignment_id'=>3, 'analysis_text'=>'本人短文', 'recommend_pick'=>'推大分']);
        Http::assertNothingSent();
    }

    public function test_retry_requires_unchanged_text_and_assignment_context(): void
    {
        $this->businessDatabase();
        $pick = $this->get('https://v2.csdatw.xyz/liff/upload')->assertOk()->viewData('picks')[0];
        $tokens = array_intersect_key($pick, array_flip(['revision_token','retry_token']));
        DB::table('ppb_submissions')->where('id', 3)->update(['updated_at'=>now()]);
        $next = $this->save($tokens)->assertConflict()->assertJsonStructure(['retry_revision_token'])->json('retry_revision_token');
        self::assertSame($this->token(3), $next);
        $tokens['revision_token'] = $next;
        $saved = $this->save($tokens)->assertOk()->json();
        DB::table('ppb_games')->update(['home_team'=>'更正主隊']);
        $this->save($saved)->assertConflict()->assertJsonMissingPath('retry_revision_token');
        DB::table('ppb_games')->update(['home_team'=>'H']);
        DB::table('ppb_submissions')->where('id', 3)->update(['analysis_text'=>'後台改稿']);
        $this->save($saved)->assertConflict()->assertJsonMissingPath('retry_revision_token');
        $this->assertDatabaseHas('ppb_submissions', ['id'=>3,'analysis_text'=>'後台改稿']);
    }

    public function test_number_only_change_preserves_revision_but_game_and_admin_edits_still_conflict(): void
    {
        $this->businessDatabase();
        $revision = $this->token(3);
        DB::table('ppb_games')->where('id', 1)->update(['notes' => '{"lottery_no":"364"}', 'updated_at' => now()]);
        $saved = $this->save(['revision_token' => $revision])->assertOk()->json('revision_token');
        DB::table('ppb_games')->where('id', 1)->update(['home_team' => '更正主隊']);
        $this->save(['revision_token' => $saved])->assertConflict();

        $fresh = $this->token(3);
        DB::table('ppb_submissions')->where('assignment_id', 3)->update(['analysis_text' => '後台更正']);
        $this->save(['revision_token' => $fresh])->assertConflict();
        self::assertSame('後台更正', DB::table('ppb_submissions')->where('assignment_id', 3)->value('analysis_text'));
    }

    public function test_d18_writes_both_official_fields_before_kickoff_and_scores_only_nonblank_body_changes():void
    {
        $this->businessDatabase();DB::table('ppb_games')->where('id',1)->update(['starts_at'=>now('UTC')->addHours(2),'recommended_at'=>now('UTC')->addHour(),'wp_locked_at'=>now()]);
        DB::table('ppb_manuscript_drafts')->insert(['assignment_id'=>3,'analyst_id'=>7,'draft_seq'=>1,'base_revision'=>$this->token(3),'body'=>'舊草稿不可蓋回正式稿']);
        config(['ppb_line.gpt_scoring_enabled'=>true,'ppb_line.gpt_adjustment_enabled'=>true,'ppb_line.wp_publish_enabled'=>true]);
        $this->mock(\App\Services\Ppb\Line\LineManuscriptEffects::class,function($mock){$mock->shouldReceive('run')->once()->with(3, 'short')->andReturn(null);$mock->shouldNotReceive('renderInput');});
        $this->mock(\App\Services\Ppb\Line\ExpertPublisher::class,function($mock){$mock->shouldNotReceive('publish');$mock->shouldNotReceive('republishExisting');});
        $beforeEvents=DB::table('ppb_schedule_events')->get()->toJson();$response=$this->save()->assertOk()->assertJsonPath('saved',true);
        $row=DB::table('ppb_submissions')->where('id',3)->sole();self::assertSame('推薦',$row->recommend_pick);self::assertSame("第一段\n\n第二段",$row->analysis_text);self::assertSame('submitted',$row->status);
        self::assertSame($this->token(3),$response->json('revision_token'));
        $this->save(['recommend_pick'=>'  ','short_analysis'=>null])->assertOk();$row=DB::table('ppb_submissions')->where('id',3)->sole();self::assertSame('',$row->recommend_pick);self::assertSame('',$row->analysis_text);
        foreach(['ppb_manuscript_drafts','ppb_evaluation_attendance','ppb_game_expert_publications','ppb_manuscript_versions'] as $table)self::assertSame(0,DB::table($table)->count(),$table);
        self::assertSame($beforeEvents,DB::table('ppb_schedule_events')->get()->toJson());Http::assertNothingSent();
        DB::table('ppb_games')->where('id',1)->update(['starts_at'=>now('UTC')]);
        $this->save(['short_analysis'=>null,'recommend_pick'=>'開賽後推薦'])->assertOk();
        $this->assertDatabaseHas('ppb_submissions',['assignment_id'=>3,'recommend_pick'=>'開賽後推薦']);
    }
    public function test_d18_rejects_non_owner_inactive_forged_identity_and_missing_session():void
    {
        $this->businessDatabase();DB::table('ppb_games')->update(['starts_at'=>now('UTC')->addHours(2)]);$before=$this->businessSnapshot();
        $this->save(['pick_id'=>2])->assertNotFound();$this->save(['analyst_id'=>8])->assertUnprocessable();
        DB::table('ppb_assignments')->where('id',3)->update(['status'=>'cancelled']);$this->save()->assertNotFound();
        $this->withSession(['ppb_line_identity'=>null]);$this->save()->assertForbidden();self::assertSame($before,$this->businessSnapshot());Http::assertNothingSent();
    }
    public function test_d18_page_uses_per_assignment_800ms_timers_and_exact_save_statuses():void
    {
        $this->businessDatabase();DB::table('ppb_games')->update(['starts_at'=>now('UTC')->addHours(2)]);$page=$this->get('https://v2.csdatw.xyz/liff/upload')->assertOk();
        foreach(['AUTOSAVE_DEBOUNCE_MS=800','autosaveTimers=new Map()','autosaveTimers.get(selected)','autosaveTimers.set(selected','儲存中...','✓ 已儲存','✗ '] as $text)$page->assertSee($text,false);
        self::assertStringContainsString('/liff/upload/autosave',str_replace('\\/','/',$page->getContent()));$page->assertDontSee('已自動儲存草稿',false);$page->assertSee('recommend_pick:rec.value,short_analysis:text.value',false);
    }
    public function test_d18_autosave_preserves_existing_import_identity_without_changing_archive_or_scores():void
    {
        $this->businessDatabase();DB::table('ppb_games')->update(['starts_at'=>now('UTC')->addHours(2)]);DB::table('ppb_legacy_pick_contents')->insert(['source_pick_id'=>30,'game_id'=>1,'kind'=>'pick','legacy_analyst_id'=>40,'legacy_is_substitute'=>0,'short_analysis'=>'原匯入原文']);
        DB::table('ppb_submissions')->where('id',3)->update(['status'=>'legacy_imported','legacy_source_pick_id'=>30,'assignment_id'=>null]);
        $subjects=app(\App\Services\Ppb\Evaluation\EvaluationSubjects::class);$before=$subjects->forNative(7);$archive=DB::table('ppb_legacy_pick_contents')->get()->toJson();
        $a=\App\Models\PpbAssignment::findOrFail(3);
        $token=app(\App\Services\Ppb\Line\AnalystPortal::class)->version($a,DB::table('ppb_submissions')->find(3),$a->game);
        $this->save(['revision_token'=>$token])->assertOk();self::assertSame(['type'=>'legacy','id'=>40],$before);self::assertSame($before,$subjects->forNative(7));
        self::assertSame($archive,DB::table('ppb_legacy_pick_contents')->get()->toJson());$state=DB::table('ppb_line_manuscript_states')->sole();self::assertNull($state->score_typos);self::assertNull($state->score_tone);Http::assertNothingSent();
        self::assertSame(3,DB::table('ppb_submissions')->count());self::assertSame(3,DB::table('ppb_submissions')->where('id',3)->value('assignment_id'));
    }
    public function test_review_d18_long_assignment_is_never_an_autosave_target():void
    {
        $this->businessDatabase();DB::table('ppb_games')->update(['starts_at'=>now('UTC')->addHours(2)]);$before=$this->businessSnapshot();
        $this->save(['pick_id'=>1,'recommend_pick'=>'不得改長文','short_analysis'=>'不得覆寫'])->assertNotFound();
        self::assertSame($before,$this->businessSnapshot());self::assertSame(0,DB::table('ppb_line_manuscript_states')->count());Http::assertNothingSent();
    }
    public function test_review_upload_page_uses_official_values_even_when_an_old_draft_exists():void
    {
        $this->businessDatabase();DB::table('ppb_games')->update(['starts_at'=>now('UTC')->addHours(2)]);DB::table('ppb_submissions')->where('id',3)->update(['recommend_pick'=>'正式推薦','analysis_text'=>'正式短文']);
        DB::table('ppb_manuscript_drafts')->insert(['assignment_id'=>3,'analyst_id'=>7,'draft_seq'=>1,'base_revision'=>$this->token(3),'recommend_pick'=>'舊草稿推薦','body'=>'舊草稿不得蓋回']);
        $page=$this->get('https://v2.csdatw.xyz/liff/upload')->assertOk();
        $page->assertSee("text.value=pick?.short_analysis??''",false)->assertSee("rec.value=pick?.recommend_pick??''",false)->assertDontSee('pick?.draft?.short_analysis',false)->assertDontSee('pick?.draft?.recommend_pick',false);
        $this->save(['recommend_pick'=>'正式推薦','short_analysis'=>'正式短文!'])->assertOk();
        self::assertSame('正式短文!',DB::table('ppb_submissions')->where('id',3)->value('analysis_text'));Http::assertNothingSent();
    }


    public function test_autosave_requires_current_token_syncs_state_and_returns_json_without_accept_header(): void
    {
        $this->businessDatabase();
        DB::table('ppb_games')->update(['starts_at'=>now('UTC')->addHours(2)]);
        $stale = $this->token(3);
        $this->save(['revision_token'=>null])->assertUnprocessable();
        $this->save()->assertOk();
        $this->assertDatabaseHas('ppb_line_manuscript_states', ['assignment_id'=>3,'wp_status'=>'pending',
            'content_sha256'=>hash('sha256',"第一段\n\n第二段"),'open_substitute'=>false]);
        $before = $this->businessSnapshot();
        $url = 'https://v2.csdatw.xyz/liff/upload/autosave';
        $this->post($url,['revision_token'=>$stale,'pick_id'=>3,'recommend_pick'=>'舊','short_analysis'=>'舊'])
            ->assertConflict()->assertJsonStructure(['message']);
        $this->withSession(['ppb_line_identity'=>null])->post($url)->assertForbidden()->assertJsonStructure(['message']);
        self::assertSame($before,$this->businessSnapshot());
        Http::assertNothingSent();
    }

    public static function locks(): array
    {
        return [['scheduled'],['wp'],['expert'],['gameExpert'],['expired']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('locks')]
    public function test_liff_autosave_ignores_publication_status_and_recommendation_window(string $lock): void
    {
        $this->businessDatabase();
        DB::table('ppb_games')->update(['starts_at'=>now('UTC')->addHours(2)]);
        match ($lock) {
            'scheduled'=>DB::table('ppb_submissions')->where('id',3)->update(['status'=>'scheduled']),
            'wp'=>DB::table('ppb_line_manuscript_states')->insert(['assignment_id'=>3,'wp_status'=>'processing']),
            'expert'=>DB::table('ppb_expert_publications')->insert(['assignment_id'=>3,'wp_site'=>'synthetic','status'=>'processing','payload_sha256'=>str_repeat('a',64)]),
            'gameExpert'=>DB::table('ppb_game_expert_publications')->insert(['game_id'=>1,'wp_site'=>'synthetic','status'=>'processing']),
            'expired'=>DB::table('ppb_games')->update(['recommended_at'=>now('UTC')->subDays(2)]),
        };
        $this->save()->assertOk()->assertJsonPath('saved',true);
        $this->assertDatabaseHas('ppb_submissions',['assignment_id'=>3,'recommend_pick'=>'推薦']);
        if ($lock==='wp') $this->assertDatabaseHas('ppb_line_manuscript_states',['assignment_id'=>3,'wp_status'=>'processing']);
        Http::assertNothingSent();
    }

    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    public function test_unlinked_import_uses_same_revision_and_row_for_all_entry_points(bool $autosave): void
    {
        $this->businessDatabase();
        DB::table('ppb_games')->update(['starts_at'=>now('UTC')->addHours(2)]);
        DB::table('ppb_legacy_pick_contents')->insert(['source_pick_id'=>30,'game_id'=>1,'kind'=>'pick',
            'legacy_analyst_id'=>40,'legacy_is_substitute'=>0,'short_analysis'=>'歷史正文','recommend_pick'=>'歷史推薦']);
        DB::table('ppb_submissions')->where('id',3)->update(['assignment_id'=>null,'status'=>'legacy_imported','legacy_source_pick_id'=>30]);
        $portal = app(\App\Services\Ppb\Line\AnalystPortal::class);
        $pick = $portal->picks(7,'2026-12','upload')[0];
        $card = app(\App\Services\Ppb\Line\AnalystWorkbench::class)->page(7,1)['cards']->first();
        $token = $pick['revision_token'];
        self::assertSame('歷史正文',$pick['short_analysis']);
        self::assertSame('歷史推薦',$pick['recommend_pick']);
        self::assertSame($token,$card['slots']['pick:3']['revision_token']);
        self::assertSame($token,$portal->messagePicks(7,'short')[0]['revision']);
        ($autosave ? $this->save(['revision_token'=>$token]) : $this->sendManuscript(3,false,['revision_token'=>$token]))->assertOk();
        $this->assertDatabaseHas('ppb_submissions',['id'=>3,'assignment_id'=>3,'status'=>'submitted']);
        $this->assertDatabaseCount('ppb_submissions',3);
        $this->assertDatabaseHas('ppb_line_manuscript_states',['assignment_id'=>3,'legacy_source_pick_id'=>30]);
        $this->save(['revision_token'=>$token])->assertConflict();
        Http::assertNothingSent();
    }

    public function test_inaccessible_ambiguous_import_is_ignored_but_visible_conflict_is_blocked(): void
    {
        $this->businessDatabase();
        DB::table('ppb_assignments')->insert(['id'=>4,'game_id'=>1,'current_analyst_id'=>8,
            'original_analyst_id'=>8,'kind'=>'pick','slot_no'=>4,'status'=>'active']);
        foreach ([41,42] as $source) {
            DB::table('ppb_submissions')->insert(['game_id'=>1,'submitted_analyst_id'=>8,'kind'=>'pick',
                'status'=>'legacy_imported','legacy_source_pick_id'=>$source]);
        }
        $portal = app(\App\Services\Ppb\Line\AnalystPortal::class);
        self::assertSame([3], array_column($portal->picks(7,'2026-12','upload'),'pick_id'));
        foreach ([fn () => $portal->picks(8,'2026-12','upload'),
            fn () => app(\App\Services\Ppb\Line\ExpertPublisher::class)->picks(\App\Models\PpbGame::find(1))] as $action) {
            try {
                $action();
                self::fail('應阻擋多筆候選稿');
            } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
                self::assertSame(409,$e->getStatusCode());
            }
        }
        self::assertSame(2,DB::table('ppb_submissions')->whereNull('assignment_id')->count());
    }
}
