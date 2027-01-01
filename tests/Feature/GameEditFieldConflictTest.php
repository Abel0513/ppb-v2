<?php

namespace Tests\Feature;

use App\Models\PpbAssignment;
use App\Models\PpbGame;
use App\Services\Ppb\GameEditRevision;
use App\Services\Ppb\Line\AnalystPortal;
use App\Services\Ppb\Line\WorkbenchAutosave;
use App\Services\Ppb\ScheduleManager;
use App\Services\Ppb\ScheduleVersion;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Support\ScheduleSyncFixture;
use Tests\TestCase;

class GameEditFieldConflictTest extends TestCase
{
    use ScheduleSyncFixture;
    private const HOST = 'https://v2.csdatw.xyz';

    private function prepare(): PpbGame
    {
        $this->scheduleDatabase();
        config(['app.key' => 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=']);
        $this->staff();
        Schema::table('ppb_submissions', function (Blueprint $t) {
            $t->text('recommend_pick')->nullable(); $t->text('analysis_text')->nullable();
            $t->text('content_body')->nullable(); $t->timestamp('submitted_at')->nullable();
            $t->integer('last_edited_by_account_id')->nullable(); $t->timestamps();
        });
        Schema::create('ppb_manuscript_drafts', function (Blueprint $t) {
            $t->integer('assignment_id'); $t->integer('analyst_id');
        });
        (require database_path('migrations/2026_12_06_000021_create_ppb_line_manuscript_states.php'))->up();
        (require database_path('migrations/2026_12_30_000046_add_score_profile_to_manuscript_states.php'))->up();
        $this->postJson(self::HOST.'/admin/games', [
            'short' => [1=>11, 2=>12, 3=>13, 4=>14, 5=>15], 'bonus_id'=>16, 'reviewer_analyst_id'=>21,
            'game_type'=>1, 'match_date'=>'2026-12-15', 'match_time'=>'11:00',
            'matchup_mode'=>'manual', 'manual_league'=>'Fixture league', 'manual_matchup'=>'Away@Home',
            'play_type'=>5, 'manual_play'=>'Original play',
        ])->assertRedirect();
        $g = PpbGame::sole();
        $a = $g->assignments()->where('kind','pick')->where('slot_no',1)->sole();
        DB::table('ppb_submissions')->insert(['id'=>1, 'assignment_id'=>$a->id, 'game_id'=>$g->id,
            'kind'=>'pick', 'status'=>'submitted', 'submitted_analyst_id'=>11,
            'recommend_pick'=>'Original recommendation', 'analysis_text'=>"Original\n\nparagraph",
            'submitted_at'=>now(), 'created_at'=>now(), 'updated_at'=>now()]);
        return $g;
    }

    /** Submit the real rendered browser form, including its trusted baseline and disabled controls. */
    private function form(PpbGame $game, string $query = '?modal=1', bool $expectBaseline = true): array
    {
        $html = $this->get(self::HOST.'/admin/games/'.$game->id.'/edit'.$query)->assertOk()->getContent();
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
        $x = new \DOMXPath($dom); $pairs = [];
        foreach ($x->query('//form[@id="ppbScheduleForm"]//*[@name and not(@disabled)]') as $field) {
            if ($field->getAttribute('type') === 'checkbox' && !$field->hasAttribute('checked')) continue;
            $value = match ($field->tagName) {
                'select' => ($x->query('./option[@selected]', $field)->item(0) ?? $field->getElementsByTagName('option')->item(0))->getAttribute('value'),
                'textarea' => preg_replace('/^\r?\n/', '', $field->textContent),
                default => $field->getAttribute('value'),
            };
            $pairs[] = urlencode($field->getAttribute('name')).'='.urlencode($value);
        }
        parse_str(implode('&', $pairs), $data);
        if ($expectBaseline) self::assertNotEmpty($data['edit_baseline']);
        else self::assertArrayNotHasKey('edit_baseline', $data);
        return $data;
    }

    private function save(PpbGame $game, array $data)
    {
        return $this->put(self::HOST.'/admin/games/'.$game->id.'?modal=1', $data);
    }

    private function autosave(PpbGame $game, string $body): void
    {
        $a = $game->assignments()->where('kind','pick')->where('slot_no',1)->sole();
        $row = DB::table('ppb_submissions')->where('assignment_id',$a->id)->sole();
        app(WorkbenchAutosave::class)->save(11, ['pick_id'=>$a->id,
            'revision_token'=>app(AnalystPortal::class)->version($a,$row,$game->fresh()),
            'recommend_pick'=>$row->recommend_pick, 'short_analysis'=>$body]);
    }

    public function test_unchanged_autosave_timestamp_and_game_touch_do_not_block_admin_edit(): void
    {
        $g = $this->prepare(); $data = $this->form($g);
        $before = DB::table('ppb_submissions')->value('updated_at');
        $this->travel(2)->seconds();
        $this->autosave($g, "Original\n\nparagraph");
        $g->touch();
        self::assertNotSame($before, DB::table('ppb_submissions')->value('updated_at'));
        $this->save($g, array_replace($data,['manual_play'=>'Admin play']))->assertSessionHasNoErrors()->assertRedirect();
        self::assertSame('Admin play', $g->fresh()->play_value);
        self::assertSame("Original\n\nparagraph", DB::table('ppb_submissions')->value('analysis_text'));
        Http::assertNothingSent();
    }

    public function test_background_number_fill_is_preserved_when_stale_form_did_not_edit_number(): void
    {
        $g = $this->prepare(); $data = $this->form($g);
        app(ScheduleManager::class)->fillUnpublishedLotteryNumber($g, '804', ScheduleVersion::number($g));
        $this->save($g, array_replace($data,['manual_play'=>'Admin play']))->assertSessionHasNoErrors()->assertRedirect();
        self::assertSame('804', $g->fresh()->lotteryNumber());
        self::assertSame('Admin play', $g->fresh()->play_value);
        Http::assertNothingSent();
    }

    public function test_background_new_manuscript_is_not_overwritten_by_untouched_form_fields(): void
    {
        $g = $this->prepare(); $data = $this->form($g);
        $this->autosave($g, "Analyst new\n\nparagraph");
        $this->save($g, array_replace($data,['manual_play'=>'Admin play']))->assertSessionHasNoErrors()->assertRedirect();
        self::assertSame("Analyst new\n\nparagraph", DB::table('ppb_submissions')->value('analysis_text'));
    }

    public function test_two_editors_changing_same_field_still_conflict_and_write_nothing(): void
    {
        $g = $this->prepare(); $first = $this->form($g); $second = $this->form($g);
        $this->save($g, array_replace($first,['manual_play'=>'First editor']))->assertRedirect();
        $this->save($g, array_replace($second,['manual_play'=>'Second editor']))->assertConflict()->assertSee('這次修改未儲存');
        self::assertSame('First editor', $g->fresh()->play_value);
    }

    public function test_concurrent_edits_to_different_fields_merge_and_preserve_both(): void
    {
        $g = $this->prepare(); $first = $this->form($g); $second = $this->form($g);
        $this->save($g, array_replace($first,['manual_play'=>'First editor']))->assertRedirect();
        $this->save($g, array_replace($second,['manual_league'=>'Second league']))->assertSessionHasNoErrors()->assertRedirect();
        self::assertSame('First editor', $g->fresh()->play_value);
        self::assertSame('Second league', $g->fresh()->league);
    }

    public function test_real_manuscript_conflict_is_rejected_but_other_text_field_can_merge(): void
    {
        $g = $this->prepare(); $data = $this->form($g);
        $this->autosave($g, 'Analyst edited body');
        $this->save($g, array_replace($data,['short_analysis1'=>'Admin edited body']))->assertConflict();
        self::assertSame('Analyst edited body', DB::table('ppb_submissions')->value('analysis_text'));
        $this->save($g, array_replace($data,['recommend_pick1'=>'Admin recommendation']))->assertSessionHasNoErrors()->assertRedirect();
        self::assertSame('Analyst edited body', DB::table('ppb_submissions')->value('analysis_text'));
        self::assertSame('Admin recommendation', DB::table('ppb_submissions')->value('recommend_pick'));
    }

    public function test_no_concurrent_change_saves_and_forged_baseline_fails_closed(): void
    {
        $g = $this->prepare(); $data = $this->form($g);
        $this->save($g, array_replace($data,['manual_play'=>'Saved play']))->assertSessionHasNoErrors()->assertRedirect();
        self::assertSame('Saved play', $g->fresh()->play_value);
        $data = $this->form($g); $data['edit_baseline'] .= 'tampered';
        $this->save($g, array_replace($data,['manual_play'=>'Forged play']))->assertConflict();
        self::assertSame('Saved play', $g->fresh()->play_value);
    }

    public function test_editing_lottery_number_conflicts_with_concurrent_number_fill(): void
    {
        $g = $this->prepare(); $data = $this->form($g);
        app(ScheduleManager::class)->fillUnpublishedLotteryNumber($g,'804',ScheduleVersion::number($g));
        $this->save($g, array_replace($data,['lottery_no'=>'805']))->assertConflict();
        self::assertSame('804', $g->fresh()->lotteryNumber());
    }
    public function test_offer_state_change_and_exact_hidden_start_time_are_preserved(): void
    {
        $g = $this->prepare();
        $g->update(['starts_at'=>'2026-12-15 07:00:27']);
        $data = $this->form($g);
        $a = $g->assignments()->where('kind','pick')->where('slot_no',1)->sole();
        DB::table('ppb_line_manuscript_states')->insert(['assignment_id'=>$a->id,'open_substitute'=>true]);
        $this->save($g, array_replace($data,['manual_play'=>'Admin play']))->assertSessionHasNoErrors()->assertRedirect();
        self::assertTrue((bool) DB::table('ppb_line_manuscript_states')->value('open_substitute'));
        self::assertSame('2026-12-15 07:00:27', $g->fresh()->starts_at->format('Y-m-d H:i:s'));
    }

    public function test_content_edit_cannot_silently_become_a_replacement_analysts_manuscript(): void
    {
        $g = $this->prepare(); $data = $this->form($g);
        $a = $g->assignments()->where('kind','pick')->where('slot_no',1)->sole();
        DB::table('ppb_assignments')->where('id',$a->id)->update(['current_analyst_id'=>16]);
        $this->save($g, array_replace($data,['short_analysis1'=>'Wrong author body']))->assertConflict();
        self::assertSame("Original\n\nparagraph", DB::table('ppb_submissions')->value('analysis_text'));
    }

    public function test_baseline_describes_rendered_prefill_even_if_autosave_runs_during_get(): void
    {
        $g = $this->prepare(); $updated = false;
        \Illuminate\Support\Facades\View::composer('ppb.games-form', function () use ($g, &$updated) {
            if ($updated) return;
            $updated = true;
            // Controller has already captured slotContent; the page must sign that prefill,
            // not query a newer manuscript and mistakenly treat the older displayed text as an edit.
            $this->autosave($g, 'New body while rendering');
        });
        $data = $this->form($g);
        self::assertSame("Original\n\nparagraph", $data['short_analysis1']);
        $this->save($g, array_replace($data,['manual_play'=>'Admin play']))->assertSessionHasNoErrors()->assertRedirect();
        self::assertSame('New body while rendering', DB::table('ppb_submissions')->value('analysis_text'));
    }

    public function test_play_mode_switch_cannot_overwrite_concurrent_edit_to_same_logical_value(): void
    {
        $g = $this->prepare();
        $g->update(['play_type'=>1, 'play_value'=>'2.5', 'market_type'=>1]);
        $first = $this->form($g); $second = $this->form($g);
        $this->save($g, array_replace($first,['play_value'=>'3.5']))->assertSessionHasNoErrors()->assertRedirect();
        $this->save($g, array_replace($second,['play_type'=>5,'manual_play'=>'Manual replacement']))->assertConflict();
        self::assertSame('3.5', $g->fresh()->play_value);
        self::assertSame(1, $g->fresh()->play_type);
    }

    public function test_switching_matchup_mode_conflicts_with_concurrent_manual_matchup_change(): void
    {
        $g = $this->prepare(); $data = $this->form($g);
        $g->update(['away_team'=>'New away', 'matchup_text'=>'Fixture league New away@Home']);
        // Detect the true conflict before consulting any requested new fixture or sending HTTP.
        $this->save($g, array_replace($data,['matchup_mode'=>'fixture','fixture_id'=>999]))->assertConflict();
        self::assertSame('New away', $g->fresh()->away_team);
        Http::assertNothingSent();
    }

    public function test_json_rebase_does_not_mutate_original_intent_before_transaction_retry(): void
    {
        $g = $this->prepare(); $data = $this->form($g);
        $this->travel(2)->seconds(); $g->touch();
        $request = \Illuminate\Http\Request::create('/admin/games/'.$g->id, 'PUT', [], [], [],
            ['CONTENT_TYPE'=>'application/json'], json_encode(array_replace($data,['manual_play'=>'Admin play'])));
        $original = $request->all();
        $revisions = app(GameEditRevision::class);
        $first = $revisions->merge($request, $g->fresh());
        self::assertSame($original, $request->all());
        $second = $revisions->merge($request, $g->fresh());
        self::assertSame($first->all(), $second->all());
        self::assertSame('Admin play', $second->input('manual_play'));
    }

    public static function legacyValidationRetries(): array
    {
        return [['', 'number'], ['?modal=1', 'number'], ['', 'manuscript'], ['?modal=1', 'manuscript']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('legacyValidationRetries')]
    public function test_legacy_validation_retry_never_mints_a_baseline_or_overwrites_background_values(string $query, string $background): void
    {
        $g = $this->prepare(); $data = $this->form($g, $query);
        unset($data['edit_baseline']); // Actual pre-deployment form has only the old revision.
        $url = self::HOST.'/admin/games/'.$g->id;
        $data['reviewer_analyst_id'] = '';
        $data['manual_play'] = 'Admin retry';
        $this->from($url.'/edit'.$query)->put($url.$query, $data)->assertRedirect($url.'/edit'.$query)
            ->assertSessionHasErrors('reviewer_analyst_id');
        if ($background === 'number') app(ScheduleManager::class)->fillUnpublishedLotteryNumber($g, '804', ScheduleVersion::number($g));
        else $this->autosave($g, 'Analyst saved after validation');

        $retry = $this->form($g, $query, false);
        self::assertSame($data['revision_token'], $retry['revision_token']);
        $retry['reviewer_analyst_id'] = 21;
        $this->put($url.$query, $retry)->assertConflict();
        self::assertSame('Original play', $g->fresh()->play_value);
        self::assertSame($background === 'number' ? '804' : null, $g->fresh()->lotteryNumber());
        self::assertSame($background === 'manuscript' ? 'Analyst saved after validation' : "Original\n\nparagraph", DB::table('ppb_submissions')->value('analysis_text'));
        Http::assertNothingSent();
    }

    public static function editPageKinds(): array { return [[''], ['?modal=1']]; }

    #[\PHPUnit\Framework\Attributes\DataProvider('editPageKinds')]
    public function test_new_form_keeps_original_baseline_after_validation_and_merges_background_changes(string $query): void
    {
        $g = $this->prepare(); $data = $this->form($g, $query);
        $url = self::HOST.'/admin/games/'.$g->id;
        $data['reviewer_analyst_id'] = ''; $data['manual_play'] = 'Admin retry';
        $this->from($url.'/edit'.$query)->put($url.$query, $data)->assertRedirect()->assertSessionHasErrors('reviewer_analyst_id');
        app(ScheduleManager::class)->fillUnpublishedLotteryNumber($g, '804', ScheduleVersion::number($g));
        $this->autosave($g, 'New analyst body');
        $retry = $this->form($g, $query);
        self::assertSame($data['edit_baseline'], $retry['edit_baseline']);
        self::assertSame($data['revision_token'], $retry['revision_token']);
        $retry['reviewer_analyst_id'] = 21;
        $this->put($url.$query, $retry)->assertSessionHasNoErrors()->assertRedirect();
        self::assertSame('Admin retry', $g->fresh()->play_value);
        self::assertSame('804', $g->fresh()->lotteryNumber());
        self::assertSame('New analyst body', DB::table('ppb_submissions')->value('analysis_text'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('editPageKinds')]
    public function test_legacy_form_validation_retry_without_concurrent_change_still_saves(string $query): void
    {
        $g = $this->prepare(); $data = $this->form($g, $query); unset($data['edit_baseline']);
        $url = self::HOST.'/admin/games/'.$g->id;
        $data['reviewer_analyst_id'] = ''; $data['manual_play'] = 'Legacy retry';
        $this->from($url.'/edit'.$query)->put($url.$query, $data)->assertRedirect()->assertSessionHasErrors('reviewer_analyst_id');
        $retry = $this->form($g, $query, false); $retry['reviewer_analyst_id'] = 21;
        $this->put($url.$query, $retry)->assertSessionHasNoErrors()->assertRedirect();
        self::assertSame('Legacy retry', $g->fresh()->play_value);
    }

    public function test_play_and_matchup_mode_switches_without_conflicts_save_and_preserve_number_and_body(): void
    {
        $g = $this->prepare(); $data = $this->form($g);
        app(ScheduleManager::class)->fillUnpublishedLotteryNumber($g, '804', ScheduleVersion::number($g));
        $this->fixture(1, ['starts_at'=>'2026-12-15 06:30:00']);
        $fixture = DB::table('ppb_sport_fixtures')->where('id',1)->sole();
        $data = array_replace($data, ['matchup_mode'=>'fixture', 'fixture_id'=>1,
            'fixture_stamp'=>\App\Services\Ppb\Schedule\FixtureIdentity::stamp($fixture),
            'play_type'=>1, 'play_value'=>'2.5', 'market_type'=>1]);
        $this->save($g, $data)->assertSessionHasNoErrors()->assertRedirect();
        self::assertSame('fixture', $g->fresh()->matchup_mode);
        self::assertSame(1, $g->fresh()->fixture_id);
        self::assertSame('2.5', $g->fresh()->play_value);
        self::assertSame('804', $g->fresh()->lotteryNumber());
        self::assertSame("Original\n\nparagraph", DB::table('ppb_submissions')->value('analysis_text'));
        $data = $this->form($g);
        $this->save($g, array_replace($data, ['matchup_mode'=>'manual','fixture_id'=>'',
            'manual_league'=>'Manual league','manual_matchup'=>'Away@Home',
            'play_type'=>5,'manual_play'=>'Manual play']))->assertSessionHasNoErrors()->assertRedirect();
        self::assertSame('manual', $g->fresh()->matchup_mode);
        self::assertNull($g->fresh()->fixture_id);
        self::assertSame('Manual play', $g->fresh()->play_value);
        self::assertSame('804', $g->fresh()->lotteryNumber());
        Http::assertNothingSent();
    }

}
