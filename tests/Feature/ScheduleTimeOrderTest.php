<?php

namespace Tests\Feature;

use App\Models\PpbGame;
use App\Services\Ppb\ScheduleVersion;
use Illuminate\Support\Facades\{DB, Http};
use Tests\Support\ScheduleSyncFixture;
use Tests\TestCase;

class ScheduleTimeOrderTest extends TestCase
{
    use ScheduleSyncFixture;

    private const URL = 'https://v2.csdatw.xyz/admin/games';

    protected function setUp(): void
    {
        parent::setUp();
        $this->scheduleDatabase();
        $this->staff();
        DB::statement('CREATE UNIQUE INDEX active_numbers ON ppb_games(month_key, game_type, active_number)');
        $profiles = json_decode(file_get_contents(database_path('data/legacy-import-20261126/analysts.json')), true, flags: JSON_THROW_ON_ERROR);
        foreach ($profiles as $profile) {
            DB::table('ppb_analysts')->where('id', $profile['id'])->update(['name' => $profile['name']]);
        }
    }

    private function add(string $match, string $time, int $type = 1, ?int $before = null): PpbGame
    {
        $response = $this->post(self::URL, [
            'game_type' => $type, 'match_date' => '2026-12-28', 'match_time' => $time,
            'matchup_mode' => 'manual', 'manual_league' => '美國職籃', 'manual_matchup' => $match,
            'position' => $before ? 'before' : 'append', 'anchor_id' => $before,
            'short' => [1=>11, 2=>12, 3=>13, 4=>14, 5=>15], 'bonus_id' => 16, 'reviewer_analyst_id' => 21,
            'play_type' => 2, 'market_type' => 1,
        ])->assertSessionHasNoErrors();
        $game = PpbGame::latest('id')->firstOrFail();
        $response->assertRedirect(self::URL.($before ? '?p=1#ppb-game-'.$game->id : ''));
        return $game;
    }

    private function edit(PpbGame $game, array $changes, bool $modal = true)
    {
        $url = self::URL.'/'.$game->id;
        $query = $modal ? '?modal=1' : '';
        $page = $this->get($url.'/edit'.$query)->assertOk()->assertSee('運彩ABC')->assertSee('Rooney');
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$page->getContent());
        $x = new \DOMXPath($dom);
        $time = $x->evaluate('string(//select[@name="match_time"]/option[@selected]/@value)');
        self::assertSame($game->fresh()->recommended_at->tz('Asia/Taipei')->format('H:i'), $time);
        $pairs = [];
        foreach ($x->query('//form[@id="ppbScheduleForm"]//*[@name and not(@disabled)]') as $field) {
            if ($field->getAttribute('type') === 'checkbox' && !$field->hasAttribute('checked')) continue;
            $value = match ($field->tagName) {
                'select' => ($x->query('./option[@selected]', $field)->item(0) ?? $field->getElementsByTagName('option')->item(0))->getAttribute('value'),
                'textarea' => trim($field->textContent),
                default => $field->getAttribute('value'),
            };
            $pairs[] = urlencode($field->getAttribute('name')).'='.urlencode($value);
        }
        parse_str(implode('&', $pairs), $data);
        self::assertNotEmpty($data['edit_baseline']);
        return $this->putJson($url.$query, $changes + $data);
    }

    private function order(array $ids, int $type = 1): void
    {
        $games = PpbGame::where('game_type', $type)->orderBy('game_number')->get();
        self::assertSame($ids, $games->modelKeys());
        foreach (['game_number', 'active_number'] as $column) {
            self::assertSame(range(1, count($ids)), $games->pluck($column)->all());
        }
    }

    public function test_time_and_date_reorder_only_their_series_then_insert_and_delete(): void
    {
        $a = $this->add('克里夫蘭騎士@波士頓塞爾提克', '11:00');
        $b = $this->add('金州勇士@鳳凰城太陽', '11:00');
        $c = $this->add('休士頓火箭@金州勇士', '16:00');
        $extra = $this->add('金州勇士@鳳凰城太陽', '16:00', 2);
        $a->update(['notes' => '{"lottery_no":"00364","notes":"保留"}']);
        $this->edit($a, ['match_time'=>'16:00'])->assertRedirect();
        $this->order([$b->id, $a->id, $c->id]);
        self::assertSame('2026-12-28 08:00:00', $a->fresh()->getRawOriginal('recommended_at'));
        $this->edit($a, ['match_date'=>'2026-12-29'], false)->assertRedirect();
        $this->order([$b->id, $c->id, $a->id]);
        self::assertSame($a->notes, $a->fresh()->notes);
        $this->order([$extra->id], 2);
        Http::assertNothingSent();

        $insert = $this->add('多倫多暴龍@曼斐斯灰熊', '11:00', 1, $c->id);
        $this->order([$b->id, $insert->id, $c->id, $a->id]);
        $this->delete(self::URL.'/'.$insert->id, ['revision_token'=>ScheduleVersion::game($insert)])->assertRedirect();
        $this->order([$b->id, $c->id, $a->id]);
    }

    public function test_extra_games_keep_ties_and_allow_separate_identical_matchups(): void
    {
        $a = $this->add('金州勇士@鳳凰城太陽', '16:00', 2);
        $b = $this->add('金州勇士@鳳凰城太陽', '16:00', 2);
        $this->edit($b, ['match_time'=>'11:00'])->assertRedirect();
        $this->order([$b->id, $a->id], 2);
    }

    public function test_locked_neighbour_rolls_back_the_entire_time_change(): void
    {
        $a = $this->add('金州勇士@鳳凰城太陽', '11:00');
        $b = $this->add('休士頓火箭@金州勇士', '11:00');
        $b->forceFill(['wp_locked_at'=>now()])->save();
        $this->edit($a, ['match_time'=>'16:00'])->assertUnprocessable()->assertJsonValidationErrors('schedule');
        DB::table('ppb_games')->where('id', $b->id)->update(['wp_locked_at'=>null]);
        DB::table('ppb_submissions')->insert(['game_id'=>$b->id,'assignment_id'=>$b->assignments()->first()->id,'kind'=>'pick','status'=>'submitted','submitted_analyst_id'=>11]);
        $this->edit($a, ['match_time'=>'16:00'])->assertUnprocessable()->assertJsonValidationErrors('schedule');
        $this->order([$a->id, $b->id]);
        self::assertSame($a->getRawOriginal('recommended_at'), $a->fresh()->getRawOriginal('recommended_at'));
        self::assertSame(0, DB::table('ppb_schedule_events')->where('event', 'renumber.time')->count());
    }

    public function test_validation_returns_an_enabled_create_form(): void
    {
        $url = self::URL.'/create?modal=1';
        $this->from($url)->post(self::URL, ['position'=>'append', 'match_date'=>'2026-12-28'])
            ->assertRedirect($url)->assertSessionHasErrors('match_time');
        $page = $this->get($url)->assertOk();
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$page->getContent());
        $x = new \DOMXPath($dom);
        self::assertSame('確定新增', $x->evaluate('string(//button[@data-create-game and not(@disabled)])'));
        self::assertSame(0, PpbGame::count());
    }

    public function test_earlier_locked_game_stays_fixed_when_later_games_trade_places(): void
    {
        $first = $this->add('克里夫蘭騎士@波士頓塞爾提克', '11:00');
        $first->forceFill(['wp_locked_at'=>now()])->save();
        $a = $this->add('金州勇士@鳳凰城太陽', '16:00');
        $b = $this->add('休士頓火箭@金州勇士', '16:00');
        $before = $first->fresh()->getAttributes();
        $this->edit($b, ['match_time'=>'11:00'])->assertRedirect();
        $this->order([$first->id, $b->id, $a->id]);
        self::assertSame($before, $first->fresh()->getAttributes());
    }

    public function test_locked_december_inversion_does_not_block_local_moves_in_either_direction(): void
    {
        // Reproduce the existing December order in UTC, without using the editor to fix history.
        DB::table('sqlite_sequence')->insert(['name'=>'ppb_games', 'seq'=>712]);
        $g1 = $this->add('克里夫蘭騎士@波士頓塞爾提克', '11:00');
        $g2 = $this->add('金州勇士@鳳凰城太陽', '11:00');
        self::assertSame(713, $g1->id);
        $g1->forceFill(['recommended_at'=>'2026-12-10 03:00:00', 'wp_locked_at'=>now()])->save();
        $g2->update(['recommended_at'=>'2026-12-01 03:00:00']);
        DB::table('ppb_submissions')->insert(['game_id'=>$g2->id, 'assignment_id'=>$g2->assignments()->first()->id,
            'kind'=>'pick', 'status'=>'submitted', 'submitted_analyst_id'=>11]);
        $history = fn () => DB::table('ppb_games')->whereIn('id', [$g1->id, $g2->id])->orderBy('id')->get()->toArray();
        $before = $history();
        $a = $this->add('多倫多暴龍@曼斐斯灰熊', '11:00');
        $b = $this->add('金州勇士@洛杉磯快艇', '16:00');
        $c = $this->add('底特律活塞@奧克拉荷馬雷霆', '16:00');
        $edited = $this->add('休士頓火箭@金州勇士', '16:00');
        $edited->update(['notes'=>'{"lottery_no":"00364"}']);
        $prefix = [$g1->id, $g2->id, $a->id];
        $events = fn () => DB::table('ppb_schedule_events')->where('event', 'renumber.time')->orderBy('game_id')->pluck('game_id')->all();

        $this->edit($edited, ['match_time'=>'11:00'])->assertRedirect();
        $this->order([...$prefix, $edited->id, $b->id, $c->id]);
        self::assertSame('2026-12-28 03:00:00', $edited->fresh()->getRawOriginal('recommended_at'));
        self::assertSame([$b->id, $c->id, $edited->id], $events());
        self::assertEquals($before, $history());

        $this->edit($edited, ['match_date'=>'2026-12-29'], false)->assertRedirect();
        $this->order([...$prefix, $b->id, $c->id, $edited->id]);
        self::assertSame([$b->id, $b->id, $c->id, $c->id, $edited->id, $edited->id], $events());
        self::assertEquals($before, $history());
        self::assertSame($edited->notes, $edited->fresh()->notes);
        Http::assertNothingSent();
    }

    public function test_adjacent_inversion_is_not_part_of_move_but_a_crossed_lock_blocks_it(): void
    {
        $late = $this->add('多倫多暴龍@曼斐斯灰熊', '16:00');
        $late->forceFill(['recommended_at'=>'2026-12-30 08:00:00', 'wp_locked_at'=>now()])->save();
        $a = $this->add('金州勇士@洛杉磯快艇', '16:00');
        $b = $this->add('底特律活塞@奧克拉荷馬雷霆', '16:00');
        $edited = $this->add('休士頓火箭@金州勇士', '16:00');
        $a->forceFill(['wp_locked_at'=>now()])->save();
        $this->edit($edited, ['match_time'=>'11:00'])->assertUnprocessable()->assertJsonValidationErrors('schedule');
        $this->order([$late->id, $a->id, $b->id, $edited->id]);
        self::assertSame(0, DB::table('ppb_schedule_events')->where('event', 'renumber.time')->count());

        $a->forceFill(['wp_locked_at'=>null])->save();
        $this->edit($edited, ['match_time'=>'11:00'])->assertRedirect();
        $this->order([$late->id, $edited->id, $a->id, $b->id]);
        $this->edit($edited, ['match_date'=>'2026-12-27'])->assertRedirect();
        $this->order([$late->id, $edited->id, $a->id, $b->id]);
        self::assertSame(3, DB::table('ppb_schedule_events')->where('event', 'renumber.time')->count());
    }

    public function test_past_slot_and_cross_month_still_fail(): void
    {
        $game = $this->add('金州勇士@鳳凰城太陽', '16:00');
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-28 12:00', 'Asia/Taipei'));
        $this->edit($game, ['match_time'=>'11:00'])->assertUnprocessable()->assertJsonPath('errors.match_date.0', '推薦時間必須大於目前時間');
        $this->edit($game, ['match_date'=>'2027-01-01'])->assertUnprocessable()->assertJsonValidationErrors('schedule');
        self::assertSame($game->getRawOriginal('recommended_at'), $game->fresh()->getRawOriginal('recommended_at'));
    }
}
