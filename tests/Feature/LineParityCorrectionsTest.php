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
    public function test_owner_cannot_claim_own_open_short_or_long_and_no_absence_is_written(): void
    {
        $this->businessDatabase();
        $this->sendManuscript(3,true)->assertNotFound();
        foreach ([1,3] as $id) {
            DB::table('ppb_line_manuscript_states')->insert(['assignment_id'=>$id,'open_substitute'=>1]);
            self::assertFalse(collect(app(AnalystPortal::class)->picks(7,'2026-12',$id===1?'longtext':'upload'))->contains('pick_id',$id));
            $before=$this->businessSnapshot();$this->sendManuscript($id,$id===1)->assertNotFound();self::assertSame($before,$this->businessSnapshot());
        }
        self::assertSame(0,DB::table('ppb_evaluation_attendance')->count());self::assertSame(0,DB::table('ppb_substitutions')->count());
    }
    public function test_claim_preserves_manual_attendance_and_records_that_decision(): void
    {
        $this->businessDatabase();
        DB::table('ppb_assignments')->where('id',3)->update(['original_analyst_id'=>8,'current_analyst_id'=>8]);
        DB::table('ppb_submissions')->where('id',3)->update(['submitted_analyst_id'=>8]);
        DB::table('ppb_line_manuscript_states')->insert(['assignment_id'=>3,'open_substitute'=>1]);
        DB::table('ppb_evaluation_attendance')->insert(['subject_type'=>'v2','subject_id'=>8,'game_id'=>1,'attendance_status'=>1,'actor_id'=>71,'revision'=>9,'waived_submission_id'=>2]);
        $before=DB::table('ppb_evaluation_attendance')->get()->toJson();$this->sendManuscript(3)->assertOk();
        self::assertSame($before,DB::table('ppb_evaluation_attendance')->get()->toJson());
        $event=json_decode(DB::table('ppb_schedule_events')->where('event','line.manuscript_submitted')->value('detail_json'),true);
        self::assertTrue($event['absence']['manual_preserved']);self::assertSame(1,$event['absence']['attendance_status']);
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
    public function test_ambiguous_sentinel_requires_attendance_evidence_and_lower_window(): void
    {
        $this->businessDatabase();DB::table('ppb_legacy_pick_contents')->insert(['source_pick_id'=>80,'game_id'=>1,'kind'=>'pick','legacy_analyst_id'=>88,'legacy_is_substitute'=>1]);
        DB::table('ppb_submissions')->where('id',3)->update(['legacy_source_pick_id'=>80,'status'=>'legacy_imported']);
        $a=\App\Models\PpbAssignment::find(3);$p=app(AnalystPortal::class);self::assertFalse($p->open($a));
        DB::table('ppb_evaluation_attendance')->insert(['subject_type'=>'legacy','subject_id'=>1,'game_id'=>1,'attendance_status'=>2]);self::assertFalse($p->open($a->fresh()));
        DB::table('ppb_evaluation_attendance')->update(['attendance_status'=>1]);self::assertTrue($p->open($a->fresh()));
        DB::table('ppb_games')->where('id',1)->update(['recommended_at'=>now('UTC')->subHour()->subSecond()]);self::assertFalse($p->open($a->fresh()));
        DB::table('ppb_games')->where('id',1)->update(['recommended_at'=>now('UTC')]);DB::table('ppb_legacy_pick_contents')->update(['legacy_analyst_id'=>1]);self::assertFalse($p->open($a->fresh()));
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
