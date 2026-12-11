<?php
namespace Tests\Feature;
use Illuminate\Support\Facades\{DB,Http};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

class OwnerLateRecordTest extends TestCase
{
    use LineBusinessFixture;
    private function prepare(string $time='11:15:00'):void
    {
        $this->businessDatabase();$this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-11 '.$time,'Asia/Taipei'));
        DB::table('ppb_games')->where('id',1)->update(['recommended_at'=>now('UTC')]);
        DB::table('ppb_submissions')->update(['recommend_pick'=>null,'analysis_text'=>null]);
    }
    public static function times():array{return [['11:15:00',true],['16:15:59',true],['11:14:59',false],['11:16:00',false],['16:00:00',false],['11:00:00',false]];}
    #[DataProvider('times')]
    public function test_d22_only_the_two_taipei_minutes_write(string $time,bool $write):void
    {
        $this->prepare($time);$this->artisan('ppb:record-late')->assertSuccessful();
        self::assertSame($write?2:0,DB::table('ppb_evaluation_attendance')->count());Http::assertNothingSent();
    }
    public static function windows():array{return [[-5400,true],[5400,true],[-5401,false],[5401,false]];}
    #[DataProvider('windows')]
    public function test_d22_between_includes_both_5400_second_edges(int $offset,bool $write):void
    {
        $this->prepare();DB::table('ppb_games')->where('id',1)->update(['recommended_at'=>now('UTC')->addSeconds($offset)]);
        $this->artisan('ppb:record-late')->assertSuccessful();self::assertSame($write?2:0,DB::table('ppb_evaluation_attendance')->count());
    }
    public static function contents():array{return [[null,null,true],['','',true],[" \t\n","\r\n ",true],['0','',false],['','0',false],['推薦','',false],['','內容',false]];}
    #[DataProvider('contents')]
    public function test_d22_both_trimmed_fields_must_be_empty_for_all_kinds(?string $rec,?string $body,bool $write):void
    {
        $this->prepare();DB::table('ppb_assignments')->where('id',3)->update(['kind'=>'bonus']);DB::table('ppb_submissions')->where('id',3)->update(['kind'=>'bonus']);
        DB::table('ppb_submissions')->update(['recommend_pick'=>$rec,'analysis_text'=>$body]);
        $this->artisan('ppb:record-late')->assertSuccessful();self::assertSame($write?2:0,DB::table('ppb_evaluation_attendance')->count());
        self::assertSame($write?3:0,DB::table('ppb_schedule_events')->where('event','late.recorded')->count());Http::assertNothingSent();
    }
    public static function substitutions():array{return [['open'],['imported_open'],['changed_owner'],['history']];}
    #[DataProvider('substitutions')]
    public function test_d22_open_and_substituted_assignments_are_excluded(string $case):void
    {
        $this->prepare();DB::table('ppb_assignments')->where('id','!=',3)->update(['status'=>'cancelled']);
        if($case==='open')DB::table('ppb_line_manuscript_states')->insert(['assignment_id'=>3,'open_substitute'=>true]);
        if($case==='changed_owner')DB::table('ppb_assignments')->where('id',3)->update(['original_analyst_id'=>8]);
        if($case==='history')DB::table('ppb_substitutions')->insert(['assignment_id'=>3,'from_analyst_id'=>8,'to_analyst_id'=>7]);
        if($case==='imported_open'){
            DB::table('ppb_legacy_pick_contents')->insert(['source_pick_id'=>30,'game_id'=>1,'kind'=>'pick','legacy_is_substitute'=>1]);
            DB::table('ppb_submissions')->where('id',3)->update(['legacy_source_pick_id'=>30]);
        }
        $this->artisan('ppb:record-late')->assertSuccessful();self::assertSame(0,DB::table('ppb_evaluation_attendance')->count());
    }
    public function test_d22_overwrites_absence_including_cancelled_games_but_preserves_manual_waiver():void
    {
        $this->prepare();
        DB::table('ppb_evaluation_attendance')->insert([
            ['game_id'=>1,'subject_type'=>'v2','subject_id'=>7,'attendance_status'=>2,'revision'=>3,'waived_submission_id'=>null],
            ['game_id'=>1,'subject_type'=>'v2','subject_id'=>8,'attendance_status'=>null,'revision'=>4,'waived_submission_id'=>2],
        ]);
        $this->artisan('ppb:record-late')->assertSuccessful();
        self::assertSame(1,DB::table('ppb_evaluation_attendance')->where('subject_id',7)->value('attendance_status'));
        $waiver=DB::table('ppb_evaluation_attendance')->where('subject_id',8)->sole();self::assertNull($waiver->attendance_status);self::assertSame(4,$waiver->revision);
        self::assertSame('WAIVER_UNVERIFIED',json_decode(DB::table('ppb_schedule_events')->where('event','late.skipped')->value('detail_json'),true)['code']);
        DB::table('ppb_games')->where('id',1)->update(['status'=>'cancelled']);$before=(array)$waiver;
        $this->artisan('ppb:record-late')->assertSuccessful();self::assertSame($before,(array)DB::table('ppb_evaluation_attendance')->where('subject_id',8)->sole());
        self::assertSame(1,DB::table('ppb_evaluation_attendance')->where('subject_id',7)->value('attendance_status'));
        self::assertSame(7,DB::table('ppb_evaluation_attendance')->where('subject_id',7)->value('revision'));
        self::assertSame(4,DB::table('ppb_schedule_events')->where('event','late.recorded')->count());
        self::assertSame(0,DB::table('ppb_schedule_events')->where('detail_json','like','%CANCELLED_UNVERIFIED%')->count());Http::assertNothingSent();
    }
    public function test_d22_missing_submission_counts_empty_but_imported_nonempty_content_does_not():void
    {
        $this->prepare();DB::table('ppb_assignments')->where('id',2)->update(['status'=>'cancelled']);
        DB::table('ppb_submissions')->where('id',1)->delete();
        DB::table('ppb_legacy_pick_contents')->insert(['source_pick_id'=>30,'game_id'=>1,'kind'=>'pick','legacy_is_substitute'=>0,'short_analysis'=>'已匯入內容','recommend_pick'=>'']);
        DB::table('ppb_submissions')->where('id',3)->update(['status'=>'legacy_imported','legacy_source_pick_id'=>30]);
        $this->artisan('ppb:record-late')->assertSuccessful();self::assertSame(1,DB::table('ppb_schedule_events')->where('event','late.recorded')->count());
        self::assertSame(1,json_decode(DB::table('ppb_schedule_events')->where('event','late.recorded')->value('detail_json'),true)['assignment_id']);Http::assertNothingSent();
    }
    public function test_verified_d22_scheduler_is_due_only_at_1115_and_1615_taipei():void
    {
        $this->prepare();$events=collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())->filter(fn($e)=>str_contains((string)$e->command,'ppb:record-late'));
        foreach(['11:00:00'=>0,'11:14:00'=>0,'11:15:00'=>1,'11:16:00'=>0,'16:00:00'=>0,'16:15:00'=>1,'16:16:00'=>0] as $time=>$count){
            $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-11 '.$time,'Asia/Taipei'));
            self::assertCount($count,$events->filter(fn($e)=>$e->isDue(app())));
        }
    }
}
