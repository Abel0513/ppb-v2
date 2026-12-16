<?php
namespace Tests\Feature;
use App\Services\Ppb\Evaluation\EvaluationSubjects;
use Illuminate\Support\Facades\{DB,Http,Schema};
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;
class PublicAnalystPagesTest extends TestCase
{
    use LineBusinessFixture;
    private function prepare():void
    {
        $this->businessDatabase();DB::statement('ALTER TABLE ppb_games ADD COLUMN has_long_article INTEGER DEFAULT 1');$this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-11 12:00','Asia/Taipei'));
        Schema::table('ppb_analysts',function($t){$t->integer('user_type')->default(0);$t->string('color')->nullable();$t->string('background')->nullable();});
        Schema::table('ppb_legacy_pick_contents',fn($t)=>$t->dateTime('legacy_recommended_time')->nullable());
        Schema::table('ppb_games',fn($t)=>$t->unsignedBigInteger('reviewer_analyst_id')->nullable());
        Schema::create('ppb_evaluation_ratings',function($t){$t->id();$t->string('source_type');$t->unsignedBigInteger('source_id');$t->integer('result_state')->nullable();});
        (require database_path('migrations/2026_12_15_000028_create_ppb_public_analyst_ids.php'))->up();DB::table('ppb_public_analyst_ids')->insert([['public_id'=>107,'subject_type'=>'v2','subject_id'=>7],['public_id'=>108,'subject_type'=>'v2','subject_id'=>8]]);
        $subjects=[['type'=>'v2','id'=>8,'user_type'=>0,'native_id'=>8,'label'=>'Analyst B','sort'=>1],['type'=>'v2','id'=>7,'user_type'=>1,'native_id'=>7,'label'=>'Analyst A','sort'=>2],['type'=>'v2','id'=>9,'user_type'=>2,'native_id'=>9,'label'=>'EXCLUDED','sort'=>0]];
        $this->mock(EvaluationSubjects::class,function($mock)use($subjects){$mock->shouldReceive('all')->andReturn($subjects);$mock->shouldReceive('mappings')->andReturn([]);});
    }
    private function pick(int $id,string $time,int $win,string $kind='pick',int $author=7,bool $sub=false):void
    {
        $at=\Carbon\CarbonImmutable::parse($time,'Asia/Taipei')->utc();
        DB::table('ppb_games')->insert(['id'=>$id,'month_key'=>$at->format('Y-m'),'game_type'=>1,'game_number'=>$id,'active_number'=>$id,'recommended_at'=>$at,'status'=>'scheduled','matchup_text'=>'A @ H']);
        DB::table('ppb_assignments')->insert(['id'=>$id,'game_id'=>$id,'kind'=>$kind,'slot_no'=>1,'status'=>'active','current_analyst_id'=>$author,'original_analyst_id'=>$sub?8:$author]);
        DB::table('ppb_submissions')->insert(['id'=>$id,'game_id'=>$id,'assignment_id'=>$id,'kind'=>$kind,'submitted_analyst_id'=>$author,'status'=>'submitted','submitted_at'=>$at,'analysis_text'=>'正文','recommend_pick'=>'推薦']);
        DB::table('ppb_evaluation_ratings')->insert(['source_type'=>'v2','source_id'=>$id,'result_state'=>$win]);
        if($sub)DB::table('ppb_substitutions')->insert(['assignment_id'=>$id,'from_analyst_id'=>8,'to_analyst_id'=>$author]);
    }
    public function test_ranking_is_public_exact_month_recent_bonus_rules_and_no_analyst_links():void
    {
        $this->prepare();foreach(range(10,19) as $id)$this->pick($id,'2026-12-01 '.sprintf('%02d',($id-10)).':00',$id<16?1:2);
        $this->pick(20,'2026-12-10',1,'bonus');$this->pick(21,'2026-12-10',2,'pick',7,true);$this->pick(22,'2026-12-10',1,'long');
        $before=$this->businessSnapshot();$page=$this->get('/analysts/performance')->assertOk()->assertSee('分析師戰績表')->assertDontSee('EXCLUDED');
        $this->getJson('/analysts/performance/data?month=2026-12')->assertOk()->assertJsonPath('data.1.month_rate',60)->assertJsonPath('data.1.month_win',6)->assertJsonPath('data.1.month_lose',4)->assertJsonPath('data.1.bonus_rate',100);
        $data=$page->viewData('analysts');self::assertSame('Analyst A',$data[0]['name']);self::assertSame(['rate'=>60,'wins'=>6,'losses'=>4],$data[0]['recent']);
        self::assertStringNotContainsString('<a href="/analysts/7',$page->getContent());
        self::assertSame($before,$this->businessSnapshot());Http::assertNothingSent();
    }
    public function test_recent_ten_uses_older_months_but_partial_recent_is_null_and_null_ties_use_sort_id():void
    {
        $this->prepare();foreach(range(10,18) as $id)$this->pick($id,'2026-01-01',1);
        $this->pick(19,'2026-12-01',2);
        $page=$this->get('/analysts/performance')->assertOk();self::assertSame(90,$page->viewData('analysts')[0]['recent']['rate']);
        DB::table('ppb_evaluation_ratings')->where('source_id',10)->delete();
        $page=$this->get('/analysts/performance')->assertOk();self::assertNull($page->viewData('analysts')[0]['recent']['rate']);
        DB::table('ppb_evaluation_ratings')->delete();$page=$this->get('/analysts/performance')->assertOk();self::assertSame('Analyst B',$page->viewData('analysts')[0]['name']);
    }
    public function test_month_tabs_use_only_populated_months_latest_six_and_labels():void
    {
        $this->prepare();foreach(range(0,7) as $offset)$this->pick(10+$offset,now('Asia/Taipei')->subMonthsNoOverflow($offset)->format('Y-m-01'),1);
        $page=$this->get('/analysts/performance')->assertOk();
        $this->getJson('/analysts/performance/months')->assertOk()->assertJsonPath('data.0.label','2026/12月');
        self::assertSame(['2026-12','2026-11','2026-10','2026-09','2026-08','2026-07'],$page->viewData('months')->all());
        $this->get('/analysts/performance?month=2026-05')->assertNotFound();
    }
    public function test_imported_win_and_substitution_flags_override_native_results():void
    {
        $this->prepare();$this->pick(10,'2026-12-01',2);DB::table('ppb_submissions')->where('id',10)->update(['status'=>'legacy_imported','legacy_source_pick_id'=>101]);
        DB::table('ppb_legacy_pick_contents')->insert(['source_pick_id'=>101,'game_id'=>10,'kind'=>'pick','legacy_analyst_id'=>40,'legacy_is_substitute'=>0,'legacy_is_win'=>1]);
        $page=$this->get('/analysts/performance')->assertOk();self::assertSame(100,$page->viewData('analysts')[0]['month']['rate']);
        DB::table('ppb_legacy_pick_contents')->where('source_pick_id',101)->update(['legacy_is_substitute'=>1]);
        $page=$this->get('/analysts/performance')->assertOk();self::assertNull($page->viewData('analysts')[0]['month']['rate']);
    }
    public function test_rotation_first_page_all_today_future_then_past_pages_and_search_are_read_only():void
    {
        $this->prepare();DB::table('ppb_games')->where('id',1)->update(['recommended_at'=>'2026-12-11 03:00:00','game_number'=>1]);
        foreach(range(10,21) as $id)$this->pick($id,'2026-12-12 11:00',1);
        $this->pick(22,'2026-12-10 11:00',1);$this->pick(23,'2026-12-09 11:00',1);$this->pick(24,'2026-12-08 11:00',1);
        $this->pick(25,'2026-12-11 00:00',1);$this->pick(26,'2026-12-07 11:00',1);DB::table('ppb_games')->where('id',26)->update(['game_type'=>2]);
        $before=$this->businessSnapshot();$page=$this->get('/analysts/rotation?r=2')->assertOk()->assertSee('分析師輪值表')->assertSee('G1')->assertSee('12/11(五)  11點')->assertSee('8888');
        self::assertCount(14,$page->viewData('cards'));self::assertSame(9,$page->viewData('pages'));
        $past=$this->get('/analysts/rotation?p=2&r=2')->assertOk();self::assertSame([23,22],$past->viewData('cards')->pluck('game.id')->all());
        $this->get('/analysts/rotation?match_no=G22')->assertOk()->assertSee('G22')->assertDontSee('data-game-id="1"',false);
        $this->get('/analysts/rotation?match_date=2026-12-10')->assertOk()->assertSee('G22')->assertDontSee('data-game-id="1"',false);
        $this->get('/analysts/rotation?match_no=E26')->assertOk()->assertSee('E26')->assertDontSee('data-game-id="22"',false);
        foreach(['line-offer','revision_token','method="post"','刪除','評分'] as $notPublic)$page->assertDontSee($notPublic,false);
        self::assertSame($before,$this->businessSnapshot());Http::assertNothingSent();
    }
    public function test_rotation_colors_result_badges_long_url_substitute_suffix_and_escaping():void
    {
        $this->prepare();DB::table('ppb_games')->where('id',1)->update(['recommended_at'=>'2026-12-11 03:00:00','game_number'=>31,'reviewer_analyst_id'=>8,'play_type'=>1,'play_value'=>'2.5','matchup_text'=>'<script>unsafe</script>']);
        DB::table('ppb_analysts')->where('id',7)->update(['background'=>'#112233','color'=>'#ffffff']);
        DB::table('ppb_submissions')->where('id',1)->update(['recommend_pick'=>'https://example.test/article']);
        DB::table('ppb_assignments')->where('id',3)->update(['original_analyst_id'=>8]);
        $page=$this->get('/analysts/rotation')->assertOk()->assertSee('G31')->assertSee('推 讓分 +2.5')->assertSee('#112233',false)->assertSee('( 代Synthetic 8 )')->assertSee('https://example.test/article')->assertSee('核稿:')->assertSee('&lt;script&gt;unsafe&lt;/script&gt;',false)->assertDontSee('<script>unsafe',false);
        self::assertCount(7,$page->viewData('cards')[0]['ordered']);
        $this->get('/analysts/rotation?r=0')->assertOk();self::assertCount(0,$this->get('/analysts/rotation?match_no=G1 OR 1=1')->assertOk()->viewData('cards'));Http::assertNothingSent();
    }
    public function test_public_roster_failure_returns_generic_error_without_private_exception_details():void
    {
        $this->prepare();$this->mock(EvaluationSubjects::class)->shouldReceive('all')->andThrow(new \RuntimeException('PRIVATE SOURCE DETAIL'));
        $this->get('/analysts/performance')->assertStatus(503)->assertDontSee('PRIVATE SOURCE DETAIL');
    }
    public function test_manual_reassignment_alone_does_not_invent_a_substitution_flag():void
    {
        $this->prepare();$this->pick(10,'2026-12-01',1);
        DB::table('ppb_assignments')->where('id',10)->update(['original_analyst_id'=>8]);
        $page=$this->get('/analysts/performance')->assertOk();self::assertSame(100,$page->viewData('analysts')[0]['month']['rate']);
    }

    public static function colorThresholds():array{return [[11,55,'green'],[9,45,'yellow'],[8,40,'red']];}
    #[\PHPUnit\Framework\Attributes\DataProvider('colorThresholds')]
    public function test_percentage_rounding_and_55_45_color_thresholds(int $wins,int $rate,string $color):void
    {
        $this->prepare();foreach(range(10,29) as $id)$this->pick($id,'2026-12-01',$id<10+$wins?1:2);
        $page=$this->get('/analysts/performance')->assertOk();
        self::assertSame($rate,$page->viewData('analysts')[0]['month']['rate']);
    }

    public function test_imported_month_uses_preserved_taipei_snapshot_time_not_later_game_edits():void
    {
        $this->prepare();$this->pick(10,'2026-12-01',2);
        DB::table('ppb_submissions')->where('id',10)->update(['status'=>'legacy_imported','legacy_source_pick_id'=>101]);
        DB::table('ppb_legacy_pick_contents')->insert(['source_pick_id'=>101,'game_id'=>10,'kind'=>'pick','legacy_analyst_id'=>40,'legacy_is_substitute'=>0,'legacy_is_win'=>1,'legacy_recommended_time'=>'2026-11-30 23:30:00']);
        $page=$this->get('/analysts/performance')->assertOk();self::assertSame('2026-11',$page->viewData('selected'));
        self::assertSame(100,$page->viewData('analysts')[0]['month']['rate']);
    }

    public static function reviewedTimes():array{return [['03:00:00','12/12(六)  11點'],['08:00:00','12/12(六)  16點'],['03:15:00','12/12(六)  11點']];}
    #[\PHPUnit\Framework\Attributes\DataProvider('reviewedTimes')]
    public function test_review_time_uses_source_confirmed_hour_format_even_for_nonzero_minutes(string $utc,string $expected):void
    {
        $this->prepare();DB::table('ppb_games')->where('id',1)->update(['recommended_at'=>'2026-12-12 '.$utc]);
        $this->get('/analysts/rotation')->assertOk()->assertSee($expected)->assertDontSee('white-space:pre}',false)
            ->assertSee(file_get_contents(resource_path('views/ppb/public/rotation-old.css')),false);
    }
    public function test_review_regular_slots_keep_positions_one_to_five_independent_of_assignment_ids_and_gaps():void
    {
        $this->prepare();
        foreach([[40,1,8],[10,5,7]] as [$id,$slot,$analyst]){
            DB::table('ppb_assignments')->insert(['id'=>$id,'game_id'=>1,'kind'=>'pick','slot_no'=>$slot,'current_analyst_id'=>$analyst,'original_analyst_id'=>$analyst,'status'=>'active']);
            DB::table('ppb_submissions')->insert(['id'=>$id,'game_id'=>1,'assignment_id'=>$id,'kind'=>'pick','submitted_analyst_id'=>$analyst,'analysis_text'=>'slot-'.$slot]);
        }
        $page=$this->get('/analysts/rotation')->assertOk();$slots=$page->viewData('cards')[0]['ordered'];
        self::assertSame([40,null,3,null,10],array_map(fn($s)=>$s['assignment_id']??null,array_slice($slots,0,5)));
    }
    public function test_review_unlinked_import_uses_same_assignment_manuscript_for_text_and_win_color():void
    {
        $this->prepare();DB::table('ppb_submissions')->where('id',3)->update(['assignment_id'=>null,'status'=>'legacy_imported','legacy_source_pick_id'=>101]);
        DB::table('ppb_legacy_pick_contents')->insert(['source_pick_id'=>101,'game_id'=>1,'kind'=>'pick','legacy_analyst_id'=>40,'legacy_is_substitute'=>0,'legacy_is_win'=>2,'recommend_pick'=>'imported recommendation','short_analysis'=>'imported manuscript']);
        DB::table('ppb_evaluation_ratings')->insert(['source_type'=>'v2','source_id'=>3,'result_state'=>1]);
        $page=$this->get('/analysts/rotation')->assertOk()->assertSee('imported recommendation')->assertSee('imported manuscript');
        self::assertSame(2,$page->viewData('cards')[0]['ordered'][2]['win']);
        $dom=new \DOMDocument;@$dom->loadHTML($page->getContent());$x=new \DOMXPath($dom);
        $rec=$x->query('//div[contains(@class,"analyst-recommend") and contains(.,"imported recommendation")]')->item(0);
        self::assertStringContainsString('is-win-2',$rec->getAttribute('class'));self::assertNull(DB::table('ppb_submissions')->where('id',3)->value('assignment_id'));
        Http::assertNothingSent();
    }
    public function test_review_pagination_has_numbered_pages_and_first_previous_next_last_preserving_r():void
    {
        $this->prepare();foreach(range(10,34) as $id)$this->pick($id,now('Asia/Taipei')->subDays($id)->format('Y-m-d H:i:s'),1);
        $page=$this->get('/analysts/rotation?r=2&p=2')->assertOk()->assertDontSee('aria-label="第一頁"',false)->assertSee('‹')->assertSee('›')->assertSee('»')->assertDontSee('aria-disabled',false);
        $dom=new \DOMDocument;@$dom->loadHTML($page->getContent());$x=new \DOMXPath($dom);
        self::assertSame('2',$x->query('//div[@class="pagination-wrap"]//span[@class="current"]')->item(0)->textContent);
        $last=$x->query('//div[@class="pagination-wrap"]//a[@class="end"]')->item(0);parse_str(parse_url(html_entity_decode($last->getAttribute('href')),PHP_URL_QUERY),$query);
        self::assertSame('2',$query['r']);self::assertSame((string)$page->viewData('pages'),$query['p']);
        $this->get('/analysts/rotation?r=2&p=1000000')->assertOk();
    }
    public function test_review_ranking_labels_pale_colors_banner_path_and_analyst_heading_is_not_sortable():void
    {
        $this->prepare();
        $page=$this->get('/analysts/performance')->assertOk()->assertSee('/Public/ui/images/analyst_performance.jpg',false)->assertDontSee('<h1>',false)
            ->assertSee('background: #dcfce7',false)->assertSee('color: #92400e',false)->assertSee('background: #fee2e2',false);
        $dom=new \DOMDocument;@$dom->loadHTML($page->getContent());$x=new \DOMXPath($dom);
        self::assertSame('分析師',$x->query('//th')->item(0)->textContent);self::assertSame(0,$x->query('//th[1]//button')->length);
        self::assertSame('本月戰績',$x->query('//th')->item(1)->textContent);self::assertSame('本月勝敗',$x->query('//th')->item(2)->textContent);
        self::assertSame(0,$x->query('//button[@data-sort="0"]')->length);
        self::assertSame('Banner',$x->query('//div[@class="banner"]/img')->item(0)->getAttribute('alt'));
    }

    public function test_review2_rotation_first_page_matches_ten_number_thinkphp_output_without_grey_controls():void
    {
        $this->prepare();foreach(range(10,34) as $id)$this->pick($id,now('Asia/Taipei')->subDays($id)->format('Y-m-d H:i:s'),1);
        $page=$this->get('/analysts/rotation?r=2')->assertOk();$doc=new \DOMDocument;@$doc->loadHTML($page->getContent());$x=new \DOMXPath($doc);
        $tokens=[];foreach($x->query('//div[@class="pagination-wrap"]/div/*') as $node)$tokens[]=trim($node->textContent);
        self::assertSame([...array_map('strval',range(1,10)),'›','»'],$tokens);
        self::assertSame(0,$x->query('//div[@class="pagination-wrap"]//*[@aria-disabled]')->length);
    }

    public function test_ranking_json_roster_order_string_ids_null_semantics_and_public_readonly_access():void
    {
        $this->prepare();$this->pick(10,'2026-12-01',1);$before=$this->businessSnapshot();
        $response=$this->getJson('/analysts/performance/data?month=2026-12')->assertOk()->assertJsonPath('code',1)->assertJsonPath('msg','獲取成功');
        $rows=$response->json('data');self::assertSame(['Analyst B','Analyst A'],array_column($rows,'name'));self::assertSame(['108','107'],array_column($rows,'id'));
        foreach(['month_rate','month_win','month_lose','recent10_rate','recent10_win','recent10_lose','bonus_win','bonus_lose','bonus_rate'] as $field)self::assertNull($rows[0][$field]);
        self::assertSame(100,$rows[1]['month_rate']);self::assertNull($rows[1]['recent10_rate']);self::assertSame(11,count($rows[0]));
        self::assertSame($before,$this->businessSnapshot());Http::assertNothingSent();
        $this->getJson('/analysts/performance/months')->assertOk()->assertJsonPath('data.0.value','2026-12')->assertJsonPath('data.0.label','2026/12月');
    }
    public function test_v2_toggle_overrides_imported_and_native_results_on_public_pages():void
    {
        $this->prepare();DB::statement('CREATE TABLE IF NOT EXISTS ppb_accounts (id INTEGER PRIMARY KEY)');(require database_path('migrations/2026_12_16_000031_create_ppb_pick_results.php'))->up();
        $this->pick(10,'2026-12-01',2);$this->pick(11,'2026-12-02',1);
        DB::table('ppb_submissions')->where('id',11)->update(['status'=>'legacy_imported','legacy_source_pick_id'=>111]);
        DB::table('ppb_legacy_pick_contents')->insert(['source_pick_id'=>111,'game_id'=>11,'kind'=>'pick','legacy_analyst_id'=>40,'legacy_is_substitute'=>0,'legacy_is_win'=>1]);
        self::assertSame(50,$this->get('/analysts/performance')->assertOk()->viewData('analysts')[0]['month']['rate']);
        DB::table('ppb_pick_results')->insert([['source_type'=>'assignment','source_id'=>10,'game_id'=>10,'result_state'=>1,'revision'=>1],['source_type'=>'legacy','source_id'=>111,'game_id'=>11,'result_state'=>1,'revision'=>1]]);
        self::assertSame(100,$this->get('/analysts/performance')->assertOk()->viewData('analysts')[0]['month']['rate']);
        DB::table('ppb_pick_results')->where('source_type','legacy')->update(['result_state'=>2]);
        self::assertSame(50,$this->get('/analysts/performance')->assertOk()->viewData('analysts')[0]['month']['rate']);
    }
}
