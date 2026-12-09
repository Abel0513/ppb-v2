<?php
namespace Tests\Feature;

use App\Services\Ppb\Line\AnalystPortal;
use Illuminate\Support\Facades\DB;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

class LineStatsWindowTest extends TestCase
{
    use LineBusinessFixture;
    public function test_stats_uses_taipei_three_month_window_and_excludes_future_results(): void
    {
        $this->businessDatabase();DB::table('ppb_submissions')->delete();DB::table('ppb_assignments')->delete();
        DB::statement('CREATE TABLE ppb_evaluation_ratings (source_id INTEGER PRIMARY KEY,source_type TEXT,result_state INTEGER)');
        foreach([[2,'2026-09-30 16:00:00',1],[3,'2026-09-30 15:59:59',2],[4,'2026-12-31 15:59:59',2],[5,'2026-12-31 16:00:00',1]] as [$id,$date,$result]){
            DB::table('ppb_games')->insert(['id'=>$id,'recommended_at'=>$date,'status'=>'scheduled']);
            DB::table('ppb_assignments')->insert(['id'=>$id,'game_id'=>$id,'current_analyst_id'=>7,'original_analyst_id'=>7,'kind'=>'pick','status'=>'active']);
            DB::table('ppb_submissions')->insert(['id'=>$id,'game_id'=>$id,'assignment_id'=>$id,'submitted_analyst_id'=>7,'kind'=>'pick','status'=>'submitted','submitted_at'=>$date]);
            DB::table('ppb_evaluation_ratings')->insert(['source_id'=>$id,'source_type'=>'v2','result_state'=>$result]);
        }
        $stats=app(AnalystPortal::class)->stats(7,'2026-12');
        self::assertSame(['from'=>'2026-10-01','until_exclusive'=>'2027-01-01'],$stats['coverage']);self::assertSame(['wins'=>0,'losses'=>1,'rate'=>0],$stats['month']);self::assertSame(['outcome'=>2,'count'=>1],$stats['streak']);
        $this->get('https://v2.csdatw.xyz/liff/stats?month=2026-12')->assertOk()->assertSee('2026-10-01')->assertSee('2027-01-01')->assertSee('近十場／連續結果限此範圍');
    }
}
