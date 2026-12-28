<?php
namespace Tests\Feature;

use App\Models\{PpbAccount,PpbGame};
use App\Services\Ppb\ScheduleVersion;
use App\Services\Ppb\Evaluation\LegacyPickRows;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MatchFixtureParityTest extends TestCase
{
    private const HOST='https://v2.csdatw.xyz';
    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url'=>self::HOST,'database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:','database.connections.sqlite.url'=>null,'cache.default'=>'array','session.driver'=>'array']);
        DB::purge('sqlite');DB::setDefaultConnection('sqlite');
        $this->travelTo(CarbonImmutable::parse('2026-12-08 00:00:00','UTC'));
        foreach([
            'ppb_games (id INTEGER PRIMARY KEY AUTOINCREMENT,month_key TEXT,game_type INTEGER,game_number INTEGER,active_number INTEGER,status TEXT,sport TEXT,league TEXT,home_team TEXT,away_team TEXT,recommended_at DATETIME,starts_at DATETIME,matchup_mode TEXT,matchup_text TEXT,fixture_id INTEGER,play_type INTEGER,play_value TEXT,market_type INTEGER,reviewer_analyst_id INTEGER,has_long_article INTEGER,notes TEXT,wp_locked_at DATETIME,cancelled_at DATETIME,cancel_reason TEXT,created_at DATETIME,updated_at DATETIME)',
            'ppb_sport_fixtures (id INTEGER PRIMARY KEY,sport TEXT,league TEXT,home_team TEXT,away_team TEXT,matchup_text TEXT,starts_at DATETIME,source TEXT,source_id TEXT,created_at DATETIME,updated_at DATETIME)',
            'ppb_analysts (id INTEGER PRIMARY KEY,name TEXT,display_name TEXT,status TEXT,user_type INTEGER)',
            'ppb_assignments (id INTEGER PRIMARY KEY,game_id INTEGER,original_analyst_id INTEGER,current_analyst_id INTEGER,kind TEXT,slot_no INTEGER,status TEXT,notes TEXT,created_at DATETIME,updated_at DATETIME)',
            'ppb_submissions (id INTEGER PRIMARY KEY,game_id INTEGER,assignment_id INTEGER,submitted_analyst_id INTEGER,kind TEXT,status TEXT,legacy_source_pick_id INTEGER)',
            'ppb_substitutions (id INTEGER PRIMARY KEY,assignment_id INTEGER)',
            'ppb_publications (id INTEGER PRIMARY KEY,game_id INTEGER,status TEXT,verified_at DATETIME)',
            'ppb_schedule_events (id INTEGER PRIMARY KEY,game_id INTEGER,actor_id INTEGER,event TEXT,detail_json TEXT,created_at DATETIME)',
            'ppb_schedule_scopes (month_key TEXT,game_type INTEGER,UNIQUE(month_key,game_type))',
            'ppb_legacy_pick_contents (source_pick_id INTEGER PRIMARY KEY,game_id INTEGER,kind TEXT,legacy_analyst_id INTEGER)',
        ] as $table)DB::statement('CREATE TABLE '.$table);
        $legacy=Mockery::mock(LegacyPickRows::class);$legacy->shouldReceive('select')->andReturn([]);$this->app->instance(LegacyPickRows::class,$legacy);
        $actor=Mockery::mock(PpbAccount::class)->makePartial();$actor->forceFill(['id'=>71,'name'=>'Synthetic staff','username'=>'fixture','is_active'=>true]);$actor->shouldReceive('hasPpbPermission')->andReturn(true);
        $roles=Mockery::mock(\Illuminate\Database\Eloquent\Relations\BelongsToMany::class);$roles->shouldReceive('where')->andReturnSelf();$roles->shouldReceive('exists')->andReturn(false);$actor->shouldReceive('roles')->andReturn($roles);$this->actingAs($actor,'ppb');

        // Old add/edit modals require 5 short analysts, BONUS and reviewer (add 243-345, edit 95-343).
        foreach ([11, 12, 13, 14, 15, 16] as $id) { DB::table('ppb_analysts')->insert(['id' => $id, 'name' => 'Fixture analyst '.$id, 'status' => 'active', 'user_type' => 0]); }
        DB::table('ppb_analysts')->insert(['id' => 21, 'name' => 'Fixture reviewer', 'status' => 'active', 'user_type' => 1]);
        $this->fixture(1);
    }
    private function fixture(int $id,array $more=[]): void
    {
        DB::table('ppb_sport_fixtures')->insert($more+['id'=>$id,'sport'=>'football','league'=>'League','away_team'=>'Away','home_team'=>'Home','matchup_text'=>'Away@Home','starts_at'=>'2026-12-10 04:00:00','source'=>'synthetic','source_id'=>(string)$id]);
    }
    private function payload(array $more=[]): array
    {
        $selected=DB::table('ppb_sport_fixtures')->where('id',$more['fixture_id']??1)->first();
        $more+=['fixture_stamp'=>$selected?\App\Services\Ppb\Schedule\FixtureIdentity::stamp($selected):null];
        return $more+['short'=>[1=>11,2=>12,3=>13,4=>14,5=>15],'bonus_id'=>16,'reviewer_analyst_id'=>21,'game_type'=>1,'match_date'=>'2026-12-10','match_time'=>'11:00','matchup_mode'=>'fixture','fixture_id'=>1,'play_type'=>5,'manual_play'=>'看盤'];
    }
    private function edit(PpbGame $game,array $more=[])
    {
        return $this->putJson(self::HOST.'/admin/games/'.$game->id,$this->payload($more+['revision_token'=>ScheduleVersion::game($game->fresh())]));
    }
    public function test_create_and_edit_save_fixture_time_when_blank_but_keep_explicit_override(): void
    {
        $before=DB::table('ppb_sport_fixtures')->get()->toJson();
        $this->postJson(self::HOST.'/admin/games',$this->payload())->assertRedirect();$game=PpbGame::firstOrFail();
        self::assertSame('2026-12-10 04:00:00',$game->starts_at->format('Y-m-d H:i:s'));self::assertSame('2026-12-10 03:00:00',$game->recommended_at->format('Y-m-d H:i:s'));self::assertSame(1,(int)$game->fixture_id);
        $this->edit($game,['starts_local'=>'2026-12-10T15:30'])->assertRedirect();self::assertSame('2026-12-10 07:30:00',$game->fresh()->starts_at->format('Y-m-d H:i:s'));
        $this->edit($game,['starts_local'=>''])->assertRedirect();self::assertSame('2026-12-10 04:00:00',$game->fresh()->starts_at->format('Y-m-d H:i:s'));
        self::assertSame($before,DB::table('ppb_sport_fixtures')->get()->toJson());
    }
    public function test_edit_changed_fixture_uses_new_kickoff_when_old_time_is_form_prefill(): void
    {
        // Stored fixture times can include seconds, while the form pre-fills only minutes.
        DB::table('ppb_sport_fixtures')->where('id',1)->update(['starts_at'=>'2026-12-10 04:05:37']);
        $this->fixture(2,['starts_at'=>'2026-12-10 07:45:59']);
        $this->postJson(self::HOST.'/admin/games',$this->payload())->assertRedirect();$game=PpbGame::firstOrFail();
        $html=$this->get(self::HOST.'/admin/games/'.$game->id.'/edit')->assertOk()->getContent();
        $dom=new \DOMDocument();@$dom->loadHTML($html);$xpath=new \DOMXPath($dom);
        $prefill=$xpath->query('//input[@name="starts_local"]')->item(0)->getAttribute('value');self::assertSame('2026-12-10T12:05',$prefill);
        $fixtures=DB::table('ppb_sport_fixtures')->orderBy('id')->get()->toJson();
        $this->edit($game,['fixture_id'=>2,'starts_local'=>$prefill])->assertRedirect();
        self::assertSame(2,(int)$game->fresh()->fixture_id);self::assertSame('2026-12-10 07:45:59',$game->fresh()->starts_at->format('Y-m-d H:i:s'));
        self::assertSame($fixtures,DB::table('ppb_sport_fixtures')->orderBy('id')->get()->toJson());
    }
    public static function editKickoffCases(): array
    {
        return [
            'changed fixture explicit override'=>[true,'2026-12-10T16:30','2026-12-10 08:30:00'],
            'changed fixture blank'=>[true,'','2026-12-10 07:00:00'],
            'same fixture saved override'=>[false,'2026-12-10T13:30','2026-12-10 05:30:00'],
            'same fixture new override'=>[false,'2026-12-10T16:30','2026-12-10 08:30:00'],
        ];
    }
    #[DataProvider('editKickoffCases')]
    public function test_edit_fixture_change_preserves_only_this_requests_explicit_kickoff(bool $changed,string $submitted,string $expected): void
    {
        $this->fixture(2,['starts_at'=>'2026-12-10 07:00:00']);
        // Saved override differs from fixture1: unchanged fixture must not reset it.
        $this->postJson(self::HOST.'/admin/games',$this->payload(['starts_local'=>'2026-12-10T13:30']))->assertRedirect();$game=PpbGame::firstOrFail();
        $this->edit($game,['fixture_id'=>$changed?2:1,'starts_local'=>$submitted])->assertRedirect();
        self::assertSame($expected,$game->fresh()->starts_at->format('Y-m-d H:i:s'));
    }
    public static function windows(): array
    {
        return [['2026-12-10 02:59:59','11:00',false],['2026-12-10 03:00:00','11:00',false],['2026-12-10 03:00:01','11:00',true],['2026-12-10 08:00:00','16:00',false],['2026-12-10 08:00:01','16:00',true],[null,'11:00',false]];
    }
    #[DataProvider('windows')]
    public function test_fixture_start_must_be_known_and_strictly_after_taipei_recommendation(?string $start,string $slot,bool $ok): void
    {
        DB::table('ppb_sport_fixtures')->where('id',1)->update(['starts_at'=>$start]);
        $response=$this->postJson(self::HOST.'/admin/games',$this->payload(['match_time'=>$slot,'starts_local'=>'2026-12-11T12:00']));
        if($ok)$response->assertRedirect();else{$response->assertUnprocessable()->assertJsonValidationErrors('fixture_id');self::assertSame(0,DB::table('ppb_games')->count());}
    }
    public function test_edit_revalidates_changed_fixture_or_recommendation_but_not_unrelated_legacy_metadata(): void
    {
        $this->postJson(self::HOST.'/admin/games',$this->payload())->assertRedirect();$game=PpbGame::firstOrFail();$before=$game->getAttributes();
        $this->edit($game,['match_time'=>'16:00'])->assertUnprocessable()->assertJsonValidationErrors('fixture_id');self::assertSame($before,$game->fresh()->getAttributes());
        $this->fixture(2,['starts_at'=>null]);$this->edit($game,['fixture_id'=>2])->assertUnprocessable()->assertJsonValidationErrors('fixture_id');
        // A legacy row with unchanged match/recommendation can still edit play/notes.
        DB::table('ppb_sport_fixtures')->where('id',1)->update(['starts_at'=>'2026-12-10 02:00:00']);
        $this->edit($game,['notes'=>'只改備註','starts_local'=>'2026-12-10T12:00'])->assertRedirect();
        $this->fixture(3,['starts_at'=>'2026-12-10 09:00:00']);$this->edit($game,['fixture_id'=>3,'match_time'=>'16:00','starts_local'=>''])->assertRedirect();self::assertSame(3,(int)$game->fresh()->fixture_id);
    }
    public function test_manual_entry_keeps_optional_time_and_skips_fixture_start_check(): void
    {
        $manual=['matchup_mode'=>'manual','fixture_id'=>null,'manual_league'=>'Manual','manual_matchup'=>'A@B'];
        $this->postJson(self::HOST.'/admin/games',$this->payload($manual))->assertRedirect();$game=PpbGame::firstOrFail();self::assertNull($game->starts_at);self::assertNull($game->fixture_id);
        $this->edit($game,$manual+['starts_local'=>'2026-12-10T10:00'])->assertRedirect();self::assertSame('2026-12-10 02:00:00',$game->fresh()->starts_at->format('Y-m-d H:i:s'));
    }
    public function test_html_and_refreshed_json_deduplicate_only_identical_matches_and_retain_selected_id(): void
    {
        $this->fixture(2);$this->fixture(3,['starts_at'=>'2026-12-10 05:00:00']);$this->fixture(4,['league'=>'Other']);$this->fixture(5,['sport'=>'baseball']);$this->fixture(6,['home_team'=>'Other']);$this->fixture(7,['away_team'=>'Other']);$this->fixture(8,['matchup_text'=>'Away @ Home']);
        $before=DB::table('ppb_sport_fixtures')->orderBy('id')->get()->toJson();
        $html=$this->get(self::HOST.'/admin/games/create?match_date=2026-12-10')->assertOk()->getContent();
        $dom=new \DOMDocument();@$dom->loadHTML($html);$xpath=new \DOMXPath($dom);self::assertSame(6,$xpath->query('//select[@id="fixtureSelect"]/option[@data-sport]')->length);
        foreach([1=>'12/10 12:00｜League Away@Home',3=>'12/10 13:00｜League Away@Home'] as $id=>$label) self::assertSame($label,trim($xpath->query('//select[@id="fixtureSelect"]/option[@value="'.$id.'"]')->item(0)->textContent));
        $items=$this->getJson(self::HOST.'/admin/games/form-options?date=2026-12-10')->assertOk()->json('fixtures');self::assertCount(6,$items);self::assertContains(1,array_column($items,'id'));self::assertNotContains(2,array_column($items,'id'));
        self::assertSame('12/10 12:00｜League Away@Home',array_column($items,'label','id')[1]);self::assertSame('12/10 13:00｜League Away@Home',array_column($items,'label','id')[3]);
        $this->postJson(self::HOST.'/admin/games',$this->payload(['fixture_id'=>2]))->assertRedirect();$game=PpbGame::firstOrFail();
        $html=$this->get(self::HOST.'/admin/games/'.$game->id.'/edit')->assertOk()->getContent();@$dom->loadHTML($html);$xpath=new \DOMXPath($dom);self::assertSame('2',$xpath->query('//select[@id="fixtureSelect"]/option[@selected]')->item(0)->getAttribute('value'));self::assertSame(6,$xpath->query('//select[@id="fixtureSelect"]/option[@data-sport]')->length);
        $items=$this->getJson(self::HOST.'/admin/games/form-options?date=2026-12-11&fixture_id=2')->assertOk()->json('fixtures');self::assertContains(2,array_column($items,'id'));self::assertNotContains(1,array_column($items,'id'));
        $this->edit($game,['fixture_id'=>2])->assertRedirect();self::assertSame(2,(int)$game->fresh()->fixture_id);self::assertSame($before,DB::table('ppb_sport_fixtures')->orderBy('id')->get()->toJson());
    }
    public function test_duplicates_do_not_consume_three_hundred_unique_options_or_drop_selected_outside_window(): void
    {
        foreach(range(2,301) as $id)$this->fixture($id);$this->fixture(302,['starts_at'=>'2026-12-10 05:00:00']);$this->fixture(303,['starts_at'=>'2027-03-01 00:00:00']);
        $items=$this->getJson(self::HOST.'/admin/games/form-options?date=2026-12-10&fixture_id=303')->assertOk()->json('fixtures');self::assertSame([1,302,303],array_column($items,'id'));
        self::assertSame(303,DB::table('ppb_sport_fixtures')->count());
    }
    public function test_shared_fixture_label_handles_unknown_time_and_taipei_midnight(): void
    {
        $label=\App\Services\Ppb\Schedule\FixtureLabel::class;
        self::assertSame('時間未定｜League Away@Home',$label::format((object)['starts_at'=>null,'league'=>'League','away_team'=>'Away','home_team'=>'Home']));
        self::assertSame('12/11 00:05｜League Away@Home',$label::format((object)['starts_at'=>'2026-12-10 16:05:00','league'=>'League','away_team'=>'Away','home_team'=>'Home']));
    }

    public function test_s13_html_json_night_labels_keep_fixture_ids_stamps_and_recommendation_slots():void
    {
        $this->fixture(2,['starts_at'=>'2026-12-10 15:30:00']);$this->fixture(3,['starts_at'=>'2026-12-10 16:30:00']);
        $expected=[1=>'12/10 12:00｜League Away@Home',2=>'12/10 23:30｜League Away@Home',3=>'12/11 00:30｜League Away@Home'];
        $items=$this->getJson(self::HOST.'/admin/games/form-options?date=2026-12-10')->assertOk()->json('fixtures');self::assertSame($expected,array_column($items,'label','id'));
        $this->postJson(self::HOST.'/admin/games',$this->payload())->assertRedirect();$game=PpbGame::firstOrFail();
        foreach(['/admin/games/create?match_date=2026-12-10','/admin/games/'.$game->id.'/edit']as$url){$isEdit=str_ends_with($url,'/edit');
            $html=$this->get(self::HOST.$url)->assertOk()->getContent();$dom=new \DOMDocument;@$dom->loadHTML($html);$x=new \DOMXPath($dom);
            foreach($expected as$id=>$label){$option=$x->query('//select[@id="fixtureSelect"]/option[@value="'.$id.'"]')->item(0);self::assertSame($label,trim($option->textContent));self::assertSame(\App\Services\Ppb\Schedule\FixtureIdentity::stamp(DB::table('ppb_sport_fixtures')->where('id',$id)->first()),$option->getAttribute('data-stamp'));}
            $times=[];
            foreach ($x->query('//select[@name="match_time"]/option') as $option) $times[]=$option->getAttribute('value');
            self::assertSame(['','11:00','16:00'], $times);
            if ($isEdit) self::assertSame('11:00', $x->evaluate('string(//select[@name="match_time"]/option[@selected]/@value)'));
        }
    }

    public function test_unpublished_game_number_keeps_main_string_max255_validation_without_sync_format_rules():void
    {
        config(['ppb_line.long_number_swap_enabled'=>true]);
        foreach(['12A','12345678901','1.5','-1','<b>123</b>',str_repeat('7',255)]as$number){$this->postJson(self::HOST.'/admin/games',$this->payload(['lottery_no'=>$number]))->assertRedirect();self::assertSame($number,PpbGame::orderByDesc('id')->first()->lotteryNumber());}
        $game=PpbGame::orderByDesc('id')->first();$this->edit($game,['lottery_no'=>'12A'])->assertRedirect();self::assertSame('12A',$game->fresh()->lotteryNumber());
        $this->postJson(self::HOST.'/admin/games',$this->payload(['lottery_no'=>str_repeat('7',256)]))->assertUnprocessable()->assertJsonValidationErrors('lottery_no');
    }

    public function test_game_form_status_injection_cannot_cancel_on_create_or_update(): void
    {
        $this->postJson(self::HOST.'/admin/games',$this->payload(['status'=>'cancelled','cancel_reason'=>'injected','cancelled_at'=>'2026-12-10']))->assertRedirect();
        $game=PpbGame::firstOrFail();self::assertSame('scheduled',$game->status);self::assertNull($game->cancelled_at);
        $this->edit($game,['status'=>'cancelled','cancel_reason'=>'injected'])->assertRedirect();
        self::assertSame('scheduled',$game->fresh()->status);self::assertNull($game->fresh()->cancel_reason);
        self::assertSame(0,DB::table('ppb_schedule_events')->where('event','game.cancelled')->count());
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(\App\Services\Ppb\ScheduleManager::class)->create(['month_key'=>'2026-12','game_type'=>1,'status'=>'cancelled'],[]);
    }

    public function test_runtime_http_line_liff_and_console_code_have_no_literal_cancelled_status_writer(): void
    {
        foreach(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path())) as $file){
            if(!$file->isFile()||$file->getExtension()!=='php')continue;
            $source=file_get_contents($file->getPathname());
            self::assertSame(0,preg_match('/[\'"]status[\'"]\s*=>\s*[\'"]cancelled[\'"]/',$source),$file->getFilename());
            self::assertSame(0,preg_match('/->status\s*=(?!=)\s*[\'"]cancelled[\'"]/',$source),$file->getFilename());
            self::assertFalse(str_contains($source,'->cancel('),$file->getFilename());
        }
    }


    private function requiredFields(): array
    {
        return ['short' => [1 => 11, 2 => 12, 3 => 13, 4 => 14, 5 => 15], 'bonus_id' => 16, 'reviewer_analyst_id' => 21];
    }

    public function test_create_requires_five_short_analysts_bonus_and_reviewer_like_old_add_modal(): void
    {
        // Old add modal: reviewer required (add 73), analyst_name1-5 and analyst_nameb required (add 243-345).
        foreach (['short.3' => ['short' => [1 => 11, 2 => 12, 4 => 14, 5 => 15]], 'bonus_id' => ['bonus_id' => ''], 'reviewer_analyst_id' => ['reviewer_analyst_id' => '']] as $key => $missing) {
            $this->postJson(self::HOST.'/admin/games', array_replace($this->payload(), $missing))->assertUnprocessable()->assertJsonValidationErrors($key);
        }
        self::assertSame(0, DB::table('ppb_games')->count());
        $this->postJson(self::HOST.'/admin/games', $this->payload())->assertRedirect();
        self::assertSame(1, DB::table('ppb_games')->count());
        self::assertSame(6, DB::table('ppb_assignments')->where('status', 'active')->count()); // 5 short + BONUS
    }

    public function test_create_requires_long_analyst_only_when_long_article_is_checked(): void
    {
        // Old add modal JS 380-387: longArticleSelect.required = true only while 開長文 is checked.
        $this->postJson(self::HOST.'/admin/games', $this->payload(['has_long_article_present' => 1, 'has_long_article' => 1]))
            ->assertUnprocessable()->assertJsonValidationErrors('long_id')->assertJsonPath('errors.long_id.0', '請選擇長文分析師。');
        self::assertSame(0, DB::table('ppb_games')->count());
        $this->postJson(self::HOST.'/admin/games', $this->payload(['has_long_article_present' => 1]))->assertRedirect();
        $this->postJson(self::HOST.'/admin/games', $this->payload(['has_long_article_present' => 1, 'has_long_article' => 1, 'long_id' => 16, 'match_date' => '2026-12-09']))->assertRedirect();
        self::assertSame(2, DB::table('ppb_games')->count());
    }

    public function test_edit_requires_short_bonus_and_reviewer_like_old_edit_modal(): void
    {
        // Old edit modal: reviewer required (edit 95), analyst_name1-5 and analyst_nameb required (edit 193-343).
        $this->postJson(self::HOST.'/admin/games', $this->payload())->assertRedirect();
        $game = PpbGame::firstOrFail();
        $this->edit($game, ['short' => [1 => 11, 2 => 12, 3 => 13, 4 => 14]])->assertUnprocessable()->assertJsonValidationErrors('short.5');
        $this->edit($game, ['bonus_id' => ''])->assertUnprocessable()->assertJsonValidationErrors('bonus_id');
        $this->edit($game, ['reviewer_analyst_id' => ''])->assertUnprocessable()->assertJsonValidationErrors('reviewer_analyst_id');
        self::assertSame(6, DB::table('ppb_assignments')->where('game_id', $game->id)->where('status', 'active')->count());
        $this->edit($game, ['notes' => '完整'])->assertRedirect();
    }

    public function test_add_and_edit_forms_mark_required_fields_and_drop_the_later_reviewer_label(): void
    {
        $create = $this->get(self::HOST.'/admin/games/create')->assertOk()->getContent();
        self::assertStringNotContainsString('建立時可後補', $create);
        self::assertStringNotContainsString('可留空稍後補齊', $create);
        foreach (['name="reviewer_analyst_id"', 'name="short[1]"', 'name="short[5]"', 'name="bonus_id"'] as $field) {
            self::assertMatchesRegularExpression('/<select[^>]*'.preg_quote($field, '/').'[^>]*\srequired[\s>]/', $create, $field);
        }
        self::assertDoesNotMatchRegularExpression('/<select[^>]*name="long_id"[^>]*\srequired[\s>]/', $create);
        $this->postJson(self::HOST.'/admin/games', $this->payload())->assertRedirect();
        $edit = $this->get(self::HOST.'/admin/games/'.PpbGame::firstOrFail()->id.'/edit')->assertOk()->getContent();
        self::assertStringNotContainsString('建立時可後補', $edit);
        foreach (['name="reviewer_analyst_id"', 'name="short[1]"', 'name="bonus_id"'] as $field) {
            self::assertMatchesRegularExpression('/<select[^>]*'.preg_quote($field, '/').'[^>]*\srequired[\s>]/', $edit, $field);
        }
    }

    public function test_unsettled_empty_text_matches_old_index_wording(): void
    {
        // Old Index/index.tpl:1276 「目前無未結算場次」.
        $js = file_get_contents(public_path('assets/ppb/ppb-unsettled.js'));
        self::assertStringContainsString("'目前無未結算場次'", $js);
        self::assertStringNotContainsString('目前沒有未結算場次', $js);
    }

}
