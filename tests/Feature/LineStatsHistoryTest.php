<?php
namespace Tests\Feature;

use App\Services\Ppb\Line\AnalystPortal;
use Illuminate\Support\Facades\DB;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

class LineStatsHistoryTest extends TestCase
{
    use LineBusinessFixture;
    public function test_stats_keeps_older_history_for_recent_ten_and_twenty_result_streak(): void
    {
        $this->businessDatabase();DB::table('ppb_submissions')->delete();DB::table('ppb_assignments')->delete();
        DB::statement('CREATE TABLE ppb_evaluation_ratings (source_id INTEGER PRIMARY KEY,source_type TEXT,result_state INTEGER)');
        foreach(range(2,22) as $id){
            $bonus=$id===22;$date=$bonus?'2026-12-01 00:00:00':'2020-01-01 00:00:00';$kind=$bonus?'bonus':'pick';
            DB::table('ppb_games')->insert(['id'=>$id,'recommended_at'=>$date,'status'=>'scheduled']);
            DB::table('ppb_assignments')->insert(['id'=>$id,'game_id'=>$id,'current_analyst_id'=>7,'original_analyst_id'=>7,'kind'=>$kind,'status'=>'active']);
            DB::table('ppb_submissions')->insert(['id'=>$id,'game_id'=>$id,'assignment_id'=>$id,'submitted_analyst_id'=>7,'kind'=>$kind,'status'=>'submitted','submitted_at'=>$date]);
            DB::table('ppb_evaluation_ratings')->insert(['source_id'=>$id,'source_type'=>'v2','result_state'=>$bonus?2:1]);
        }
        $stats=app(AnalystPortal::class)->stats(7,'2026-12');
        self::assertSame(['wins'=>10,'losses'=>0,'rate'=>100],$stats['recent10']);
        self::assertSame(['outcome'=>1,'count'=>20],$stats['streak']);
        self::assertSame(['wins'=>0,'losses'=>1,'rate'=>0],$stats['bonus']);
        self::assertSame(['wins'=>null,'losses'=>null,'rate'=>null],$stats['month']);
        self::assertArrayNotHasKey('coverage',$stats);
        $this->get('https://v2.csdatw.xyz/liff/stats?month=2026-12')->assertNotFound()->assertDontSee('查詢範圍')->assertDontSee('近十場／連續結果限此範圍');
    }
}
