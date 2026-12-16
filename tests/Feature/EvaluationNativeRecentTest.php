<?php
namespace Tests\Feature;

use App\Services\Ppb\Evaluation\EvaluationService;
use Illuminate\Support\Facades\DB;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

class EvaluationNativeRecentTest extends TestCase
{
    use LineBusinessFixture;
    public function test_recent_pages_past_two_thousand_substitutes_preserving_waiver_order_and_old_results(): void
    {
        $this->businessDatabase();DB::table('ppb_submissions')->delete();DB::table('ppb_assignments')->delete();
        DB::statement('CREATE TABLE ppb_evaluation_ratings (source_id INTEGER PRIMARY KEY,source_type TEXT,subject_type TEXT,subject_id INT,result_state INT)');
        foreach([[2,8,'2026-12-01 00:00:00'],[3,7,'2000-01-01 00:00:00']] as [$id,$original,$time]){
            DB::table('ppb_games')->insert(['id'=>$id,'recommended_at'=>$time]);
            DB::table('ppb_assignments')->insert(['id'=>$id,'game_id'=>$id,'original_analyst_id'=>$original,'current_analyst_id'=>7,'kind'=>'pick']);
        }
        $submissions=$ratings=[];
        foreach(range(1,2027) as $id){
            $game=$id<=2002?2:3;
            $submissions[]=['id'=>$id,'assignment_id'=>$game,'game_id'=>$game,'submitted_analyst_id'=>7,'kind'=>'pick','status'=>'submitted','submitted_at'=>'2000-01-01 00:00:00'];
            $ratings[]=['source_id'=>$id,'source_type'=>'v2','subject_type'=>'v2','subject_id'=>7,'result_state'=>1];
        }
        foreach(array_chunk($submissions,400) as $chunk)DB::table('ppb_submissions')->insert($chunk);
        foreach(array_chunk($ratings,400) as $chunk)DB::table('ppb_evaluation_ratings')->insert($chunk);
        DB::table('ppb_evaluation_attendance')->insert(['game_id'=>2,'subject_type'=>'v2','subject_id'=>8,'waived_submission_id'=>1500]);
        $read=fn()=>(new \ReflectionMethod(EvaluationService::class,'nativeRecent'))->invoke(app(EvaluationService::class),['type'=>'v2','id'=>7,'native_id'=>7]);
        $rows=$read();self::assertSame([1500,...range(2027,2009)],array_column($rows,'id'));
        self::assertCount(20,$rows);self::assertSame('2000-01-01 08:00:00',$rows[1]['recommended_time']);
        DB::table('ppb_submissions')->where('id','>',2005)->update(['status'=>'draft']);
        self::assertSame([1500,2005,2004,2003],array_column($read(),'id'));
        DB::table('ppb_evaluation_attendance')->delete();DB::table('ppb_submissions')->where('id','>',2002)->update(['status'=>'draft']);
        self::assertSame([],$read());
    }
    public function test_recent_uses_the_v2_toggle_before_the_rating_result(): void
    {
        $this->businessDatabase();DB::table('ppb_submissions')->delete();DB::table('ppb_assignments')->delete();
        DB::statement('CREATE TABLE ppb_evaluation_ratings (source_id INTEGER PRIMARY KEY,source_type TEXT,subject_type TEXT,subject_id INT,result_state INT)');
        DB::statement('CREATE TABLE IF NOT EXISTS ppb_accounts (id INTEGER PRIMARY KEY)');(require database_path('migrations/2026_12_16_000031_create_ppb_pick_results.php'))->up();
        foreach([2,3,4] as $id){
            DB::table('ppb_games')->insert(['id'=>$id,'recommended_at'=>'2026-12-0'.$id.' 00:00:00']);
            DB::table('ppb_assignments')->insert(['id'=>$id,'game_id'=>$id,'original_analyst_id'=>7,'current_analyst_id'=>7,'kind'=>'pick']);
            DB::table('ppb_submissions')->insert(['id'=>$id,'assignment_id'=>$id,'game_id'=>$id,'submitted_analyst_id'=>7,'kind'=>'pick','status'=>'submitted','submitted_at'=>'2026-12-01 00:00:00']);
        }
        DB::table('ppb_evaluation_ratings')->insert([['source_id'=>2,'source_type'=>'v2','subject_type'=>'v2','subject_id'=>7,'result_state'=>1],['source_id'=>3,'source_type'=>'v2','subject_type'=>'v2','subject_id'=>7,'result_state'=>1]]);
        DB::table('ppb_pick_results')->insert([['source_type'=>'assignment','source_id'=>3,'game_id'=>3,'result_state'=>0,'revision'=>1],['source_type'=>'assignment','source_id'=>4,'game_id'=>4,'result_state'=>2,'revision'=>1]]);
        $rows=(new \ReflectionMethod(EvaluationService::class,'nativeRecent'))->invoke(app(EvaluationService::class),['type'=>'v2','id'=>7,'native_id'=>7]);
        self::assertSame([[4,2],[2,1]],array_map(fn($r)=>[$r['id'],$r['is_win']],$rows));
    }
}
