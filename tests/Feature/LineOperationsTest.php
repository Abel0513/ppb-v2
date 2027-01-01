<?php
namespace Tests\Feature;

use App\Models\{PpbAccount,PpbAssignment,PpbGame};
use App\Services\Ppb\Line\{LineOperations,LineManuscriptEffects};
use App\Services\Ppb\{ScheduleManager,ScheduleVersion};
use Illuminate\Support\Facades\{DB,Http};
use Illuminate\Http\Client\Factory;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

class LineOperationsTest extends TestCase
{
    use LineBusinessFixture, \Tests\Support\ManuscriptRevision;
    private const BASE='https://v2.csdatw.xyz/admin/assignments/';
    private function staff(bool $allowed=true): void
    {
        $u=Mockery::mock(PpbAccount::class)->makePartial();$u->forceFill(['id'=>71,'username'=>'Synthetic staff','name'=>'Synthetic staff','is_active'=>true]);
        $u->shouldReceive('hasPpbPermission')->andReturn($allowed);
        $roles=Mockery::mock(\Illuminate\Database\Eloquent\Relations\BelongsToMany::class);$roles->shouldReceive('where')->andReturnSelf();$roles->shouldReceive('exists')->andReturn(false);$u->shouldReceive('roles')->andReturn($roles);
        $this->actingAs($u,'ppb');
    }
    private function revision(int $id=1): string {$a=PpbAssignment::findOrFail($id);
        return $id===1 ? LineOperations::publicationVersion($a, DB::table('ppb_line_manuscript_states')->where('assignment_id',$id)->first()) : app(LineOperations::class)->version($a);}
    private function attempt(string $status='uncertain',int $minutes=16): void
    {
        $this->sendManuscript(1,true)->assertOk();
        DB::table('ppb_line_manuscript_states')->where('assignment_id',1)->update(['wp_status'=>$status,'wp_request_id'=>'11111111-1111-4111-8111-111111111111','wp_site'=>'https://csdatw.com','updated_at'=>now()->subMinutes($minutes)]);
        DB::table('ppb_publications')->insert(['game_id'=>1,'wp_site'=>'https://csdatw.com','wp_post_id'=>'line-11111111-1111-4111-8111-111111111111','status'=>'uploading']);
    }
    private function production(): void
    {
        config(['ppb_line.mode'=>'production','ppb_line.provider_id'=>'200','ppb_line.channel_id'=>'201','ppb_line.wp_publish_enabled'=>true,'ppb_line.wp_site'=>'https://csdatw.com','ppb_line.wp_user'=>'synthetic','ppb_line.wp_app_password'=>'synthetic']);
    }
    public function test_offer_routes_enforce_permission_flag_version_and_block_only_completed_substitute_upload(): void
    {
        $this->businessDatabase();DB::table('ppb_submissions')->delete();$this->staff(false);
        $payload=['open'=>1,'revision_token'=>$this->revision(3)];
        $this->postJson(self::BASE.'3/line-offer',$payload)->assertForbidden();
        $this->staff();config(['ppb_line.enabled'=>false]);$this->postJson(self::BASE.'3/line-offer',$payload)->assertNotFound();config(['ppb_line.enabled'=>true]);
        $this->postJson(self::BASE.'3/line-offer',['open'=>1,'revision_token'=>str_repeat('0',64)])->assertConflict();
        $opened=$this->postJson(self::BASE.'3/line-offer',$payload)->assertOk()
            ->assertJson(['ok'=>true,'open_substitute'=>true,'revision_token'=>$this->revision(3),'message'=>'已開放代班。']);
        self::assertNotSame($payload['revision_token'],$opened->json('revision_token'));
        self::assertTrue((bool)DB::table('ppb_line_manuscript_states')->where('assignment_id',3)->value('open_substitute'));
        $this->postJson(self::BASE.'3/line-offer',$payload)->assertConflict();
        $this->postJson(self::BASE.'3/line-offer',['open'=>0,'revision_token'=>$opened->json('revision_token')])->assertOk()
            ->assertJson(['ok'=>true,'open_substitute'=>false,'revision_token'=>$this->revision(3),'message'=>'已取消開放。']);
        self::assertFalse((bool)DB::table('ppb_line_manuscript_states')->where('assignment_id',3)->value('open_substitute'));
        self::assertSame(['line.offer_opened','line.offer_closed'],DB::table('ppb_schedule_events')->where('event','like','line.offer_%')->pluck('event')->all());
        DB::table('ppb_submissions')->insert(['assignment_id'=>3,'game_id'=>1,'submitted_analyst_id'=>7,'kind'=>'pick','status'=>'submitted']);
        $this->postJson(self::BASE.'3/line-offer',['open'=>1,'revision_token'=>$this->revision(3)])->assertOk();
        $this->postJson(self::BASE.'3/line-offer',['open'=>0,'revision_token'=>$this->revision(3)])->assertOk();
        DB::table('ppb_submissions')->delete();DB::table('ppb_substitutions')->insert(['assignment_id'=>3,'from_analyst_id'=>8,'to_analyst_id'=>7]);
        $this->postJson(self::BASE.'3/line-offer',['open'=>1,'revision_token'=>$this->revision(3)])->assertOk();
        DB::table('ppb_submissions')->insert(['assignment_id'=>3,'game_id'=>1,'submitted_analyst_id'=>7,'kind'=>'pick','status'=>'submitted']);
        $this->postJson(self::BASE.'3/line-offer',['open'=>0,'revision_token'=>$this->revision(3)])->assertUnprocessable();Http::assertNothingSent();
    }
    public static function removableLineStates():array{return [['pending','slot'],['uncertain','slot'],['pending','game'],['idle','game']];}
    #[\PHPUnit\Framework\Attributes\DataProvider('removableLineStates')]
    public function test_d19_d20_empty_line_states_are_removed_without_fk_errors(string $status,string $operation):void
    {
        $this->businessDatabase();DB::table('ppb_submissions')->delete();$game=PpbGame::findOrFail(1);
        DB::table('ppb_line_manuscript_states')->insert(['assignment_id'=>3,'wp_status'=>$status,'open_substitute'=>$status==='pending']);
        if($operation==='game'){app(ScheduleManager::class)->delete($game);self::assertNull(PpbGame::find(1));}
        else {app(ScheduleManager::class)->update($game,['month_key'=>'2026-12','game_type'=>1],[]);self::assertNotNull(PpbGame::find(1));}
        self::assertNull(PpbAssignment::find(3));self::assertSame(0,DB::table('ppb_line_manuscript_states')->count());Http::assertNothingSent();
    }
    public function test_uncertain_state_even_without_submission_requires_reconciliation_before_game_deletion(): void
    {
        $this->businessDatabase();
        DB::table('ppb_submissions')->delete();
        DB::table('ppb_line_manuscript_states')->insert(['assignment_id'=>3, 'wp_status'=>'uncertain']);
        try {
            app(ScheduleManager::class)->delete(PpbGame::findOrFail(1));
            self::fail('待對帳賽事不可刪除');
        } catch (ValidationException $e) {
            self::assertStringContainsString('對帳', $e->errors()['schedule'][0]);
        }
        self::assertNotNull(PpbGame::find(1));
        self::assertNotNull(PpbAssignment::find(3));
        $this->assertDatabaseHas('ppb_line_manuscript_states', ['assignment_id'=>3, 'wp_status'=>'uncertain']);
        Http::assertNothingSent();
    }

    public function test_expiry_command_only_marks_older_than_fifteen_minutes_even_when_line_is_disabled(): void
    {
        $this->businessDatabase();$this->attempt('processing',15);
        $this->artisan('ppb:line-expire-processing')->expectsOutput('expired=0')->assertExitCode(0);
        $this->travel(1)->seconds();$this->artisan('ppb:line-expire-processing')->expectsOutput('expired=1')->assertExitCode(0);
        self::assertSame('uncertain',DB::table('ppb_line_manuscript_states')->where('assignment_id',1)->value('wp_status'));
        self::assertSame(1,DB::table('ppb_schedule_events')->where('event','line.processing_expired')->count());
        DB::table('ppb_line_manuscript_states')->update(['wp_status'=>'processing','updated_at'=>now()->subHour()]);config(['ppb_line.enabled'=>false]);
        $this->artisan('ppb:line-expire-processing')->expectsOutput('expired=1')->assertExitCode(0);Http::assertNothingSent();
    }
    public static function phases(): array
    {
        return [['preparing',true], ['prepared',true], ['sending',false], [null,false]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('phases')]
    public function test_only_provably_unsent_claims_expire_to_pending(?string $phase, bool $retry): void
    {
        $this->businessDatabase();
        $this->attempt('processing');
        $request = DB::table('ppb_line_manuscript_states')->where('assignment_id',1)->value('wp_request_id');
        $publication = app(\App\Services\Ppb\Line\LongPublication::class);
        if ($phase !== null) $publication->phase(1, 1, $request, $phase);
        $this->artisan('ppb:line-expire-processing')->expectsOutput('expired=1')->assertSuccessful();
        $this->assertDatabaseHas('ppb_line_manuscript_states', [
            'assignment_id'=>1, 'wp_status'=>$retry ? 'pending' : 'uncertain', 'wp_request_id'=>$retry ? null : $request,
        ]);
        $this->assertDatabaseCount('ppb_publications', $retry ? 0 : 1);
        Http::assertNothingSent();
        $this->expectExceptionMessage('LINE_WP_STALE');
        DB::transaction(fn () => $publication->lockClaim(['a'=>PpbAssignment::findOrFail(1),'request'=>$request], 'prepared'));
    }

    public function test_uncertain_resubmit_saves_without_retrying_publication(): void
    {
        $this->businessDatabase();
        $this->attempt();
        $original = DB::table('ppb_manuscript_versions')->sole();
        $this->sendMessageManuscript(1, true, ['text'=>'新版長文'])->assertOk();
        $this->assertDatabaseHas('ppb_submissions', ['assignment_id'=>1, 'analysis_text'=>'新版長文']);
        $this->assertDatabaseCount('ppb_manuscript_versions', 2);
        $this->assertDatabaseHas('ppb_manuscript_versions', ['id'=>$original->id, 'raw_text'=>$original->raw_text]);
        $this->assertDatabaseHas('ppb_line_manuscript_states', ['assignment_id'=>1, 'wp_status'=>'uncertain',
            'wp_request_id'=>'11111111-1111-4111-8111-111111111111']);
        $this->production();Http::swap((new Factory)->preventStrayRequests()->fake(['*'=>Http::response(['post_id'=>123])]));
        app(LineManuscriptEffects::class)->run(1,'long');Http::assertNothingSent();
    }
    public function test_create_id_is_only_a_candidate_until_suffixed_slug_and_content_are_verified(): void
    {
        $this->businessDatabase();
        $this->sendManuscript(1, true)->assertOk();
        $this->production();
        $this->staff();
        $slug = '1231_l01-copy';
        $posts = 0;
        Http::swap((new Factory)->preventStrayRequests()->fake(function ($request) use (&$slug, &$html, &$posts) {
            if ($request->method() === 'POST') {
                ++$posts;
                $html = $request['replacements']['{{content}}'];
                return Http::response(['post_id'=>123]);
            }
            self::assertStringContainsString('/posts/123?', $request->url());
            return Http::response(['id'=>123, 'author'=>17, 'status'=>'publish', 'slug'=>$slug,
                'link'=>'https://csdatw.com/'.$slug.'/', 'content'=>['raw'=>$html]]);
        }));
        $effects = app(LineManuscriptEffects::class);
        $effects->run(1, 'long');
        $this->assertDatabaseHas('ppb_line_manuscript_states', ['assignment_id'=>1, 'wp_status'=>'uncertain', 'wp_post_id'=>null]);
        $slug = '1231_l01-12';
        $this->postJson(self::BASE.'1/line-reconcile', ['revision_token'=>$this->revision()])->assertRedirect();
        $this->assertDatabaseHas('ppb_submissions', ['assignment_id'=>1, 'recommend_pick'=>'https://csdatw.com/1231_l01-12/']);
        $effects->run(1, 'long');
        self::assertSame(1, $posts);
    }

    public function test_lost_create_response_is_reconciled_using_the_persisted_slug_after_midnight(): void
    {
        $this->businessDatabase();
        $this->sendManuscript(1, true)->assertOk();
        $this->production();
        $this->staff();
        $remote = $event = null;
        $requests = [];
        Http::swap((new Factory)->preventStrayRequests()->fake(function ($request) use (&$remote, &$event, &$requests) {
            $requests[] = [$request->method(), $request['slug'] ?? $request['author']];
            if ($request->method() === 'POST') {
                $event = json_decode(DB::table('ppb_schedule_events')->where('event', 'line.publish_started')
                    ->sole()->detail_json, true, flags: JSON_THROW_ON_ERROR);
                $remote = ['id'=>123, 'author'=>$request['post_author'], 'slug'=>strtolower($request['slug']).'-2', 'status'=>'publish',
                    'date_gmt'=>now('UTC')->format('Y-m-d\TH:i:s'), 'title'=>['raw'=>$request['post_title']],
                    'link'=>'https://csdatw.com/long/123', 'content'=>['raw'=>$request['replacements']['{{content}}']]];
                throw new \Illuminate\Http\Client\ConnectionException('模擬建文後連線中斷');
            }
            $original = array_replace($remote, ['id'=>122,'slug'=>'1231_l01','date_gmt'=>'2026-12-30T15:00:00']);
            $wrong = array_replace($remote, ['id'=>124, 'slug'=>'1231_l01-copy']);
            $wrongBody = array_replace($remote, ['id'=>125, 'slug'=>'1231_l01-10', 'content'=>['raw'=>'不同文章']]);
            return Http::response($request['page'] === 1 ? [$original, $wrong, $wrongBody] : [$remote], 200, ['X-WP-TotalPages'=>'2']);
        }));
        $effects = app(LineManuscriptEffects::class);
        $effects->run(1, 'long');
        $state = DB::table('ppb_line_manuscript_states')->where('assignment_id', 1)->sole();
        self::assertSame('uncertain', $state->wp_status);
        self::assertNull($state->wp_post_id);
        self::assertSame('1231_L01', $event['slug']);
        self::assertSame($state->wp_request_id, $event['wp_request_id']);
        self::assertSame(1, $event['assignment_id']);

        self::assertSame(['preparing','prepared','sending'], DB::table('ppb_schedule_events')
            ->where('event','line.publish_phase')->orderBy('id')->pluck('detail_json')->map(fn ($json) => json_decode($json,true)['phase'])->all());
        $this->assertDatabaseHas('ppb_line_manuscript_states',['assignment_id'=>1,'wp_status'=>'uncertain','wp_request_id'=>$state->wp_request_id]);
        $this->travel(1)->day();
        $this->postJson(self::BASE.'1/line-reconcile', ['revision_token'=>$this->revision()])->assertRedirect();
        $this->assertDatabaseHas('ppb_line_manuscript_states', ['assignment_id'=>1, 'wp_status'=>'published',
            'wp_post_id'=>123, 'wp_request_id'=>null]);
        $this->assertDatabaseHas('ppb_publications', ['wp_post_id'=>'line-'.$state->wp_request_id, 'status'=>'failed']);
        $effects->run(1, 'long');
        self::assertSame([['POST',$event['slug']], ['GET',17],['GET',17]], $requests);
        self::assertSame('verified', app(\App\Services\Ppb\Line\LongPublication::class)->lastPhase(PpbAssignment::findOrFail(1), $state->wp_request_id));
        $this->assertDatabaseHas('ppb_submissions', ['assignment_id'=>1,'recommend_pick'=>$remote['link']]);
        $this->assertDatabaseHas('ppb_manuscript_versions', ['published_wp_id'=>123, 'published_html'=>$remote['content']['raw']]);
        $detail = json_decode(DB::table('ppb_schedule_events')->where('event','line.publish_verified')->sole()->detail_json,true);
        self::assertTrue($detail['placeholder_number']);
        self::assertTrue(app(LineOperations::class)->canFillLotteryNumber(PpbGame::findOrFail(1)));
    }

    public function test_unknown_create_survives_resubmission_delete_and_inconclusive_reconciliation(): void
    {
        $this->businessDatabase();
        $this->attempt();
        $this->sendManuscript(1, true, ['text'=>'重新送出'])->assertOk();
        $this->production();
        $this->staff();
        $this->deleteJson('https://v2.csdatw.xyz/admin/games/1', [
            'revision_token'=>ScheduleVersion::game(PpbGame::findOrFail(1)),
        ])->assertUnprocessable()->assertJsonValidationErrors('schedule');
        Http::assertNothingSent();
        $this->assertDatabaseHas('ppb_submissions', ['assignment_id'=>1, 'analysis_text'=>'重新送出']);
        $this->assertDatabaseHas('ppb_games', ['id'=>1]);
        foreach ([200, 503] as $status) {
            Http::swap((new Factory)->preventStrayRequests()->fake(['*'=>Http::response([], $status)]));
            $this->postJson(self::BASE.'1/line-reconcile', ['revision_token'=>$this->revision()])->assertUnprocessable();
            $this->assertDatabaseHas('ppb_line_manuscript_states', ['assignment_id'=>1, 'wp_status'=>'uncertain',
                'wp_request_id'=>'11111111-1111-4111-8111-111111111111']);
            self::assertSame('uploading', DB::table('ppb_publications')->sole()->status);
            app(LineManuscriptEffects::class)->run(1, 'long');
            Http::assertSentCount(1);
            Http::assertSent(fn ($r) => $r->method()==='GET' && $r['slug']==='v2-line-1');
        }
    }

    public function test_old_slug_author_and_publish_status_without_proof_cannot_latch_number(): void
    {
        $this->businessDatabase();$this->attempt();$this->production();$this->staff();
        Http::swap((new Factory)->preventStrayRequests()->fake(['*'=>Http::response([['id'=>123,'author'=>17,'slug'=>'v2-line-1','status'=>'publish']])]));
        $this->postJson(self::BASE.'1/line-reconcile',['revision_token'=>$this->revision()])->assertUnprocessable();
        $this->assertDatabaseHas('ppb_line_manuscript_states',['assignment_id'=>1,'wp_status'=>'uncertain','wp_post_id'=>null]);
        self::assertNull(DB::table('ppb_games')->value('wp_locked_at'));
    }
    public function test_reconcile_permission_test_realm_wrong_author_draft_and_transport_failure_do_not_reset(): void
    {
        $this->businessDatabase();$this->attempt();$this->staff(false);
        $this->postJson(self::BASE.'1/line-reconcile',['revision_token'=>$this->revision()])->assertForbidden();$this->staff();
        $this->postJson(self::BASE.'1/line-reconcile',['revision_token'=>$this->revision()])->assertStatus(503);Http::assertNothingSent();$this->production();
        foreach([[['id'=>123,'author'=>18,'slug'=>'v2-line-1','status'=>'publish']],[['id'=>123,'author'=>17,'slug'=>'v2-line-1','status'=>'draft']],['invalid']] as $response){
            Http::swap((new Factory)->preventStrayRequests()->fake(['*'=>Http::response($response)]));
            $this->postJson(self::BASE.'1/line-reconcile',['revision_token'=>$this->revision()])->assertUnprocessable();
            self::assertSame('uncertain',DB::table('ppb_line_manuscript_states')->where('assignment_id',1)->value('wp_status'));Http::assertSentCount(1);
        }
    }
    public function test_management_page_renders_offer_and_reconcile_controls_only_for_authorized_enabled_staff(): void
    {
        $this->businessDatabase();DB::statement('ALTER TABLE ppb_games ADD COLUMN has_long_article INT DEFAULT 1');DB::table('ppb_submissions')->delete();$this->staff();
        DB::table('ppb_line_manuscript_states')->insert([['assignment_id'=>3,'open_substitute'=>1,'wp_status'=>'pending'],['assignment_id'=>1,'open_substitute'=>0,'wp_status'=>'uncertain']]);
        $args=['errors'=>new \Illuminate\Support\ViewErrorBag,'game'=>PpbGame::find(1),'events'=>collect()];
        $html=view('ppb.games-show',$args)->render();self::assertStringContainsString('開放代班',$html);self::assertStringContainsString('取消開放',$html);self::assertStringContainsString('核對並重設',$html);
        self::assertStringContainsString('/admin/assignments/3/line-offer',$html);self::assertStringContainsString('/admin/assignments/1/line-reconcile',$html);
        config(['ppb_line.enabled'=>false]);$html=view('ppb.games-show',$args)->render();self::assertStringNotContainsString('line-offer',$html);self::assertStringNotContainsString('line-reconcile',$html);
        config(['ppb_line.enabled'=>true]);$this->staff(false);$html=view('ppb.games-show',$args)->render();self::assertStringNotContainsString('line-offer',$html);
    }
    public function test_closed_empty_pending_metadata_is_removed_before_slot_delete(): void
    {
        $this->businessDatabase();DB::statement('ALTER TABLE ppb_games ADD COLUMN has_long_article INT DEFAULT 1');DB::table('ppb_submissions')->delete();
        DB::table('ppb_line_manuscript_states')->insert(['assignment_id'=>3,'open_substitute'=>0,'wp_status'=>'pending']);
        app(ScheduleManager::class)->update(PpbGame::find(1),['month_key'=>'2026-12','game_type'=>1],[]);
        self::assertSame(0,DB::table('ppb_assignments')->count());self::assertSame(0,DB::table('ppb_line_manuscript_states')->count());
    }
    public function test_known_id_requires_exact_current_render_even_after_slug_change(): void
    {
        $this->businessDatabase();
        $this->sendManuscript(1,true)->assertOk();
        $this->production();
        $this->staff();
        DB::table('ppb_line_manuscript_states')->where('assignment_id',1)->update(['wp_post_id'=>123,'wp_site'=>'https://csdatw.com']);
        $remote = ['id'=>123,'author'=>17,'slug'=>'renamed-by-editor','status'=>'publish','content'=>['raw'=>'舊版']];
        Http::swap((new Factory)->preventStrayRequests()->fake(function ($r) use (&$remote, &$expected) {
            if ($r->method()==='POST') {
                $expected=$r['replacements']['{{content}}'];
                return Http::response(['post_id'=>123]);
            }
            return Http::response($remote);
        }));
        app(LineManuscriptEffects::class)->run(1,'long');
        $this->assertDatabaseHas('ppb_line_manuscript_states',['assignment_id'=>1,'wp_status'=>'uncertain']);
        $this->postJson(self::BASE.'1/line-reconcile',['revision_token'=>$this->revision()])->assertUnprocessable();
        $remote['content']['raw']=$expected;
        $this->postJson(self::BASE.'1/line-reconcile',['revision_token'=>$this->revision()])->assertRedirect();
        $this->assertDatabaseHas('ppb_line_manuscript_states',['assignment_id'=>1,'wp_post_id'=>123,'wp_status'=>'published']);
        Http::assertSentCount(4);
        Http::assertSent(fn($r)=>$r->method()==='GET'&&str_contains($r->url(),'/posts/123')&&!isset($r['slug']));
    }
    public static function missingKnownPost(): array {return [[200,[]],[404,['code'=>'rest_post_invalid_id']],[200,['id'=>124,'author'=>17,'status'=>'publish']],[200,['id'=>123,'author'=>18,'status'=>'publish']]];}
    #[\PHPUnit\Framework\Attributes\DataProvider('missingKnownPost')]
    public function test_reconcile_never_clears_existing_id_on_missing_or_unverified_response(int $status,array $response): void
    {
        $this->businessDatabase();$this->attempt();$this->production();$this->staff();
        DB::table('ppb_line_manuscript_states')->where('assignment_id',1)->update(['wp_post_id'=>123]);
        $before=DB::table('ppb_line_manuscript_states')->where('assignment_id',1)->first();
        Http::swap((new Factory)->preventStrayRequests()->fake(['*'=>Http::response($response,$status)]));
        $this->postJson(self::BASE.'1/line-reconcile',['revision_token'=>$this->revision()])->assertUnprocessable();
        self::assertEquals($before,DB::table('ppb_line_manuscript_states')->where('assignment_id',1)->first());
        self::assertSame('uploading',DB::table('ppb_publications')->value('status'));Http::assertSentCount(1);
    }
    public function test_reconcile_detects_binding_change_during_http_and_never_clears_new_id(): void
    {
        $this->businessDatabase();$this->attempt();$this->production();$this->staff();$version=$this->revision();
        Http::swap((new Factory)->preventStrayRequests()->fake(function(){DB::table('ppb_line_manuscript_states')->where('assignment_id',1)->update(['wp_post_id'=>123]);return Http::response([]);}));
        $this->postJson(self::BASE.'1/line-reconcile',['revision_token'=>$version])->assertConflict();
        self::assertSame(123,DB::table('ppb_line_manuscript_states')->where('assignment_id',1)->value('wp_post_id'));
        self::assertSame('uploading',DB::table('ppb_publications')->value('status'));
    }
    public function test_late_admin_offer_only_changes_availability_not_assignment_or_attendance(): void
    {
        // The supplied old LIFF API permits uploads until recommendation+1h; no old
        // management-controller cutoff was supplied. Preserve the authorized admin rule.
        $this->businessDatabase();DB::table('ppb_submissions')->delete();$this->staff();
        DB::table('ppb_games')->where('id',1)->update(['recommended_at'=>now('UTC')->subMinutes(30)]);
        $a=PpbAssignment::find(3)->getAttributes();
        $this->postJson(self::BASE.'3/line-offer',['open'=>1,'revision_token'=>$this->revision(3)])->assertOk();
        self::assertSame($a,PpbAssignment::find(3)->getAttributes());self::assertSame(0,DB::table('ppb_evaluation_attendance')->count());self::assertSame(0,DB::table('ppb_substitutions')->count());
        // #28: an own submission alone no longer blocks toggling.
        DB::table('ppb_submissions')->insert(['game_id'=>1,'assignment_id'=>3,'submitted_analyst_id'=>7,'kind'=>'pick','status'=>'submitted']);
        $this->postJson(self::BASE.'3/line-offer',['open'=>0,'revision_token'=>$this->revision(3)])->assertOk();
        self::assertSame(0,DB::table('ppb_evaluation_attendance')->count());
    }
    public function test_28_own_manuscript_wp_lock_and_changed_owner_without_substitute_upload_can_toggle():void
    {
        $this->businessDatabase();$this->staff();
        DB::table('ppb_games')->where('id',1)->update(['wp_locked_at'=>now()]);
        DB::table('ppb_publications')->insert(['game_id'=>1,'status'=>'published','verified_at'=>now()]);
        DB::table('ppb_assignments')->where('id',3)->update(['original_analyst_id'=>8]);
        DB::table('ppb_line_manuscript_states')->insert(['assignment_id'=>3,'wp_status'=>'published','content_sha256'=>str_repeat('a',64),'open_substitute'=>false]);
        $before=DB::table('ppb_submissions')->get()->toJson();
        foreach([1,0] as $open)$this->post(self::BASE.'3/line-offer',['open'=>$open,'revision_token'=>$this->revision(3)])->assertRedirect()->assertSessionHas('status');
        self::assertSame($before,DB::table('ppb_submissions')->get()->toJson());self::assertSame(0,DB::table('ppb_evaluation_attendance')->count());Http::assertNothingSent();
    }

    public function test_28_actual_substitute_upload_still_reassigns_records_absence_and_blocks_further_toggles():void
    {
        $this->businessDatabase();$this->staff();
        DB::table('ppb_submissions')->where('assignment_id',3)->delete();
        DB::table('ppb_assignments')->where('id',3)->update(['current_analyst_id'=>8,'original_analyst_id'=>8]);
        $this->postJson(self::BASE.'3/line-offer',['open'=>1,'revision_token'=>$this->revision(3)])->assertOk();
        $this->sendMessageManuscript(3)->assertOk();
        self::assertSame(7,PpbAssignment::find(3)->current_analyst_id);
        self::assertSame(7,DB::table('ppb_submissions')->where('assignment_id',3)->value('submitted_analyst_id'));
        self::assertSame(2,DB::table('ppb_evaluation_attendance')->where('subject_id',8)->value('attendance_status'));
        $this->postJson(self::BASE.'3/line-offer',['open'=>1,'revision_token'=>$this->revision(3)])->assertUnprocessable();Http::assertNothingSent();
    }

    public function test_local_failure_releases_placeholder_and_retry_uses_new_request_with_same_serial(): void
    {
        $this->businessDatabase();
        $this->sendManuscript(1,true)->assertOk();
        $this->production();
        $this->staff();
        $versions = DB::table('ppb_manuscript_versions');
        $version = $versions->sole();
        $versions->delete();
        Http::swap((new Factory)->preventStrayRequests()->fake(function ($r) use (&$remote) {
            if ($r->method()==='POST') {
                $remote = ['id'=>555,'author'=>17,'slug'=>$r['slug'],'status'=>'publish','link'=>'https://csdatw.com/555','content'=>['raw'=>'不同稿件']];
                return Http::response([], 504);
            }
            return Http::response([$remote]);
        }));
        $effects=app(LineManuscriptEffects::class);
        $effects->run(1,'long');
        Http::assertNothingSent();
        $this->assertDatabaseMissing('ppb_publications',['status'=>'uploading']);
        $this->assertDatabaseHas('ppb_line_manuscript_states',['assignment_id'=>1,'wp_request_id'=>null,'wp_status'=>'pending']);
        $versions->insert((array)$version);
        $effects->run(1,'long');
        $slugs=DB::table('ppb_schedule_events')->where('event','line.publish_started')->pluck('detail_json')
            ->map(fn($json)=>json_decode($json,true)['slug']);
        self::assertSame(['1231_L01','1231_L01'], $slugs->all());
        self::assertCount(2, DB::table('ppb_schedule_events')->where('event','line.publish_started')->pluck('detail_json')
            ->map(fn ($json)=>json_decode($json,true)['wp_request_id'])->unique());
        $this->postJson(self::BASE.'1/line-reconcile',['revision_token'=>$this->revision()])->assertUnprocessable();
        $this->assertDatabaseHas('ppb_line_manuscript_states',['assignment_id'=>1,'wp_status'=>'uncertain','wp_post_id'=>null]);
        $this->assertDatabaseMissing('ppb_publications',['wp_post_id'=>'555']);
    }

    public function test_offer_and_cancel_watch_the_switch_not_autosaved_body_or_score(): void
    {
        $this->businessDatabase();
        $this->staff();
        $url = self::BASE.'3/line-offer';
        foreach ([1,0] as $open) {
            $token = $this->revision(3);
            $body = '自動存稿'.$open;
            DB::table('ppb_submissions')->where('id',3)->update(['analysis_text'=>$body]);
            DB::table('ppb_line_manuscript_states')->updateOrInsert(['assignment_id'=>3], ['content_sha256'=>hash('sha256',$body),'score_typos'=>10]);
            $this->postJson($url,['open'=>$open,'revision_token'=>$token])->assertOk();
            $this->postJson($url,['open'=>$open,'revision_token'=>$token])->assertConflict();
            $this->assertDatabaseHas('ppb_submissions',['id'=>3,'analysis_text'=>$body]);
        }
        Http::assertNothingSent();
    }

    public function test_edit_and_review_merge_different_fields_and_reject_competing_writers(): void
    {
        $this->businessDatabase();
        $this->staff();
        DB::statement('ALTER TABLE ppb_games ADD COLUMN reviewer_analyst_id INTEGER DEFAULT 21');
        $url = 'https://v2.csdatw.xyz/admin/manuscripts/';
        $row = DB::table('ppb_submissions')->where('id',3);
        $row->update(['status'=>'submitted','analysis_text'=>'原文']);
        $data = ['revision_token'=>$this->manuscriptToken(3),'mode'=>'submit','recommend_pick'=>'主隊','analysis_text'=>'原文'];
        $row->update(['analysis_text'=>'自動存稿','submitted_at'=>now(),'updated_at'=>now()]);
        $publisher = Mockery::mock(\App\Services\Ppb\Line\ExpertPublisher::class);
        $publisher->shouldReceive('republishExisting')->once();
        $this->app->instance(\App\Services\Ppb\Line\ExpertPublisher::class, $publisher);
        $this->postJson($url.'assignments/3/save',$data)->assertRedirect();
        $this->assertDatabaseHas('ppb_submissions',['id'=>3,'analysis_text'=>'自動存稿','recommend_pick'=>'主隊']);
        $data['recommend_pick']='客隊';
        $this->postJson($url.'assignments/3/save',$data)->assertConflict();
        $decision = ['revision_token'=>$this->manuscriptToken(3),'decision'=>'approved'];
        $row->update(['analysis_text'=>'再存稿','updated_at'=>now()->addSecond()]);
        $this->postJson($url.'submissions/3/review',$decision)->assertRedirect();
        $this->assertDatabaseHas('ppb_submissions',['id'=>3,'analysis_text'=>'再存稿','status'=>'approved']);
        $this->postJson($url.'submissions/3/review',$decision)->assertConflict();
        Http::assertNothingSent();
    }

    public function test_backend_draft_neither_triggers_expert_nor_leaks_into_window_payload(): void
    {
        $this->businessDatabase();
        $this->staff();
        $service=\App\Services\Ppb\Line\ExpertPublisher::class;
        $mock=Mockery::mock($service);
        $mock->shouldNotReceive('republishExisting');
        $this->app->instance($service,$mock);
        $this->postJson('https://v2.csdatw.xyz/admin/manuscripts/assignments/3/save',[
            'mode'=>'save','revision_token'=>$this->manuscriptToken(3),
            'analysis_text'=>'未送審內文','recommend_pick'=>'未送審推薦',
        ])->assertRedirect();
        $this->assertDatabaseHas('ppb_submissions',['assignment_id'=>3,'status'=>'draft']);
        $this->app->forgetInstance($service);
        $publisher=app($service);
        $game=PpbGame::findOrFail(1);
        DB::table('ppb_submissions')->where('assignment_id',1)->update(['status'=>'submitted','recommend_pick'=>'https://csdatw.com/123']);
        $game->has_long_article=true;
        $fields=$publisher->payload($game)['fields'];
        self::assertStringNotContainsString('未送審',json_encode($fields,JSON_UNESCAPED_UNICODE));
        self::assertSame(1,$fields['有長文']);
        self::assertSame('https://csdatw.com/123',$fields['長文連結']);
        $game->has_long_article=false;
        $fields=$publisher->payload($game)['fields'];
        self::assertSame(0,$fields['有長文']);
        self::assertArrayNotHasKey('長文連結',$fields);
        $mock=Mockery::mock($service);
        $mock->shouldReceive('republishExisting')->once();
        $this->app->instance($service,$mock);
        $this->postJson('https://v2.csdatw.xyz/admin/manuscripts/assignments/3/save',[
            'mode'=>'submit','revision_token'=>$this->manuscriptToken(3),
            'analysis_text'=>'正式內文','recommend_pick'=>'正式推薦',
        ])->assertRedirect();
        self::assertSame('正式內文',$publisher->payload($game)['fields']['分析師1推薦短文']);
        Http::assertNothingSent();
    }

    public function test_admin_substitution_closes_offer_and_invalidates_previous_menu_and_form(): void
    {
        $this->businessDatabase();
        $this->staff();
        DB::statement('CREATE TABLE IF NOT EXISTS ppb_auth_audits(account_id INT, event TEXT, ip TEXT, user_agent TEXT, created_at DATETIME)');
        DB::table('ppb_submissions')->where('assignment_id',3)->delete();
        $seat = PpbAssignment::findOrFail(3);
        $gameToken = ScheduleVersion::game($seat->game);
        $adminToken = ScheduleVersion::assignment($seat);
        $closed = $this->token(3);
        DB::table('ppb_line_manuscript_states')->insert(['assignment_id'=>3,'open_substitute'=>1]);
        $open = $this->token(3);
        self::assertNotSame($closed, $open);
        self::assertNotSame($gameToken, ScheduleVersion::game($seat->game));
        $request = fn ($token) => $this->postJson(self::BASE.'3/substitute', [
            'to_analyst_id'=>8,'reason'=>'後台指定代班','revision_token'=>$token,
        ]);
        $request($adminToken)->assertConflict();
        $request(ScheduleVersion::assignment($seat))->assertRedirect();
        $this->assertDatabaseHas('ppb_line_manuscript_states',['assignment_id'=>3,'open_substitute'=>0]);
        $portal = app(\App\Services\Ppb\Line\AnalystPortal::class);
        self::assertSame([], $portal->picks(7,'2026-12','upload'));
        self::assertSame([], $portal->messagePicks(7,'short'));
        $this->sendManuscript(3,false,['revision_token'=>$open])->assertClientError();
        $this->sendMessageManuscript(3,false,['revision_token'=>$open])->assertClientError();
        $this->assertDatabaseHas('ppb_assignments',['id'=>3,'current_analyst_id'=>8]);
        $this->assertDatabaseCount('ppb_substitutions',1);
        $this->assertDatabaseCount('ppb_evaluation_attendance',0);
        Http::assertNothingSent();
    }

    public function test_schedule_combines_native_and_archived_long_links_without_ids_or_duplicates(): void
    {
        $this->businessDatabase();
        DB::statement('ALTER TABLE ppb_games ADD COLUMN has_long_article INT DEFAULT 1');
        DB::statement('CREATE TABLE ppb_legacy_wp_articles (game_id INTEGER, source_pick_id INTEGER, wp_link TEXT)');
        $this->staff();
        $path = 'https://v2.csdatw.xyz/admin/games?match_no=G1';
        $native = 'https://csdatw.com/20261222-l-d8a996d2-2890-47d5-96e4-a55145beb56e/';
        $legacy = 'https://csdatw.com/1218_l01/';
        DB::table('ppb_submissions')->where('kind','long')->update(['recommend_pick'=>'30966']);
        DB::table('ppb_submissions')->where('kind','pick')->update(['recommend_pick'=>'https://csdatw.com/short/']);
        $this->get($path)->assertOk()->assertSee('尚未提供長文連結')->assertDontSee('href="30966"', false)
            ->assertDontSee('href="https://csdatw.com/short/"', false);
        DB::table('ppb_submissions')->where('id',1)->update(['status'=>'submitted', 'recommend_pick'=>$native]);
        $this->get($path)->assertOk()->assertSee('href="'.$native.'" target="_blank"', false)->assertDontSee('尚未提供長文連結');
        DB::table('ppb_legacy_pick_contents')->insert(['source_pick_id'=>71,'game_id'=>1,'kind'=>'long','recommend_pick'=>$legacy]);
        DB::table('ppb_legacy_wp_articles')->insert(['source_pick_id'=>71,'game_id'=>1,'wp_link'=>$legacy]);
        DB::table('ppb_submissions')->where('id',2)->update(['recommend_pick'=>$legacy]);
        $html = $this->get($path)->assertOk()->getContent();
        foreach ([$native, $legacy] as $url) self::assertSame(1, substr_count($html, 'href="'.$url.'"'));
        DB::table('ppb_submissions')->where('kind','long')->update(['recommend_pick'=>'https://csdatw.com.evil.invalid/']);
        $this->get($path)->assertOk()->assertSee('href="'.$legacy.'"', false)->assertDontSee('href="https://csdatw.com.evil.invalid/"', false);
    }

    public function test_empty_shift_opens_then_liff_takeover_appears_on_the_admin_card(): void
    {
        $this->businessDatabase();
        DB::statement('CREATE TABLE ppb_legacy_wp_articles (game_id INTEGER, source_pick_id INTEGER, wp_link TEXT)');
        DB::table('ppb_assignments')->where('kind','long')->delete();
        DB::table('ppb_submissions')->delete();
        DB::table('ppb_assignments')->where('id',3)->update(['original_analyst_id'=>8,'current_analyst_id'=>8]);
        DB::table('ppb_games')->update(['recommended_at'=>now('UTC')->addHours(24),'starts_at'=>now('UTC')->addHours(24)]);
        $this->staff();
        $url='https://v2.csdatw.xyz/admin/games?match_no=G1';
        $page=$this->get($url)->assertOk()->assertSee('title="點擊開放代班">推薦＋短文',false);
        $revision=$page->viewData('offers')[3]['revision'];
        $this->postJson(self::BASE.'3/line-offer',['open'=>1,'revision_token'=>$revision])->assertOk();
        $this->get($url)->assertOk()->assertSee('點擊取消開放代班')->assertSee('尚未推薦')->assertDontSee('( 代');
        $choices=app(\App\Services\Ppb\Line\AnalystPortal::class)->messagePicks(7,'short');
        self::assertStringStartsWith('【代班】',$choices[0]['label']);
        $this->get('https://v2.csdatw.xyz/liff/upload')->assertOk()->assertSee('【代班】');
        $this->sendManuscript(3)->assertOk();
        $this->assertDatabaseHas('ppb_assignments',['id'=>3,'original_analyst_id'=>8,'current_analyst_id'=>7]);
        $this->assertDatabaseHas('ppb_substitutions',['assignment_id'=>3,'from_analyst_id'=>8,'to_analyst_id'=>7]);
        $this->assertDatabaseHas('ppb_evaluation_attendance',['game_id'=>1,'subject_id'=>8,'attendance_status'=>2]);
        $this->assertDatabaseHas('ppb_line_manuscript_states',['assignment_id'=>3,'open_substitute'=>0]);
        $this->get($url)->assertOk()->assertSee('推大分( 代Synthetic 8 )')
            ->assertSee('ppb-shift-label ppb-shift-label-substitute', false)->assertDontSee('data-offer-url="',false);
        Http::assertNothingSent();
    }

    public static function shiftSubmissionCases(): array
    {
        return [
            'linked empty short' => ['pick', true, 'legacy_imported', '', '', true],
            'linked empty bonus' => ['bonus', true, 'legacy_imported', null, '  ', true],
            'unlinked empty short' => ['pick', false, 'legacy_imported', '', '', true],
            'unlinked archived text' => ['bonus', false, 'legacy_imported', '', '舊分析', false],
            'linked archived text' => ['pick', true, 'legacy_imported', '', '舊分析', false],
            'linked local text' => ['bonus', true, 'legacy_imported', '新版分析', '', false],
            'recommendation only' => ['pick', true, 'legacy_imported', '', '', false, ['recommend_pick'=>'主勝']],
            'embedded content' => ['bonus', true, 'legacy_imported', '', '', false, ['content_body'=>'{"_ppb_legacy_pick_v1":true,"short_analysis":"舊稿"}']],
            'submitted with checksum' => ['pick', true, 'submitted', '已投稿', '', false],
            'submitted even if blank' => ['bonus', true, 'submitted', '', '', false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('shiftSubmissionCases')]
    public function test_shift_and_detail_allow_only_empty_imports(
        string $kind, bool $linked, string $status, ?string $analysis, string $archived, bool $canOffer, array $changes = []
    ): void {
        $this->businessDatabase();
        $this->staff();
        DB::statement('CREATE TABLE ppb_legacy_wp_articles (game_id INTEGER, source_pick_id INTEGER, wp_link TEXT)');
        DB::table('ppb_assignments')->where('kind','long')->delete();
        DB::table('ppb_submissions')->where('kind','long')->delete();
        DB::table('ppb_assignments')->where('id',3)->update(['kind'=>$kind, 'slot_no'=>1]);
        $imported = $status === 'legacy_imported';
        if ($imported) {
            DB::table('ppb_legacy_pick_contents')->insert(['source_pick_id'=>103,'game_id'=>1,'kind'=>$kind,
                'legacy_analyst_id'=>7,'short_analysis'=>$archived,'recommend_pick'=>'','legacy_is_substitute'=>0]);
        } elseif ($analysis !== '') {
            DB::table('ppb_line_manuscript_states')->insert(['assignment_id'=>3,'content_sha256'=>hash('sha256',$analysis)]);
        }
        DB::table('ppb_submissions')->where('id',3)->update($changes + [
            'assignment_id'=>$linked ? 3 : null, 'status'=>$status, 'kind'=>$kind, 'recommend_pick'=>'',
            'analysis_text'=>$analysis, 'legacy_source_pick_id'=>$imported ? 103 : null,
            'content_body'=>$imported ? '{"_ppb_legacy_pick_v1":true}' : null,
        ]);
        $before = DB::table('ppb_submissions')->sole();
        $url = 'https://v2.csdatw.xyz/admin/games';
        $index = $this->get($url.'?match_no=G1')->assertOk();
        $detail = $this->get($url.'/1')->assertOk();
        $offerUrl = self::BASE.'3/line-offer';
        if ($canOffer) {
            $index->assertSee('data-offer-url="'.$offerUrl.'"',false)->assertSee('點擊開放代班');
            $detail->assertSee('action="'.$offerUrl.'"',false)->assertSee('開放代班');
            $this->postJson($offerUrl,['open'=>true,'revision_token'=>$index->viewData('offers')[3]['revision']])
                ->assertOk()->assertJsonPath('open_substitute',true);
            $this->get($url.'/1')->assertOk()->assertSee('取消開放');
        } else {
            $index->assertDontSee($offerUrl,false);
            $detail->assertDontSee($offerUrl,false);
        }
        self::assertEquals($before, DB::table('ppb_submissions')->sole());
        Http::assertNothingSent();
    }
}
