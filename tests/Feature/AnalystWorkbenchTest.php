<?php
namespace Tests\Feature;
use App\Services\Ppb\Line\AnalystWorkbench;
use Illuminate\Support\Facades\{DB,Http};
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;
class AnalystWorkbenchTest extends TestCase
{
    use LineBusinessFixture;
    private function prepare():void
    {
        $this->businessDatabase();$this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-11 12:00:00','Asia/Taipei'));
        DB::table('ppb_games')->where('id',1)->update(['recommended_at'=>'2026-12-11 05:00:00','starts_at'=>'2026-12-11 06:00:00']);
    }
    public function test_all_assigned_games_appear_without_submissions_and_only_my_short_bonus_are_editable_on_page_one():void
    {
        $this->prepare();DB::table('ppb_assignments')->insert(['id'=>4,'game_id'=>1,'kind'=>'bonus','slot_no'=>1,'current_analyst_id'=>7,'original_analyst_id'=>7,'status'=>'active']);DB::table('ppb_submissions')->delete();
        $html=$this->get('https://v2.csdatw.xyz/liff/analyst')->assertOk()->getContent();
        self::assertSame(1,substr_count($html,'data-game-id="1"'));self::assertSame(2,substr_count($html,'<form data-workbench-autosave'));
        self::assertSame(2, substr_count($html, 'data-save-status'));
        self::assertStringContainsString('data-pick-id="3"',$html);self::assertStringContainsString('data-pick-id="4"',$html);
        self::assertStringNotContainsString('data-workbench-autosave id="pick_form_1"',$html);self::assertStringNotContainsString('data-pick-id="2"',$html);self::assertStringContainsString('data-long-upload',$html);
        foreach(['pick:3','bonus:1','long:1'] as $key)self::assertStringContainsString('data-slot="'.$key.'"',$html);Http::assertNothingSent();
    }
    public function test_ulf_paging_today_boundary_ten_per_page_and_remaining_descending_then_ascending():void
    {
        $this->prepare();DB::table('ppb_assignments')->delete();DB::table('ppb_submissions')->delete();DB::table('ppb_games')->delete();
        foreach(range(1,14) as $id){
            $time=$id<=11?\Carbon\CarbonImmutable::parse('2026-12-11 13:00:00','Asia/Taipei')->addMinutes($id-1):\Carbon\CarbonImmutable::parse('2026-12-10 23:59:59','Asia/Taipei')->subDays($id-12);
            DB::table('ppb_games')->insert(['status'=>'scheduled','id'=>$id,'recommended_at'=>$time->utc(),'starts_at'=>$time->addHour()->utc(),'game_type'=>1,'game_number'=>$id]);
            DB::table('ppb_assignments')->insert(['id'=>$id,'game_id'=>$id,'kind'=>'pick','slot_no'=>1,'status'=>'active','current_analyst_id'=>7,'original_analyst_id'=>7]);
        }
        DB::table('ppb_assignments')->insert(['id'=>15,'game_id'=>11,'kind'=>'long','slot_no'=>1,'status'=>'active','current_analyst_id'=>7,'original_analyst_id'=>7]);
        $first=app(AnalystWorkbench::class)->page(7,1);self::assertSame(range(1,10),$first['cards']->pluck('game.id')->all());
        $second=app(AnalystWorkbench::class)->page(7,2);self::assertSame([14,13,12,11],$second['cards']->pluck('game.id')->all());self::assertSame(2,$second['pages']);
        $this->get('https://v2.csdatw.xyz/liff/analyst?page=1')->assertOk()->assertSee('<form data-workbench-autosave',false);
        $this->get('https://v2.csdatw.xyz/liff/analyst?page=2')->assertOk()->assertDontSee('id="pick_form_11"',false)
            ->assertDontSee('data-long-upload data-pick-id="15"',false)->assertDontSee('data-revision="'.$this->token(11).'"',false)
            ->assertDontSee('id="pick_form_12"',false)->assertSee('data-assignment-id="12"',false);
        $this->postJson('https://v2.csdatw.xyz/liff/upload/autosave',['revision_token'=>$this->token(12),'pick_id'=>12,'recommend_pick'=>'過去班','short_analysis'=>'過期'])->assertUnprocessable();
        $this->postJson('https://v2.csdatw.xyz/analyst/autosave',['revision_token'=>$this->token(11),'pick_id'=>11,'recommend_pick'=>'主勝','short_analysis'=>'第二頁'])->assertUnprocessable();
        $this->postJson('https://v2.csdatw.xyz/analyst/longtext',['revision_token'=>$this->token(15),'pick_id'=>15,'text'=>'第二頁','request_id'=>(string)\Illuminate\Support\Str::uuid()])->assertUnprocessable();
        $this->assertDatabaseCount('ppb_submissions',0);
        Http::assertNothingSent();
    }
    public function test_substitute_suffix_is_display_only_and_never_part_of_editable_or_saved_values():void
    {
        $this->prepare();DB::table('ppb_assignments')->where('id',3)->update(['original_analyst_id'=>8]);DB::table('ppb_submissions')->where('id',3)->update(['recommend_pick'=>'推薦原文','analysis_text'=>'短文原文']);
        $page=$this->get('https://v2.csdatw.xyz/liff/analyst')->assertOk();$page->assertSee('( 代Synthetic 8 )')->assertSee('value="推薦原文"',false)->assertDontSee('value="推薦原文( 代',false);
        DB::table('ppb_games')->update(['starts_at'=>now('UTC')]);
        $this->get('https://v2.csdatw.xyz/analyst')->assertOk()->assertSee('data-workbench-autosave')->assertSee('data-long-upload data-pick-id',false);
        $this->postJson('https://v2.csdatw.xyz/liff/upload/autosave',['revision_token'=>$this->token(3),'pick_id'=>3,'recommend_pick'=>'推薦原文!','short_analysis'=>'短文原文'])
            ->assertUnprocessable()->assertJsonPath('errors.kickoff.0','此場比賽已開賽，無法上傳。');
        self::assertSame('推薦原文',DB::table('ppb_submissions')->where('id',3)->value('recommend_pick'));
        DB::table('ppb_games')->where('id',1)->update(['starts_at'=>now('UTC')->addHour()]);
        $this->postJson('https://v2.csdatw.xyz/liff/upload/autosave',['revision_token'=>$this->token(3),'pick_id'=>3,'recommend_pick'=>'推薦原文!','short_analysis'=>'短文原文'])->assertOk();
        self::assertSame('推薦原文!',DB::table('ppb_submissions')->where('id',3)->value('recommend_pick'));Http::assertNothingSent();
        self::assertSame(0,DB::table('ppb_evaluation_attendance')->count());
    }
    public function test_pages_after_the_first_take_ten_descending_records_then_display_each_page_ascending():void
    {
        $this->prepare();DB::table('ppb_submissions')->delete();DB::table('ppb_assignments')->delete();DB::table('ppb_games')->delete();
        foreach(range(1,25) as $id){
            $date=\Carbon\CarbonImmutable::parse('2026-12-11','Asia/Taipei');$time=$id<=10?$date->addMinutes($id):$date->subDays($id-10);
            DB::table('ppb_games')->insert(['status'=>'scheduled','id'=>$id,'recommended_at'=>$time->utc(),'starts_at'=>$time->addHour()->utc(),'game_type'=>1,'game_number'=>$id]);
            DB::table('ppb_assignments')->insert(['id'=>$id,'game_id'=>$id,'current_analyst_id'=>7,'original_analyst_id'=>7,'kind'=>'pick','slot_no'=>1,'status'=>'active']);
        }
        $service=app(AnalystWorkbench::class);self::assertSame(range(1,10),$service->page(7,1)['cards']->pluck('game.id')->all());
        self::assertSame(range(20,11),$service->page(7,2)['cards']->pluck('game.id')->all());
        self::assertSame(range(25,21),$service->page(7,3)['cards']->pluck('game.id')->all());self::assertSame(3,$service->page(7,3)['pages']);
    }
    public function test_page_one_ties_use_game_type_then_legacy_game_number():void
    {
        $this->prepare();DB::table('ppb_submissions')->delete();DB::table('ppb_assignments')->delete();DB::table('ppb_games')->delete();
        foreach([[1,1,9],[2,2,1],[3,1,2]] as [$id,$type,$number]){
            DB::table('ppb_games')->insert(['status'=>'scheduled','id'=>$id,'recommended_at'=>'2026-12-11 01:00:00','game_type'=>$type,'game_number'=>$number]);
            DB::table('ppb_assignments')->insert(['id'=>$id,'game_id'=>$id,'current_analyst_id'=>7,'original_analyst_id'=>7,'kind'=>'pick','slot_no'=>1,'status'=>'active']);
        }
        self::assertSame([3,1,2],app(AnalystWorkbench::class)->page(7,1)['cards']->pluck('game.id')->all());
    }
    public function test_unassigned_games_are_hidden_and_same_display_names_cannot_grant_editing():void
    {
        $this->prepare();DB::table('ppb_analysts')->where('id',8)->update(['display_name'=>'Synthetic 7']);
        DB::table('ppb_assignments')->where('id',2)->update(['kind'=>'pick']);DB::table('ppb_submissions')->where('id',2)->update(['kind'=>'pick']);
        DB::table('ppb_games')->insert(['id'=>2,'matchup_text'=>'OTHER_GAME_PRIVATE','recommended_at'=>'2026-12-11 03:00:00','game_type'=>1,'game_number'=>2]);
        DB::table('ppb_assignments')->insert(['id'=>5,'game_id'=>2,'kind'=>'pick','slot_no'=>1,'status'=>'active','current_analyst_id'=>8,'original_analyst_id'=>8]);
        $page=$this->get('https://v2.csdatw.xyz/liff/analyst')->assertOk();$page->assertDontSee('OTHER_GAME_PRIVATE')->assertDontSee('data-game-id="2"',false)->assertDontSee('data-pick-id="2"',false);
        $before=$this->businessSnapshot();$this->postJson('https://v2.csdatw.xyz/liff/upload/autosave',['revision_token'=>$this->token(3),'pick_id'=>5,'recommend_pick'=>'偽造','short_analysis'=>'不可寫他人班'])->assertNotFound();
        self::assertSame($before,$this->businessSnapshot());Http::assertNothingSent();
    }
    public function test_partial_today_page_is_filled_with_history_without_phantom_page():void
    {
        $this->prepare();DB::table('ppb_submissions')->delete();DB::table('ppb_assignments')->delete();DB::table('ppb_games')->delete();
        foreach([[1,'2026-12-11 00:00:00',1,1],[2,'2026-12-10 23:59:59',2,3],[3,'2026-12-10 23:59:59',1,2],[4,'2026-12-10 23:59:59',1,1]] as [$id,$time,$type,$number]){
            DB::table('ppb_games')->insert(['status'=>'scheduled','id'=>$id,'recommended_at'=>\Carbon\CarbonImmutable::parse($time,'Asia/Taipei')->utc(),'game_type'=>$type,'game_number'=>$number]);
            DB::table('ppb_assignments')->insert(['id'=>$id,'game_id'=>$id,'current_analyst_id'=>7,'original_analyst_id'=>7,'kind'=>'pick','slot_no'=>1,'status'=>'active']);
        }
        $first=app(AnalystWorkbench::class)->page(7,1);
        self::assertSame([1,4,3,2],$first['cards']->pluck('game.id')->all());
        self::assertSame(4,$first['total']);
        self::assertSame(1,$first['pages']);
        self::assertSame([],$first['pagination']['numbers']);
        self::assertSame(1,app(AnalystWorkbench::class)->page(7,2)['page']);
    }

    public function test_workbench_author_picker_uses_only_the_verified_four_legacy_ids_and_eligible_ordered_authors():void
    {
        $this->prepare();
        DB::statement('CREATE TABLE ppb_legacy_analyst_links (legacy_analyst_id INT,analyst_id INT)');
        DB::table('ppb_analysts')->where('id',7)->update(['user_type'=>0]);
        DB::table('ppb_analysts')->where('id',8)->update(['user_type'=>1,'author_id'=>18]);
        DB::table('ppb_analysts')->insert(['id'=>9,'name'=>'HIDDEN_AUTHOR','status'=>'active','user_type'=>3,'author_id'=>19]);
        config(['ppb_line.standalone_author_picker_analyst_ids'=>[3,5,35,49]]);
        foreach([3,5,35,49,50] as $legacy){
            DB::table('ppb_legacy_analyst_links')->delete();DB::table('ppb_legacy_analyst_links')->insert(['legacy_analyst_id'=>$legacy,'analyst_id'=>7]);
            $html=$this->get('https://v2.csdatw.xyz/analyst')->assertOk()->getContent();
            if($legacy===50){self::assertStringNotContainsString('id="lt-author"',$html);self::assertStringNotContainsString('id="nav-page3"',$html);continue;}
            if($legacy===35)self::assertStringNotContainsString('id="nav-page3"',$html);else self::assertStringContainsString('id="nav-page3"',$html);
            self::assertStringContainsString('id="lt-author"',$html);self::assertStringNotContainsString('HIDDEN_AUTHOR',$html);
            self::assertLessThan(strpos($html,'value="8"'),strpos($html,'value="7"'));
        }
        Http::assertNothingSent();
    }
    public function test_legacy_table_only_shows_my_rows_and_uses_legacy_dates_modals_styles_and_safe_content():void
    {
        $this->prepare();DB::table('ppb_assignments')->insert(['id'=>4,'game_id'=>1,'kind'=>'bonus','slot_no'=>1,'current_analyst_id'=>7,'original_analyst_id'=>8,'status'=>'active']);
        DB::table('ppb_assignments')->where('id',3)->update(['original_analyst_id'=>8]);
        DB::table('ppb_games')->where('id',1)->update(['recommended_at'=>'2026-12-11 03:00:00','play_type'=>1,'play_value'=>'2.5','matchup_text'=>'<script>unsafe</script>']);
        $html=$this->get('https://v2.csdatw.xyz/analyst')->assertOk()->getContent();
        foreach(['12/11(五)  11點','time-11','推 讓分 +2.5','( 代Synthetic 8 )','(Synthetic 8代)','data-label="推薦投注"','class="pick-table"','id="uploadModal"','id="ltModal"','value="117"','value="376"','font-awesome/4.7.0','Public/ui/images/LOGO3.png','Public/ui/images/user.png'] as $text)self::assertStringContainsString($text,$html);
        self::assertStringNotContainsString('data-assignment-id="2"',$html);self::assertStringNotContainsString('<script>unsafe</script>',$html);
        self::assertStringNotContainsString('即時廣播',$html);self::assertStringNotContainsString('世足每日精選',$html);
        self::assertStringNotContainsString('FORMAL_UNCHANGED',$html);self::assertStringNotContainsString('line_id',$html);
        $this->get('https://v2.csdatw.xyz/analyst?p=2')->assertOk()->assertSee('共 1 筆 / 第 1 頁');
        Http::assertNothingSent();
    }

    public function test_workbench_modal_javascript_uses_existing_v2_upload_contract():void
    {
        $process=new \Symfony\Component\Process\Process(['node',base_path('tests/Support/workbench-upload-test.cjs')],base_path());$process->mustRun();
        self::assertStringContainsString('guards, no client identity PASS',$process->getOutput());
    }

    public function test_workbench_and_both_modals_have_no_frontend_maxlength():void
    {
        $this->prepare();$html=$this->get('https://v2.csdatw.xyz/analyst')->assertOk()->getContent();
        self::assertStringContainsString('name="recommend_pick"',$html);self::assertStringContainsString('name="short_analysis"',$html);
        self::assertStringContainsString('id="modal-long-text"',$html);self::assertStringContainsString('id="lt-long-text"',$html);
        self::assertDoesNotMatchRegularExpression('/maxlength\s*=/i',$html);Http::assertNothingSent();
    }


    public function test_history_only_and_empty_lists_clamp_and_ignore_cancelled_assignments_and_games(): void
    {
        $this->prepare();
        DB::table('ppb_games')->update(['recommended_at'=>now('UTC')->subDays(3),'starts_at'=>null]);
        DB::table('ppb_assignments')->where('id',1)->update(['status'=>'cancelled']);
        foreach ([-1,0,1,99] as $page) {
            $this->get('https://v2.csdatw.xyz/analyst?p='.$page)->assertOk()->assertSee('共 1 筆 / 第 1 頁')
                ->assertSee('data-assignment-id="3"',false)->assertDontSee('data-assignment-id="1"',false)
                ->assertDontSee('data-workbench-autosave')->assertDontSee('?p=2');
        }
        DB::table('ppb_games')->update(['status'=>'cancelled']);
        $this->get('https://v2.csdatw.xyz/analyst?p=9')->assertOk()->assertSee('共 0 筆 / 第 1 頁')->assertDontSee('data-game-id');
        DB::table('ppb_games')->update(['status'=>'scheduled']);
        DB::table('ppb_assignments')->update(['status'=>'cancelled']);
        self::assertSame(0,app(AnalystWorkbench::class)->page(7,1)['total']);
    }

    public function test_workbench_queries_do_not_grow_per_game(): void
    {
        $this->prepare();
        $measure = function (int $count) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $cards=app(AnalystWorkbench::class)->page(7,1)['cards'];
            DB::disableQueryLog();
            self::assertCount($count,$cards);
            return count(DB::getQueryLog());
        };
        $one=$measure(1);
        foreach (range(2,10) as $id) {
            DB::table('ppb_games')->insert(['id'=>$id,'status'=>'scheduled','recommended_at'=>now('UTC')->addHour(),'starts_at'=>now('UTC')->addHours(2)]);
            DB::table('ppb_assignments')->insert(['game_id'=>$id,'current_analyst_id'=>7,'original_analyst_id'=>7,'kind'=>'pick','slot_no'=>1,'status'=>'active']);
        }
        self::assertLessThanOrEqual($one + 1,$measure(10));
    }
}
