<?php
namespace Tests\Feature;

use App\Services\Ppb\Line\AnalystPortal;
use Illuminate\Support\Facades\{DB, Http};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

class LineLegacyRulesTest extends TestCase
{
    use LineBusinessFixture;
    public static function windows(): array
    {
        return ['short expired'=>[false,-3601,false], 'short lower inclusive'=>[false,-3600,true],
            'short after recommendation'=>[false,-1800,true], 'short upper inclusive'=>[false,86400,true],
            'short beyond upper bound'=>[false,86401,false], 'long expired'=>[true,-3601,false],
            'long lower inclusive'=>[true,-3600,true], 'long no upper bound'=>[true,86400*60,true]];
    }
    #[DataProvider('windows')]
    public function test_only_lists_apply_the_recommendation_window(bool $long,int $seconds,bool $allowed): void
    {
        $this->businessDatabase();$id=$long?1:3;
        DB::table('ppb_games')->where('id',1)->update(['recommended_at'=>now('UTC')->addSeconds($seconds)]);
        $p=app(AnalystPortal::class)->picks(7,'2000-01',$long?'longtext':'upload');
        self::assertSame($allowed,collect($p)->contains('pick_id',$id));
        $this->sendManuscript($id,$long)->assertOk();
        self::assertSame('pending',DB::table('ppb_line_manuscript_states')->where('assignment_id',$id)->value('wp_status'));
        Http::assertNothingSent();
    }
    #[\PHPUnit\Framework\Attributes\TestWith([11])]
    #[\PHPUnit\Framework\Attributes\TestWith([16])]
    public function test_lists_use_one_hour_even_around_attendance_batches(int $hour): void
    {
        $this->businessDatabase();
        $portal = app(AnalystPortal::class);
        $batch = \Carbon\CarbonImmutable::parse("2026-12-31 $hour:00", 'Asia/Taipei');
        foreach ([-30, 0, 30] as $offset) {
            $this->travelTo($batch->addMinutes($offset));
            foreach ([3601, 3600, 3599] as $age) {
                DB::table('ppb_games')->where('id', 1)->update(['recommended_at'=>now('UTC')->subSeconds($age)]);
                foreach (['upload'=>3, 'longtext'=>1] as $page=>$id) {
                    $list = $portal->picks(7, '2026-12', $page);
                    self::assertSame($age <= 3600, collect($list)->contains('pick_id', $id));
                    $menu = $portal->messagePicks(7, $page === 'upload' ? 'short' : 'long');
                    self::assertSame($age < 3600, collect($menu)->contains('id', $id));
                }
            }
        }
    }

    public function test_resubmission_after_window_still_checks_revision(): void
    {
        $this->businessDatabase();$revision=$this->token(3);
        $this->sendManuscript(3)->assertOk();
        DB::table('ppb_submissions')->where('assignment_id',3)->update(['status'=>'approved']);
        DB::table('ppb_games')->where('id',1)->update(['wp_locked_at'=>now()]);
        $this->sendManuscript(3,false,['short_analysis'=>'覆寫已核准但不動編號'])->assertOk();
        self::assertSame('覆寫已核准但不動編號',DB::table('ppb_submissions')->where('id',3)->value('analysis_text'));
        self::assertNotNull(DB::table('ppb_games')->value('wp_locked_at'));
        $this->sendManuscript(3,false,['revision_token'=>$revision])->assertConflict();
        $revision=$this->token(3);
        $this->travel(2)->hours();$this->travel(1)->seconds();
        $this->sendManuscript(3,false,['revision_token'=>$revision,'short_analysis'=>'跨窗修改'])->assertOk();
        $this->assertDatabaseHas('ppb_submissions',['assignment_id'=>3,'analysis_text'=>'跨窗修改']);Http::assertNothingSent();
    }
    public function test_open_substitute_claim_is_atomic_closes_offer_and_records_original_absence(): void
    {
        $this->businessDatabase();
        DB::table('ppb_assignments')->insert(['id'=>4,'game_id'=>1,'current_analyst_id'=>8,'original_analyst_id'=>8,'kind'=>'bonus','slot_no'=>4,'status'=>'active']);
        DB::table('ppb_line_manuscript_states')->insert(['assignment_id'=>4,'open_substitute'=>1,'created_at'=>now(),'updated_at'=>now()]);
        $portal=app(AnalystPortal::class);self::assertTrue(collect($portal->picks(7,'2026-12','upload'))->contains('pick_id',4));
        self::assertContains(4,array_column($portal->messagePicks(7,'short'),'id'));
        self::assertFalse(collect($portal->picks(7,'2026-12','schedule'))->contains('pick_id',4));
        $this->sendManuscript(4,false,['author_id'=>8])->assertUnprocessable()->assertJsonValidationErrors('author_id');
        $request=['request_id'=>(string)\Illuminate\Support\Str::uuid(),'revision_token'=>$this->token(4)];
        $this->sendMessageManuscript(4,false,$request)->assertOk();
        $this->sendMessageManuscript(4,false,$request)->assertOk();
        self::assertSame(7,DB::table('ppb_assignments')->where('id',4)->value('current_analyst_id'));
        self::assertSame(8,DB::table('ppb_assignments')->where('id',4)->value('original_analyst_id'));
        self::assertSame(7,DB::table('ppb_submissions')->where('assignment_id',4)->value('submitted_analyst_id'));
        self::assertSame(1,DB::table('ppb_substitutions')->count());
        self::assertSame(2,DB::table('ppb_evaluation_attendance')->where('subject_id',8)->value('attendance_status'));
        self::assertSame(1,DB::table('ppb_evaluation_attendance')->count());
        self::assertFalse((bool)DB::table('ppb_line_manuscript_states')->where('assignment_id',4)->value('open_substitute'));
        self::assertFalse(collect($portal->picks(8,'2026-12','upload'))->contains('pick_id',4));
        self::assertTrue(collect($portal->picks(7,'2026-12','schedule'))->firstWhere('pick_id',4)['is_substitute']===1);
        $this->withSession(['ppb_line_identity'=>$this->lineIdentity(8)]);
        $this->sendManuscript(4)->assertNotFound();Http::assertNothingSent();
    }
    public function test_archived_open_sentinel_is_not_completed_substitution_and_archive_is_immutable(): void
    {
        $this->businessDatabase();
        DB::table('ppb_legacy_pick_contents')->insert(['source_pick_id'=>80,'game_id'=>1,'kind'=>'pick','legacy_analyst_id'=>88,'legacy_is_substitute'=>1,'recommend_pick'=>'原推薦','short_analysis'=>'原短文<script>bad</script>']);
        DB::table('ppb_assignments')->where('id',3)->update(['current_analyst_id'=>8,'original_analyst_id'=>8]);
        DB::table('ppb_submissions')->where('id',3)->update(['submitted_analyst_id'=>8,'legacy_source_pick_id'=>80,'status'=>'legacy_imported']);
        DB::table('ppb_evaluation_attendance')->insert(['subject_type'=>'legacy','subject_id'=>1,'game_id'=>1,'attendance_status'=>1]);
        $archive=DB::table('ppb_legacy_pick_contents')->get()->toJson();
        self::assertContains(3,array_column(app(AnalystPortal::class)->messagePicks(7,'short'),'id'));
        self::assertTrue(collect(app(AnalystPortal::class)->picks(7,'2026-12','upload'))->contains('pick_id',3));
        $this->sendMessageManuscript(3)->assertOk();
        self::assertSame($archive,DB::table('ppb_legacy_pick_contents')->get()->toJson());
        self::assertSame(80,DB::table('ppb_submissions')->where('id',3)->value('legacy_source_pick_id'));
        self::assertFalse(app(AnalystPortal::class)->open(\App\Models\PpbAssignment::find(3)));
        $this->sendMessageManuscript(3)->assertOk();self::assertSame(1,DB::table('ppb_substitutions')->count());
        $maps=app(\App\Services\Ppb\Evaluation\EvaluationSubjects::class)->mappings();self::assertSame(8,$maps[88]);
        $records=app(\App\Services\Ppb\Evaluation\LocalEvaluationData::class)->records();
        self::assertCount(1,$records);self::assertSame('v2',$records->first()['_source_type']);self::assertSame('v2:7',$records->first()['_author_key']);

    }
    public function test_schedule_has_no_future_month_ceiling_and_includes_claimed_substitutions(): void
    {
        $this->businessDatabase();DB::table('ppb_games')->where('id',1)->update(['recommended_at'=>now('UTC')->addMonths(3)]);
        self::assertCount(2,app(AnalystPortal::class)->picks(7,'2000-01','schedule'));
        self::assertCount(1,app(AnalystPortal::class)->picks(7,'2000-01','longtext'));
        self::assertCount(0,app(AnalystPortal::class)->picks(7,'2000-01','upload'));
        DB::table('ppb_assignments')->where('id',3)->update(['original_analyst_id'=>8]);
        self::assertCount(2,app(AnalystPortal::class)->picks(7,'2026-12','schedule'));
        self::assertSame(1,collect(app(AnalystPortal::class)->picks(7,'2026-12','schedule'))->firstWhere('pick_id',3)['is_substitute']);
    }
    public function test_claim_rolls_back_every_table_when_audit_fails(): void
    {
        $this->businessDatabase();
        DB::table('ppb_line_manuscript_states')->insert(['assignment_id'=>3,'open_substitute'=>1]);
        DB::table('ppb_assignments')->where('id',3)->update(['current_analyst_id'=>8,'original_analyst_id'=>8]);
        DB::table('ppb_submissions')->where('id',3)->update(['submitted_analyst_id'=>8]);
        $before=$this->businessSnapshot();
        $throw=true;DB::listen(function($q)use(&$throw){if($throw&&str_starts_with($q->sql,'insert into "ppb_schedule_events"'))throw new \RuntimeException('SYNTHETIC_AUDIT_FAILURE');});
        $this->sendMessageManuscript(3)->assertStatus(500);$throw=false;
        self::assertSame($before,$this->businessSnapshot());
        self::assertSame(8,DB::table('ppb_assignments')->where('id',3)->value('current_analyst_id'));
        self::assertSame(0,DB::table('ppb_substitutions')->count());self::assertSame(0,DB::table('ppb_evaluation_attendance')->count());
        self::assertTrue((bool)DB::table('ppb_line_manuscript_states')->where('assignment_id',3)->value('open_substitute'));
    }
    public function test_open_long_only_uses_long_page_and_endpoint_with_no_upper_limit(): void
    {
        $this->businessDatabase();DB::table('ppb_line_manuscript_states')->insert(['assignment_id'=>2,'open_substitute'=>1]);
        self::assertFalse(collect(app(AnalystPortal::class)->picks(7,'2026-12','upload'))->contains('pick_id',2));
        self::assertFalse(collect(app(AnalystPortal::class)->picks(7,'2026-12','longtext'))->contains('pick_id',2));
        $this->sendManuscript(2)->assertNotFound();
        DB::table('ppb_games')->where('id',1)->update(['recommended_at'=>now('UTC')->addDays(30)]);
        $this->sendManuscript(2,true)->assertNotFound();
        DB::table('ppb_assignments')->where('id',2)->update(['current_analyst_id'=>7]);
        DB::table('ppb_submissions')->where('assignment_id',2)->update(['submitted_analyst_id'=>7]);
        $this->sendManuscript(2,true)->assertOk();
        self::assertSame(7,DB::table('ppb_submissions')->where('assignment_id',2)->value('submitted_analyst_id'));
        self::assertSame('long',DB::table('ppb_submissions')->where('assignment_id',2)->value('kind'));
    }
    public function test_videos_include_next_month_across_taipei_year_boundary(): void
    {
        $this->businessDatabase();DB::statement('CREATE TABLE ppb_evaluation_videos (id INTEGER PRIMARY KEY,scheduled_at DATETIME,cancelled INT,guest_1 TEXT,guest_2 TEXT,guest_3 TEXT,week_no INT,sport_label TEXT,host_name TEXT,editor_name TEXT)');
        foreach([[1,'2026-12-30 15:00:00','v2:7'],[2,'2026-12-31 00:00:00','v2:7'],[3,'2026-12-31 16:00:00','v2:7'],[4,'2026-12-31 00:00:00','v2:8'],[5,'2027-01-30 16:00:00','v2:7']] as [$id,$date,$guest])
            DB::table('ppb_evaluation_videos')->insert(['id'=>$id,'scheduled_at'=>$date,'guest_1'=>$guest,'host_name'=>'Synthetic 7','cancelled'=>0]);
        $rows=app(AnalystPortal::class)->videos(7,'2000-01');self::assertCount(2,$rows);self::assertSame('2027-01-01 00:00',$rows[1]['date']);self::assertSame('2026-12-31 08:00',$rows[0]['date']);
    }

    public function test_schedule_page_lists_by_recommended_time_and_excludes_exactly_one_hour_ago_like_query_schedule(): void
    {
        // PIP:619-627 querySchedule: recommended_time > now-1h (strict), ORDER BY recommended_time ASC.
        $this->businessDatabase();
        $now = \Carbon\CarbonImmutable::now('UTC');
        DB::table('ppb_games')->where('id', 1)->update(['recommended_at' => $now->addHours(5)]);
        foreach ([2 => $now->addHours(2), 3 => $now->subHour(), 4 => $now->subHour()->addSecond()] as $id => $at) {
            $g = (array) DB::table('ppb_games')->where('id', 1)->first();
            DB::table('ppb_games')->insert(array_replace($g, ['id' => $id, 'recommended_at' => $at, 'game_number' => $id, 'active_number' => $id]));
        }
        foreach ([11 => 2, 12 => 3, 13 => 4] as $aid => $gid) {
            DB::table('ppb_assignments')->insert(['id' => $aid, 'game_id' => $gid, 'current_analyst_id' => 7, 'original_analyst_id' => 7, 'kind' => 'pick', 'status' => 'active', 'slot_no' => 1]);
            DB::table('ppb_assignments')->insert(['id' => $aid + 10, 'game_id' => $gid, 'current_analyst_id' => 7, 'original_analyst_id' => 7, 'kind' => 'long', 'status' => 'active', 'slot_no' => 1]);
        }
        $portal = app(AnalystPortal::class);
        $rows = $portal->picks(7, '2026-12', 'schedule');
        // Game 4 (now-1h+1s) is earliest; game 2 (id 2, +2h) comes before game 1 (id 1, +5h) despite its lower id.
        self::assertSame([4, 2, 1], array_values(array_unique(array_column($rows, 'gid'))));
        self::assertNotContains(3, array_column($rows, 'gid'), 'recommended_time equal to now-1h is not > now-1h');
        // Upload and longtext pages keep the >= window.
        self::assertContains(3, array_column($portal->picks(7, '2026-12', 'longtext'), 'gid'));
    }


    public function test_own_resubmission_closes_offer_without_absence_or_overwriting_late_record(): void
    {
        $this->businessDatabase();
        DB::table('ppb_line_manuscript_states')->insert(['assignment_id'=>3, 'open_substitute'=>1]);
        $this->sendManuscript(3)->assertOk();
        $this->assertDatabaseCount('ppb_evaluation_attendance', 0);
        $this->assertDatabaseHas('ppb_line_manuscript_states', ['assignment_id'=>3,'open_substitute'=>0]);

        DB::table('ppb_line_manuscript_states')->where('assignment_id',3)->update(['open_substitute'=>1]);
        DB::table('ppb_evaluation_attendance')->insert(['game_id'=>1, 'subject_type'=>'v2','subject_id'=>7, 'attendance_status'=>1,'revision'=>4]);
        $this->sendMessageManuscript(3)->assertOk();
        $this->assertDatabaseCount('ppb_substitutions', 0);
        $this->assertDatabaseHas('ppb_evaluation_attendance', ['subject_id'=>7,'attendance_status'=>1,'revision'=>4]);
        Http::assertNothingSent();
    }

}
