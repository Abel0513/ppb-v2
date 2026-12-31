<?php
namespace Tests\Feature;
use App\Models\PpbGame;
use App\Services\Ppb\ScheduleVersion;
use Illuminate\Support\Facades\DB;
use Tests\Support\ScheduleSyncFixture;
use Tests\TestCase;

/** Owner follow-up 2026-12-16: edit keeps 賽事日期 (same-month move), add opens with an empty date. */
class ScheduleDateDialogFollowupTest extends TestCase
{
    use ScheduleSyncFixture;
    private const HOST='https://v2.csdatw.xyz';
    private function manual(array $more=[]):array
    {
        return $more+['short'=>[1=>11,2=>12,3=>13,4=>14,5=>15],'bonus_id'=>16,'reviewer_analyst_id'=>21,'game_type'=>1,'match_date'=>'2026-12-15','match_time'=>'11:00','matchup_mode'=>'manual','manual_league'=>'測試聯賽','manual_matchup'=>'測試客@測試主','play_type'=>5,'manual_play'=>'看盤'];
    }
    public function test_add_accepts_empty_handicap_and_total_values(): void
    {
        $this->scheduleDatabase();
        $this->staff();
        foreach ([1, 3] as $playType) {
            $this->postJson(self::HOST.'/admin/games', $this->manual([
                'play_type' => $playType, 'play_value' => '', 'market_type' => 1,
            ]))->assertSessionHasNoErrors()->assertRedirect();
            $game = PpbGame::where('play_type', $playType)->sole();
            self::assertNull($game->play_value);
            self::assertSame(1, (int) $game->market_type);
        }
    }

    public function test_edit_empty_handicap_and_total_values_can_change_analyst_in_page_and_modal(): void
    {
        $this->scheduleDatabase();
        $this->staff();
        DB::statement('ALTER TABLE ppb_submissions ADD COLUMN updated_at DATETIME');
        DB::table('ppb_analysts')->insert(['id' => 17, 'name' => 'Replacement analyst', 'status' => 'active', 'user_type' => 0]);
        foreach ([1, 3] as $playType) {
            // Seed the pre-existing empty legacy value independently of the add path.
            $this->postJson(self::HOST.'/admin/games', $this->manual())->assertRedirect();
            $game = PpbGame::latest('id')->firstOrFail();
            $game->update(['play_type' => $playType, 'play_value' => null, 'market_type' => 1]);
            foreach (['', '?modal=1'] as $query) {
                $analyst = $query === '' ? 17 : 11;
                $this->put(self::HOST.'/admin/games/'.$game->id.$query, $this->manual([
                    'revision_token' => ScheduleVersion::game($game->fresh()),
                    'short' => [1 => $analyst, 2 => 12, 3 => 13, 4 => 14, 5 => 15],
                    'play_type' => $playType, 'play_value' => '', 'market_type' => 1,
                ]))->assertSessionHasNoErrors()->assertRedirect();
                self::assertNull($game->fresh()->play_value);
                self::assertSame($analyst, (int) $game->assignments()->where('kind', 'pick')->where('slot_no', 1)->value('current_analyst_id'));
            }
        }
    }

    private function dateInput(string $html):?\DOMElement
    {
        $dom=new \DOMDocument;@$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
        return (new \DOMXPath($dom))->query('//input[@name="match_date"]')->item(0);
    }
    public function test_edit_form_shows_date_right_after_lottery_number_with_revision_token():void
    {
        $this->scheduleDatabase();$this->staff();
        $this->postJson(self::HOST.'/admin/games',$this->manual())->assertRedirect();$game=PpbGame::firstOrFail();
        $html=$this->get(self::HOST.'/admin/games/'.$game->id.'/edit?modal=1')->assertOk()->getContent();
        $date=$this->dateInput($html);self::assertNotNull($date);self::assertSame('date',$date->getAttribute('type'));
        self::assertSame('2026-12-15',$date->getAttribute('value'));self::assertTrue($date->hasAttribute('required'));
        $dom=new \DOMDocument;@$dom->loadHTML('<?xml encoding="UTF-8">'.$html);$x=new \DOMXPath($dom);
        $labels=[];foreach($x->query('//form[@id="ppbScheduleForm"]//label[contains(@class,"field-label")]') as $l)$labels[]=trim(preg_replace('/\s+/u',' ',$l->childNodes->item(0)->textContent));
        $i=array_search('台彩賽事編號',$labels,true);self::assertNotFalse($i);self::assertSame('賽事日期',$labels[$i+1]);
        self::assertSame(1,$x->query('//input[@name="revision_token"]')->length);
    }
    public function test_rendered_edit_page_and_modal_submit_the_stored_game_type(): void
    {
        $this->scheduleDatabase();
        $this->staff();
        foreach ([1, 2] as $type) {
            $this->postJson(self::HOST.'/admin/games', $this->manual(['game_type' => $type]))->assertRedirect();
            $game = PpbGame::where('game_type', $type)->sole();
            foreach (['' => '獨立頁', '?modal=1' => '彈窗'] as $query => $label) {
                $html = $this->get(self::HOST."/admin/games/{$game->id}/edit".$query)->assertOk()->getContent();
                $dom = new \DOMDocument();
                @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
                $xpath = new \DOMXPath($dom);
                $form = $xpath->query('//form[@id="ppbScheduleForm"]')->item(0);
                $fields = [];
                foreach ($xpath->query('.//*[@name and not(@disabled)]', $form) as $field) {
                    if ($field->getAttribute('type') === 'checkbox' && !$field->hasAttribute('checked')) continue;
                    $value = match ($field->tagName) {
                        'select' => ($xpath->query('./option[@selected]', $field)->item(0)
                            ?? $field->getElementsByTagName('option')->item(0))->getAttribute('value'),
                        'textarea' => preg_replace('/^\r?\n/', '', $field->textContent),
                        default => $field->getAttribute('value'),
                    };
                    $fields[] = urlencode($field->getAttribute('name')).'='.urlencode($value);
                }
                parse_str(implode('&', $fields), $payload);
                self::assertSame('PUT', $payload['_method']);
                $payload['manual_play'] = $label.'修改玩法';
                $this->put($form->getAttribute('action'), $payload)->assertSessionHasNoErrors()
                    ->assertRedirect(route('ppb.games.index').'#ppb-game-'.$game->id)
                    ->assertSessionHas('status', '賽事資訊與分析師指派已更新。');
                self::assertSame(1, $xpath->query('.//input[@type="hidden" and @name="game_type"]', $form)->length);
                self::assertSame((string) $type, $payload['game_type']);
                self::assertSame($payload['manual_play'], $game->fresh()->play_value);
            }
        }
    }

    public function test_stale_modal_edit_offers_a_fresh_form_and_preserves_standalone_and_json_conflicts(): void
    {
        config(['app.debug' => false]);
        $this->scheduleDatabase();
        $this->staff();
        $this->postJson(self::HOST.'/admin/games', $this->manual())->assertRedirect();
        $game = PpbGame::sole();
        $url = self::HOST.'/admin/games/'.$game->id;
        $stale = ScheduleVersion::game($game);
        $game->update(['play_value' => '他人修改']);
        $payload = $this->manual(['revision_token' => $stale]);
        $this->put($url, $payload)->assertConflict()->assertDontSee('data-game-edit-conflict');
        $this->putJson($url.'?modal=1', $payload)->assertConflict()->assertDontSee('data-game-edit-conflict');
        $this->put($url.'?modal=1', $payload)->assertConflict()
            ->assertSee('data-game-edit-conflict')->assertSee('這次修改未儲存')->assertSee('重新載入賽事')
            ->assertSee('href="'.$url.'/edit?modal=1"', false)->assertDontSee($stale);
        self::assertSame('他人修改', $game->fresh()->play_value);
        $retry = $this->get($url.'/edit?modal=1')->assertOk()->assertSee('他人修改');
        self::assertSame(1, preg_match('/name="revision_token" value="([a-f0-9]{64})"/', $retry->getContent(), $matches));
        self::assertNotSame($stale, $matches[1]);
        $this->put($url.'?modal=1', $this->manual(['revision_token' => $matches[1]]))->assertSessionHasNoErrors()
            ->assertRedirect(route('ppb.games.index').'#ppb-game-'.$game->id);
    }

    public function test_edit_moves_date_within_same_month():void
    {
        $this->scheduleDatabase();$this->staff();
        $this->postJson(self::HOST.'/admin/games',$this->manual())->assertRedirect();$game=PpbGame::firstOrFail();
        $token=ScheduleVersion::game($game);
        $this->putJson(self::HOST.'/admin/games/'.$game->id,$this->manual(['match_date'=>'2026-12-16','revision_token'=>$token]))->assertRedirect();
        $fresh=$game->fresh();
        self::assertSame('2026-12-16 03:00:00',$fresh->recommended_at->format('Y-m-d H:i:s'));self::assertSame('2026-12',$fresh->month_key);
    }
    public function test_edit_cross_month_move_is_still_blocked():void
    {
        $this->scheduleDatabase();$this->staff();
        $this->postJson(self::HOST.'/admin/games',$this->manual())->assertRedirect();$game=PpbGame::firstOrFail();
        $before=$game->fresh()->recommended_at->format('Y-m-d H:i:s');
        $r=$this->putJson(self::HOST.'/admin/games/'.$game->id,$this->manual(['match_date'=>'2027-01-05','revision_token'=>ScheduleVersion::game($game)]))->assertUnprocessable();
        $r->assertJsonValidationErrors(['schedule'=>'既有賽事不可直接跨月份或 G/E 類型搬移，請使用取消與重新建立。']);
        self::assertSame($before,$game->fresh()->recommended_at->format('Y-m-d H:i:s'));
    }
    public function test_add_form_opens_with_empty_date_but_insert_and_explicit_date_keep_theirs():void
    {
        $this->scheduleDatabase();$this->staff();
        foreach(['/admin/games/create','/admin/games/create?modal=1'] as $url){
            $date=$this->dateInput($this->get(self::HOST.$url)->assertOk()->getContent());
            self::assertNotNull($date);self::assertSame('',$date->getAttribute('value'),$url);self::assertTrue($date->hasAttribute('required'));
        }
        $date=$this->dateInput($this->get(self::HOST.'/admin/games/create?modal=1&match_date=2026-12-20')->assertOk()->getContent());
        self::assertSame('2026-12-20',$date->getAttribute('value'));
        $this->postJson(self::HOST.'/admin/games',$this->manual(['match_date'=>'']))->assertUnprocessable()->assertJsonValidationErrors('match_date');
        self::assertSame(0,DB::table('ppb_games')->count());
    }

    public function test_modal_preserves_open_and_completed_seats_when_omitted_or_blank(): void
    {
        $this->scheduleDatabase();
        $this->staff();
        (require database_path('migrations/2026_12_06_000021_create_ppb_line_manuscript_states.php'))->up();
        (require database_path('migrations/2026_12_30_000046_add_score_profile_to_manuscript_states.php'))->up();
        $this->postJson(self::HOST.'/admin/games',$this->manual())->assertRedirect();
        $game=PpbGame::firstOrFail();
        $url=self::HOST.'/admin/games/'.$game->id;
        $seat=$game->assignments()->where('kind','pick')->where('slot_no',2)->firstOrFail();
        DB::table('ppb_line_manuscript_states')->insert(['assignment_id'=>$seat->id,'open_substitute'=>true]);
        $game->assignments()->where('kind','bonus')->update(['original_analyst_id'=>77]);
        $html=$this->get($url.'/edit?modal=1')->assertOk()->getContent();
        $dom=new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
        $xpath=new \DOMXPath($dom);
        foreach (['short[2]'=>12, 'bonus_id'=>16] as $field=>$id) {
            self::assertSame(1,$xpath->query("//select[@name='$field' and @disabled and @title='代班進行中，無法修改']")->length);
            self::assertSame(1,$xpath->query("//input[@type='hidden' and @name='$field' and @value='$id']")->length);
        }
        self::assertSame(0,$xpath->query("//select[@name='short[1]' and @disabled]")->length);
        $payload=$this->manual(['revision_token'=>ScheduleVersion::game($game),'match_date'=>'2026-12-16','bonus_id'=>'']);
        unset($payload['short'][2]);
        $this->putJson($url,$payload)->assertRedirect();
        self::assertSame('2026-12-16',$game->fresh()->recommended_at->tz('Asia/Taipei')->toDateString());
        self::assertSame(12,$seat->fresh()->current_analyst_id);
        self::assertSame(16,$game->assignments()->where('kind','bonus')->value('current_analyst_id'));
        $this->assertDatabaseHas('ppb_line_manuscript_states',['assignment_id'=>$seat->id,'open_substitute'=>1]);
    }

    public function test_explicit_bonus_reassignment_closes_the_open_offer(): void
    {
        $this->scheduleDatabase();
        DB::statement("ALTER TABLE ppb_submissions ADD COLUMN updated_at DATETIME");
        $this->staff();
        (require database_path('migrations/2026_12_06_000021_create_ppb_line_manuscript_states.php'))->up();
        (require database_path('migrations/2026_12_30_000046_add_score_profile_to_manuscript_states.php'))->up();
        $this->postJson(self::HOST.'/admin/games',$this->manual())->assertRedirect();
        $game=PpbGame::firstOrFail();
        $bonus=$game->assignments()->where('kind','bonus')->firstOrFail();
        DB::table('ppb_line_manuscript_states')->insert(['assignment_id'=>$bonus->id,'open_substitute'=>true]);
        DB::table('ppb_analysts')->insert(['id'=>17,'name'=>'Replacement','status'=>'active','user_type'=>0]);
        $payload=$this->manual(['revision_token'=>ScheduleVersion::game($game),'bonus_id'=>17]);
        $this->putJson(self::HOST.'/admin/games/'.$game->id,$payload)->assertRedirect();
        self::assertSame(17,$bonus->fresh()->current_analyst_id);
        $this->assertDatabaseMissing('ppb_line_manuscript_states',['assignment_id'=>$bonus->id,'open_substitute'=>1]);
    }
}
