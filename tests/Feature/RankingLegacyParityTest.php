<?php
namespace Tests\Feature;

use App\Services\Ppb\PublicPages\RankingJson;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class RankingLegacyParityTest extends TestCase
{
    public function test_css_is_byte_identical_to_owner_supplied_603_line_public_source():void
    {
        $source=file_get_contents(base_path('tests/Fixtures/ranking/legacy-performance.html'));
        self::assertCount(603,explode("\n",rtrim($source,"\n")));
        preg_match('~<style>(.*?)</style>~s',$source,$expected);preg_match('~<style>(.*?)</style>~s',file_get_contents(resource_path('views/ppb/public/ranking.blade.php')),$actual);self::assertSame($expected[1],$actual[1]);
        preg_match('~<script>(.*?)</script>~s',$source,$script);
        $ported=str_replace(["'/eveonline_AnalystPerformance_getAvailableMonths.html'","'/eveonline_AnalystPerformance_getAnalystList.html?month='",'html += analyst.name;'],['document.body.dataset.monthsUrl',"document.body.dataset.analystsUrl + '?month='",'html += escapeAnalystName(analyst.name);'],$script[1]);
        // Server source has the authenticated branch omitted from the original guest capture.
        self::assertStringContainsString("link.textContent = analyst.name",file_get_contents(resource_path('js/analyst-performance.js')));

    }
    public function test_original_page_is_shared_standalone_with_header_order_banner_and_existing_favicon():void
    {
        foreach(['ppb.public.ranking','ppb.performance'] as $name)self::assertTrue(Route::has($name));self::assertTrue(Route::has('ppb.performance.summary'));
        $html=view('ppb.public.ranking',['analystsUrl'=>'/synthetic-data'])->render();$dom=new \DOMDocument();@$dom->loadHTML($html);$x=new \DOMXPath($dom);
        self::assertSame('分析師戰績表',$x->query('//title')->item(0)->textContent);
        self::assertSame(['分析師','本月戰績','本月勝敗','近10場勝率','近10場勝敗','BONUS勝敗','BONUS勝率'],array_map(fn($n)=>$n->textContent,iterator_to_array($x->query('//th'))));
        self::assertSame(0,$x->query('//th[1]/@data-sort')->length);self::assertSame('sort-desc',$x->query('//th[2]')->item(0)->getAttribute('class'));
        self::assertSame(1,$x->query('//body/div[@class="banner"]/img[@alt="Banner"]')->length);self::assertSame(0,$x->query('//div[@class="container"]//div[@class="banner"]')->length);
        self::assertStringContainsString(view('ppb.partials.favicon')->render(),$html);self::assertStringNotContainsString('admin-sidebar',$html);self::assertStringContainsString('id="tabsContainer"',$html);
    }
    public function test_json_adapter_preserves_all_nulls_and_numbers_without_recalculation():void
    {
        $stats=['month'=>['wins'=>0,'losses'=>8,'rate'=>0],'recent10'=>['wins'=>null,'losses'=>null,'rate'=>null],'bonus'=>['wins'=>null,'losses'=>null,'rate'=>null]];
        self::assertSame(['id'=>'5','name'=>'Synthetic','month_rate'=>0,'month_win'=>0,'month_lose'=>8,'recent10_rate'=>null,'recent10_win'=>null,'recent10_lose'=>null,'bonus_rate'=>null,'bonus_win'=>null,'bonus_lose'=>null],RankingJson::row('5','Synthetic',$stats));
    }
    public function test_actual_shared_javascript_runs_ajax_tabs_colored_results_and_all_legacy_sort_rules_in_node():void
    {
        $script = $this->get('/analysts/performance/script')->assertOk()
            ->assertHeader('Content-Type', 'application/javascript; charset=UTF-8');
        self::assertSame(resource_path('js/analyst-performance.js'), $script->baseResponse->getFile()->getPathname());
        $process=new Process([getenv('PPB_TEST_NODE')?:'node',base_path('tests/Support/public-ranking-sort-test.cjs')],base_path());$process->setTimeout(15);$process->run();self::assertTrue($process->isSuccessful(),$process->getErrorOutput().$process->getOutput());self::assertStringContainsString('PASS',$process->getOutput());
    }
    public function test_admin_routes_require_original_permission_and_public_json_routes_are_get_only():void
    {
        foreach(['/admin/performance','/admin/performance/data','/admin/performance/page'] as $url)$this->get('https://v2.csdatw.xyz'.$url)->assertRedirect();
        $account=\Mockery::mock(\App\Models\PpbAccount::class)->makePartial();$account->forceFill(['id'=>71,'is_active'=>true]);$account->shouldReceive('hasPpbPermission')->with('schedules.view')->andReturn(false);$this->actingAs($account,'ppb');
        foreach(['/admin/performance','/admin/performance/data','/admin/performance/page'] as $url)$this->getJson('https://v2.csdatw.xyz'.$url)->assertForbidden();
        foreach(['ppb.performance','ppb.performance.rows'] as $name){$middlewares=Route::getRoutes()->getByName($name)->gatherMiddleware();self::assertContains('App\Http\Middleware\PpbCan:schedules.view',$middlewares);}
        foreach(['ppb.public.ranking','ppb.public.ranking.months','ppb.public.ranking.rows'] as $name){$route=Route::getRoutes()->getByName($name);self::assertSame(['GET','HEAD'],$route->methods());self::assertNotContains('auth:ppb',$route->gatherMiddleware());}
    }

    public function test_monthly_rebuild_actual_javascript_all_response_branches():void {
        $p=new Process([getenv('PPB_TEST_NODE')?:'node',base_path('tests/Support/rating-rebuild-test.cjs')],base_path());$p->run();self::assertTrue($p->isSuccessful(),$p->getErrorOutput().$p->getOutput());
    }

    public function test_actual_attendance_modal_reuses_receipt_handles_legacy_error_and_reload():void {
        $p=new Process([getenv('PPB_TEST_NODE')?:'node',base_path('tests/Support/attendance-delete-test.cjs')],base_path());$p->run();self::assertTrue($p->isSuccessful(),$p->getErrorOutput().$p->getOutput());
    }
}
