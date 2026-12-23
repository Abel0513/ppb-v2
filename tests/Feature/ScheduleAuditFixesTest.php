<?php
namespace Tests\Feature;

use App\Models\PpbGame;
use App\Services\Ppb\ScheduleManager;
use App\Services\Ppb\SchedulePickDisplay;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

/** 2026-12-16 schedule audit: old shiftEdit slot moves (ADM:1366-1396) and old shift card text (ADM:247-327). */
class ScheduleAuditFixesTest extends TestCase
{
    use LineBusinessFixture;

    private function prepare(): void
    {
        $this->businessDatabase();
        DB::statement('ALTER TABLE ppb_games ADD COLUMN has_long_article INTEGER DEFAULT 0');
        DB::statement('CREATE UNIQUE INDEX ppb_assign_unique_origin ON ppb_assignments (game_id, original_analyst_id, kind)');
        DB::table('ppb_analysts')->insert(['id' => 9, 'name' => 'Synthetic 9', 'status' => 'active']);
        DB::table('ppb_submissions')->delete();
        DB::table('ppb_assignments')->delete();
        foreach ([[10, 1, 7], [11, 2, 8]] as [$id, $slot, $analyst]) {
            DB::table('ppb_assignments')->insert(['id' => $id, 'game_id' => 1, 'kind' => 'pick', 'slot_no' => $slot, 'status' => 'active', 'original_analyst_id' => $analyst, 'current_analyst_id' => $analyst]);
            DB::table('ppb_submissions')->insert(['id' => $id, 'game_id' => 1, 'assignment_id' => $id, 'kind' => 'pick', 'status' => 'submitted', 'submitted_analyst_id' => $analyst, 'recommend_pick' => 'REC'.$id, 'analysis_text' => 'TEXT'.$id]);
        }
    }

    private function edit(array $short): void
    {
        app(ScheduleManager::class)->update(PpbGame::find(1), ['month_key' => '2026-12', 'game_type' => 1], ['short' => $short]);
    }

    private function slots(): array
    {
        return DB::table('ppb_assignments')->orderBy('id')->get(['id', 'kind', 'slot_no', 'original_analyst_id', 'current_analyst_id'])
            ->map(fn ($a) => [(int) $a->id, $a->kind, (int) $a->slot_no, (int) $a->original_analyst_id, (int) $a->current_analyst_id])->all();
    }

    public function test_swapping_two_short_analysts_saves_like_old_shift_edit(): void
    {
        $this->prepare();
        $this->edit([1 => 8, 2 => 7]);
        self::assertSame([[10, 'pick', 1, 8, 8], [11, 'pick', 2, 7, 7]], $this->slots());
        self::assertSame([10 => 8, 11 => 7], DB::table('ppb_submissions')->orderBy('id')->pluck('submitted_analyst_id', 'id')->map(fn ($v) => (int) $v)->all());
    }

    public function test_moving_an_analyst_to_another_slot_and_clearing_the_old_slot_saves(): void
    {
        $this->prepare();
        $this->edit([1 => 8]);
        self::assertSame([[10, 'pick', 1, 8, 8]], $this->slots());
        self::assertSame(0, DB::table('ppb_submissions')->where('id', 11)->count());
    }

    public function test_re_adding_an_absent_original_analyst_is_a_clear_validation_error_not_a_crash(): void
    {
        $this->prepare();
        DB::table('ppb_assignments')->where('id', 11)->update(['current_analyst_id' => 9]);
        $before = $this->slots();
        try {
            $this->edit([1 => 7, 2 => 9, 3 => 8]);
            self::fail('Expected validation error.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('不能再排一次', $e->getMessage());
        }
        self::assertSame($before, $this->slots());
    }

    public function test_admin_card_shows_native_manuscript_substitute_suffix_and_v2_result(): void
    {
        $this->prepare();
        DB::table('ppb_assignments')->where('id', 11)->update(['current_analyst_id' => 9]);
        DB::table('ppb_assignments')->insert(['id' => 12, 'game_id' => 1, 'kind' => 'bonus', 'slot_no' => 1, 'status' => 'active', 'original_analyst_id' => 7, 'current_analyst_id' => 8]);
        DB::table('ppb_submissions')->insert(['id' => 12, 'game_id' => 1, 'assignment_id' => 12, 'kind' => 'bonus', 'status' => 'submitted', 'submitted_analyst_id' => 8, 'recommend_pick' => 'BONUS', 'analysis_text' => 'B']);
        DB::statement('CREATE TABLE ppb_evaluation_ratings (id INTEGER PRIMARY KEY, source_type TEXT, source_id INTEGER, result_state INTEGER NULL)');
        DB::table('ppb_evaluation_ratings')->insert(['source_type' => 'v2', 'source_id' => 10, 'result_state' => 1]);
        $games = PpbGame::with('assignments')->whereKey(1)->get();
        $display = app(SchedulePickDisplay::class)->load($games)['assigned'];
        self::assertSame('REC10', $display[10]['recommend_pick']);
        self::assertSame('TEXT10', $display[10]['short_analysis']);
        self::assertSame(1, $display[10]['is_win']);
        self::assertSame('REC11( 代Synthetic 8 )', $display[11]['recommend_pick']);
        self::assertSame('BONUS(代Synthetic 7)', $display[12]['recommend_pick']);
        self::assertSame([10 => 1], collect(app(SchedulePickDisplay::class)->load($games, false)['assigned'])->map(fn ($p) => (int) ($p['is_win'] ?? 0))->filter()->all());
    }
}
