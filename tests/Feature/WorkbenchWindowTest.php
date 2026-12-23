<?php

namespace Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{DB, Http};
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

class WorkbenchWindowTest extends TestCase
{
    use LineBusinessFixture;

    private const HOST = 'https://v2.csdatw.xyz';

    private function prepareWorkbench(): void
    {
        $this->businessDatabase();
        $this->travelTo(CarbonImmutable::parse('2026-12-22 15:00:00', 'Asia/Taipei'));
        $profiles = json_decode(file_get_contents(database_path('data/legacy-import-20261126/analysts.json')), true, flags: JSON_THROW_ON_ERROR);
        $profile = collect($profiles)->sole('id', 7);
        DB::table('ppb_analysts')->where('id', 7)->update(['name'=>$profile['name']]);
        DB::table('ppb_submissions')->delete();
        DB::table('ppb_assignments')->where('id', 3)->update(['slot_no'=>1]);
        DB::table('ppb_games')->where('id', 1)->update(['game_number'=>65, 'matchup_text'=>'底特律活塞@奧克拉荷馬雷霆',
            'notes'=>'{"lottery_no":"342"}', 'recommended_at'=>'2026-12-22 08:00:00', 'starts_at'=>null]);
    }

    public static function windows(): array
    {
        // UTC storage. The test clock is 15:00 in Taipei.
        return [
            'two hours past recommendation'=>['2026-12-22 05:00:00', '2026-12-22 09:00:00', false, false],
            'G65 unknown kickoff'=>['2026-12-22 08:00:00', null, true, true],
            'over 24 hours away'=>['2026-12-23 08:00:00', '2026-12-23 10:00:00', false, true],
            'already started'=>['2026-12-22 07:00:00', '2026-12-22 06:59:00', true, true],
            'Taipei midnight'=>['2026-12-21 16:00:00', null, false, false],
            'normal window'=>['2026-12-22 08:00:00', '2026-12-22 10:00:00', true, true],
        ];
    }

    private function short(int $id = 3): array
    {
        return ['pick_id'=>$id, 'recommend_pick'=>'主勝', 'short_analysis'=>'主隊防守穩定。', 'revision_token'=>$this->token($id)];
    }

    private function article(int $id = 1): array
    {
        return ['pick_id'=>$id, 'mode'=>'text', 'text'=>'主隊近期防守穩定，留意末節輪換。',
            'revision_token'=>$this->token($id), 'request_id'=>(string) Str::uuid()];
    }

    #[DataProvider('windows')]
    public function test_workbench_saves_independently_of_liff_windows(string $recommended, ?string $start, bool $shortAllowed, bool $long): void
    {
        $this->prepareWorkbench();
        DB::table('ppb_games')->update(['recommended_at'=>$recommended, 'starts_at'=>$start]);
        $this->get(self::HOST.'/analyst')->assertOk()->assertSee('id="pick_form_3"', false)
            ->assertSee('/analyst/autosave')->assertSee('/analyst/longtext')->assertSee('data-long-upload data-pick-id="1"', false);
        $upload = $this->get(self::HOST.'/liff/upload')->assertOk()->viewData('picks');
        $articles = $this->get(self::HOST.'/liff/longtext')->assertOk()->viewData('picks');
        $pick = collect($upload)->firstWhere('pick_id', 3);
        self::assertSame($shortAllowed, $pick['can_autosave'] ?? false);
        self::assertSame($shortAllowed, $pick !== null);
        self::assertSame($long, collect($articles)->contains('pick_id', 1));
        $this->sendManuscript(3, false, ['workbench'=>true])->assertOk();
        $this->postJson(self::HOST.'/liff/upload/autosave', $this->short()+['workbench'=>true])->assertOk();
        $this->postJson(self::HOST.'/liff/longtext', $this->article()+['workbench'=>true])->assertOk();
        $short = $this->short();
        $short['short_analysis'] = '留意主場防守與板凳輪換。';
        $this->postJson(self::HOST.'/analyst/autosave', $short)->assertOk()->assertJsonPath('saved', true);
        $this->postJson(self::HOST.'/analyst/autosave', $short)->assertConflict();
        $article = $this->article();
        $article['text'] = '上半場持球節奏較慢，主隊末節防守佔優。';
        $this->postJson(self::HOST.'/analyst/longtext', $article)->assertOk()->assertJsonPath('code', 200);
        $this->assertDatabaseHas('ppb_submissions', ['assignment_id'=>3, 'status'=>'submitted', 'analysis_text'=>$short['short_analysis']]);
        $this->assertDatabaseHas('ppb_submissions', ['assignment_id'=>1, 'status'=>'submitted', 'analysis_text'=>$article['text']]);
        Http::assertNothingSent();
    }

    public function test_completed_game_with_a_win_accepts_both_writes_and_preserves_the_result(): void
    {
        $this->prepareWorkbench();
        DB::statement('CREATE TABLE IF NOT EXISTS ppb_accounts (id INTEGER PRIMARY KEY)');
        (require database_path('migrations/2026_12_16_000031_create_ppb_pick_results.php'))->up();
        $win = ['game_id'=>1, 'source_type'=>'assignment', 'source_id'=>3, 'result_state'=>1];
        DB::table('ppb_pick_results')->insert($win);
        DB::table('ppb_games')->where('id', 1)->update(['status'=>'completed', 'starts_at'=>'2026-12-22 04:00:00']);
        $this->get(self::HOST.'/analyst')->assertOk()->assertSee('id="pick_form_3"', false)
            ->assertSee('data-long-upload data-pick-id="1"', false);
        $this->postJson(self::HOST.'/analyst/autosave', $this->short())->assertOk()->assertJsonPath('saved', true);
        $this->postJson(self::HOST.'/analyst/longtext', $this->article())->assertOk()->assertJsonPath('code', 200);
        $this->assertDatabaseHas('ppb_games', ['id'=>1, 'status'=>'completed']);
        $this->assertDatabaseHas('ppb_pick_results', $win + ['revision'=>1]);
        $this->assertDatabaseCount('ppb_submissions', 2);
        Http::assertNothingSent();
    }

    public function test_bonus_becomes_readonly_at_taipei_midnight_even_with_a_current_revision(): void
    {
        $this->prepareWorkbench();
        DB::table('ppb_assignments')->where('id', 3)->update(['kind'=>'bonus']);
        $this->postJson(self::HOST.'/analyst/autosave', $this->short())->assertOk();
        $payload = $this->short();
        $this->travelTo(CarbonImmutable::parse('2026-12-23 00:00:00', 'Asia/Taipei'));
        $payload['short_analysis'] = '跨日後的修改';
        $this->postJson(self::HOST.'/analyst/autosave', $payload)->assertUnprocessable();
        $this->assertDatabaseHas('ppb_submissions', ['kind'=>'bonus', 'analysis_text'=>'主隊防守穩定。']);
    }

    public function test_history_filling_page_one_is_readonly_and_cannot_save(): void
    {
        $this->prepareWorkbench();
        DB::table('ppb_games')->update(['recommended_at'=>'2026-12-21 15:59:59']);
        $this->get(self::HOST.'/analyst')->assertOk()->assertSee('G65')->assertSee('readonly')
            ->assertDontSee('data-workbench-autosave')->assertDontSee('data-long-upload data-pick-id',false);
        $this->postJson(self::HOST.'/analyst/autosave', $this->short())->assertUnprocessable();
        $this->postJson(self::HOST.'/analyst/longtext', $this->article())->assertUnprocessable();
        $this->assertDatabaseCount('ppb_submissions', 0);
    }

    public function test_workbench_checks_writer_and_owner_but_allows_absence_and_publication(): void
    {
        $this->prepareWorkbench();
        $this->postJson(self::HOST.'/analyst/longtext', $this->article(2))->assertNotFound();
        DB::table('ppb_schedule_events')->insert(['game_id'=>1, 'event'=>'absence.recorded',
            'detail_json'=>json_encode(['analyst_id'=>7, 'assignment_id'=>3])]);
        DB::table('ppb_line_manuscript_states')->insert([
            ['assignment_id'=>1, 'wp_status'=>'processing', 'wp_request_id'=>'active-job'],
            ['assignment_id'=>3, 'wp_status'=>'scheduled', 'wp_request_id'=>null],
        ]);
        $this->get(self::HOST.'/analyst')->assertOk()->assertDontSee('已曠職')->assertSee('id="pick_form_3"',false)
            ->assertSee('data-long-upload data-pick-id="1"',false);
        $this->postJson(self::HOST.'/analyst/autosave', $this->short())->assertOk();
        $this->postJson(self::HOST.'/analyst/longtext', $this->article())->assertOk();
        $this->assertDatabaseHas('ppb_line_manuscript_states', ['assignment_id'=>1,'wp_status'=>'processing','wp_request_id'=>'active-job']);
        $this->assertDatabaseHas('ppb_line_manuscript_states', ['assignment_id'=>3,'wp_status'=>'scheduled']);
        $this->assertDatabaseHas('ppb_schedule_events', ['event'=>'absence.recorded']);
        DB::table('ppb_analysts')->where('id', 7)->update(['user_type'=>2]);
        $this->postJson(self::HOST.'/analyst/autosave', $this->short())->assertUnprocessable();
        $this->assertDatabaseCount('ppb_submissions', 2);
        Http::assertNothingSent();
    }
}
