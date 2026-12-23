<?php
namespace Tests\Feature;

use App\Services\Ppb\Line\{AnalystPortal, LineManuscriptEffects};
use Illuminate\Support\Facades\{DB, Http};
use Illuminate\Http\Client\Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use Mockery;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

class LineParityCorrectionsTest extends TestCase
{
    use LineBusinessFixture;
    public static function ineligibleWriters(): array
    {
        return [[2, 'active', 'pick'], [3, 'active', 'bonus'], [0, 'inactive', 'pick']];
    }

    #[DataProvider('ineligibleWriters')]
    public function test_ineligible_writer_cannot_use_open_seat_or_stale_menu(int $type, string $status, string $kind): void
    {
        $this->businessDatabase();
        $portal = app(AnalystPortal::class);
        DB::table('ppb_assignments')->where('id', 3)->update(['kind'=>$kind, 'original_analyst_id'=>8, 'current_analyst_id'=>8]);
        DB::table('ppb_submissions')->where('id', 3)->update(['kind'=>$kind, 'submitted_analyst_id'=>8]);
        DB::table('ppb_line_manuscript_states')->insert(['assignment_id'=>3, 'open_substitute'=>1]);
        DB::table('ppb_analysts')->where('id', 7)->update(['user_type'=>1]);
        self::assertContains(3, array_column($portal->picks(7, '2026-12', 'upload'), 'pick_id'));
        self::assertContains(3, array_column($portal->messagePicks(7, 'short'), 'id'));
        $token = $this->token(3);

        DB::table('ppb_analysts')->where('id', 7)->update(['status'=>$status, 'user_type'=>$type]);
        self::assertSame([], $portal->picks(7, '2026-12', 'upload'));
        self::assertSame([], $portal->messagePicks(7, 'short'));
        $this->sendMessageManuscript(3, false, ['revision_token'=>$token])->assertNotFound();
        $this->sendManuscript(3, false, ['revision_token'=>$token])->assertClientError();
        $this->assertDatabaseHas('ppb_assignments', ['id'=>3, 'current_analyst_id'=>8]);
        $this->assertDatabaseHas('ppb_submissions', ['id'=>3, 'submitted_analyst_id'=>8]);
        $this->assertDatabaseHas('ppb_line_manuscript_states', ['assignment_id'=>3, 'open_substitute'=>1]);
        $this->assertDatabaseCount('ppb_substitutions', 0);
        $this->assertDatabaseCount('ppb_evaluation_attendance', 0);
    }

    public function test_liff_and_message_include_own_open_short_while_long_remains_own_only(): void
    {
        $this->businessDatabase();$portal=app(AnalystPortal::class);
        foreach([1,3] as $id)DB::table('ppb_line_manuscript_states')->insert(['assignment_id'=>$id,'open_substitute'=>1]);
        self::assertTrue(collect($portal->picks(7,'2026-12','upload'))->contains('pick_id',3));
        self::assertContains(3,array_column($portal->messagePicks(7,'short'),'id'));
        self::assertContains(1,array_column($portal->messagePicks(7,'long'),'id'));
        $this->sendManuscript(3)->assertOk();$this->sendManuscript(1,true)->assertOk();
        $this->assertDatabaseCount('ppb_evaluation_attendance', 0);
    }
    public function test_claim_overwrites_existing_late_or_manual_attendance_with_absence(): void
    {
        $this->businessDatabase();
        DB::table('ppb_assignments')->where('id',3)->update(['original_analyst_id'=>8,'current_analyst_id'=>8]);
        DB::table('ppb_submissions')->where('id',3)->update(['submitted_analyst_id'=>8]);
        DB::table('ppb_line_manuscript_states')->insert(['assignment_id'=>3,'open_substitute'=>1]);
        DB::table('ppb_evaluation_attendance')->insert(['subject_type'=>'v2','subject_id'=>8,'game_id'=>1,'attendance_status'=>1,'actor_id'=>71,'revision'=>9,'waived_submission_id'=>2]);
        $this->sendMessageManuscript(3)->assertOk();$row=DB::table('ppb_evaluation_attendance')->sole();
        self::assertSame(2,$row->attendance_status);self::assertSame(10,$row->revision);self::assertNull($row->waived_submission_id);
        $event=json_decode(DB::table('ppb_schedule_events')->where('event','line.manuscript_submitted')->value('detail_json'),true);
        self::assertSame(1,$event['absence']['before']['attendance_status']);self::assertSame(2,$event['absence']['attendance_status']);
    }
    public function test_approved_overwrite_is_labelled_for_reapproval_preserving_review_history(): void
    {
        $this->businessDatabase();DB::table('ppb_submissions')->where('id',3)->update(['status'=>'approved','reviewed_at'=>'2026-12-30 00:00:00','reviewed_by_account_id'=>71,'review_note'=>'原核准意見']);
        $this->sendManuscript(3)->assertOk();$s=DB::table('ppb_submissions')->where('id',3)->first();
        self::assertSame('submitted',$s->status);self::assertSame(71,$s->reviewed_by_account_id);self::assertSame('原核准意見',$s->review_note);
        self::assertSame('需重新核准',trim(view('ppb.partials.manuscript-state-label',['record'=>$s])->render()));
        self::assertSame(1,DB::table('ppb_schedule_events')->where('event','line.reapproval_required')->count());
    }
    public function test_effect_exception_cannot_turn_committed_manuscript_into_500_or_log_secret_text(): void
    {
        $this->businessDatabase();$effects=Mockery::mock(LineManuscriptEffects::class);
        $effects->shouldReceive('run')->once()->with(3,'short')->andThrow(new \RuntimeException('SYNTHETIC_PRIVATE_EXCEPTION'));
        $this->app->instance(LineManuscriptEffects::class,$effects);
        $this->sendManuscript(3)->assertOk()->assertJsonPath('publication_status','pending');
        self::assertSame('submitted',DB::table('ppb_submissions')->where('id',3)->value('status'));
        $event=DB::table('ppb_schedule_events')->where('event','line.effects_unavailable')->sole();
        self::assertStringNotContainsString('PRIVATE',$event->detail_json);self::assertSame(['assignment_id'=>3],json_decode($event->detail_json,true));
    }
    public function test_liff_listing_query_count_does_not_grow_with_assignment_count(): void
    {
        $this->businessDatabase();
        $portal = app(AnalystPortal::class);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-31 11:31:00', 'Asia/Taipei'));
        DB::table('ppb_games')->update(['recommended_at'=>now('UTC')->subMinutes(31)]);
        DB::table('ppb_submissions')->where('id',3)->update(['status'=>'submitted','submitted_at'=>now()]);
        $measure = function () use ($portal) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $rows = $portal->picks(7, '2026-12', 'upload');
            DB::disableQueryLog();
            return [count(DB::getQueryLog()), count($rows)];
        };
        $measure();
        [$queries, $before] = $measure();
        foreach (range(10, 29) as $id) {
            DB::table('ppb_assignments')->insert(['id'=>$id, 'game_id'=>1, 'current_analyst_id'=>7, 'original_analyst_id'=>7,
                'kind'=>'pick', 'slot_no'=>$id, 'status'=>'active']);
        }
        [$afterQueries, $after] = $measure();
        self::assertSame($before + 20, $after);
        self::assertSame($queries, $afterQueries);
        $list = collect($portal->picks(7, '2026-12', 'upload'))->keyBy('pick_id');
        self::assertTrue($list[3]['editable']);
        self::assertTrue($list[10]['editable']);
    }

    public function test_legacy_sentinel_opens_without_querying_attendance(): void
    {
        $this->businessDatabase();DB::table('ppb_legacy_pick_contents')->insert(['source_pick_id'=>80,'game_id'=>1,'kind'=>'pick','legacy_analyst_id'=>1,'legacy_is_substitute'=>1]);
        DB::table('ppb_submissions')->where('id',3)->update(['legacy_source_pick_id'=>80,'status'=>'legacy_imported']);
        $queries=[];DB::listen(function($q)use(&$queries){$queries[]=$q->sql;});
        self::assertTrue(app(AnalystPortal::class)->open(\App\Models\PpbAssignment::find(3)));
        self::assertFalse(collect($queries)->contains(fn($sql)=>str_contains($sql,'ppb_evaluation_attendance')));
    }
    public function test_effects_require_matching_saved_kind_and_submitted_type_before_wp(): void
    {
        $this->businessDatabase();$this->sendManuscript(1,true)->assertOk();$this->sendManuscript(3)->assertOk();
        config(['ppb_line.mode'=>'production','ppb_line.provider_id'=>'200','ppb_line.channel_id'=>'201','ppb_line.wp_publish_enabled'=>true,'ppb_line.wp_site'=>'https://csdatw.com','ppb_line.wp_user'=>'synthetic','ppb_line.wp_app_password'=>'synthetic']);
        Http::swap((new Factory)->preventStrayRequests()->fake(['*'=>Http::response(['post_id'=>123])]));
        $effects=app(LineManuscriptEffects::class);$effects->run(3,'short');$effects->run(1,'short');
        DB::table('ppb_submissions')->where('id',1)->update(['kind'=>'pick']);$effects->run(1,'long');Http::assertNothingSent();
        self::assertSame(0,DB::table('ppb_publications')->count());
    }
}
