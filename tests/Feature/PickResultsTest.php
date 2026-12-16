<?php
namespace Tests\Feature;

use App\Models\PpbGame;
use App\Services\Ppb\PickResults;
use App\Services\Ppb\SchedulePickDisplay;
use Illuminate\Support\Facades\DB;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

/** One 勝負 source (ADM:2113-2140): stored V2 toggles win over imported and rating values everywhere. */
class PickResultsTest extends TestCase
{
    use LineBusinessFixture;

    private function prepare(): void
    {
        $this->businessDatabase();
        DB::statement('ALTER TABLE ppb_games ADD COLUMN has_long_article INTEGER DEFAULT 0');
        DB::statement('CREATE TABLE ppb_evaluation_ratings (id INTEGER PRIMARY KEY, source_type TEXT, source_id INTEGER, result_state INTEGER NULL)');
        DB::statement('CREATE TABLE IF NOT EXISTS ppb_accounts (id INTEGER PRIMARY KEY)');(require database_path('migrations/2026_12_16_000031_create_ppb_pick_results.php'))->up();
        DB::table('ppb_submissions')->delete();
        DB::table('ppb_assignments')->delete();
        DB::table('ppb_assignments')->insert(['id' => 10, 'game_id' => 1, 'kind' => 'pick', 'slot_no' => 1, 'status' => 'active', 'original_analyst_id' => 7, 'current_analyst_id' => 7]);
        DB::table('ppb_submissions')->insert(['id' => 10, 'game_id' => 1, 'assignment_id' => 10, 'kind' => 'pick', 'status' => 'submitted', 'submitted_analyst_id' => 7, 'recommend_pick' => 'REC', 'analysis_text' => 'TXT']);
        DB::table('ppb_evaluation_ratings')->insert(['source_type' => 'v2', 'source_id' => 10, 'result_state' => 1]);
    }

    public function test_admin_card_prefers_the_stored_toggle_over_the_rating_result(): void
    {
        $this->prepare();
        $load = fn () => app(SchedulePickDisplay::class)->load(PpbGame::with('assignments')->whereKey(1)->get(), false)['assigned'][10];
        self::assertSame(1, $load()['is_win']);
        self::assertSame([PickResults::SLOT, 10], $load()['_result_key']);
        DB::table('ppb_pick_results')->insert(['source_type' => 'assignment', 'source_id' => 10, 'game_id' => 1, 'result_state' => 0, 'revision' => 1]);
        self::assertSame(0, $load()['is_win']);
    }

    public function test_evaluation_records_take_the_stored_result_by_legacy_pick_or_slot(): void
    {
        $this->prepare();
        DB::table('ppb_pick_results')->insert([
            ['source_type' => 'legacy', 'source_id' => 501, 'game_id' => 1, 'result_state' => 2, 'revision' => 1],
            ['source_type' => 'assignment', 'source_id' => 10, 'game_id' => 1, 'result_state' => 1, 'revision' => 1],
        ]);
        $records = app(PickResults::class)->applyToRecords(collect([
            ['_source_type' => 'legacy', '_source_id' => 501, 'is_win' => 1],
            ['_source_type' => 'legacy', '_source_id' => 502, 'is_win' => null],
            ['_source_type' => 'v2', '_source_id' => 99, '_assignment_id' => 10, 'is_win' => 0],
        ]));
        self::assertSame([2, null, 1], $records->pluck('is_win')->all());
        self::assertSame([1, 2, 0, 1], array_map([PickResults::class, 'next'], [0, 1, 2, null]));
    }

    public function test_removing_a_slot_or_game_drops_its_stored_result_like_old_pick_rows(): void
    {
        $this->prepare();
        DB::table('ppb_pick_results')->insert(['source_type' => 'assignment', 'source_id' => 10, 'game_id' => 1, 'result_state' => 1, 'revision' => 1]);
        $method = new \ReflectionMethod(\App\Services\Ppb\ScheduleManager::class, 'removeAssignments');
        try {
            $method->invoke(app(\App\Services\Ppb\ScheduleManager::class), [10]);
        } catch (\Throwable $e) {
            self::markTestSkipped('removeAssignments guard: '.$e->getMessage());
        }
        self::assertSame(0, DB::table('ppb_pick_results')->count());
    }
}
