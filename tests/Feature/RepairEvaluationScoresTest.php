<?php

namespace Tests\Feature;

use App\Services\Ppb\Evaluation\EvaluationRatingLookup;
use App\Services\Ppb\Evaluation\LegacyEvaluationPage;
use App\Services\Ppb\Evaluation\LegacyMonthSelector;
use App\Services\Ppb\Evaluation\LegacyScheduleCalculator;
use App\Services\Ppb\Evaluation\LocalEvaluationData;
use App\Services\Ppb\Line\LineAudit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

class RepairEvaluationScoresTest extends TestCase
{
    use LineBusinessFixture;

    private const APPLY = 'ppb:repair-evaluation-scores --apply --since="2026-12-22 00:00:00"';

    private function prepareScores(): void
    {
        $this->businessDatabase();
        DB::table('ppb_games')->update(['recommended_at' => '2026-12-25 08:00:00']);
        $fields = implode(' INTEGER DEFAULT 0, ', LegacyScheduleCalculator::RATING_FIELDS);
        DB::statement("CREATE TABLE ppb_evaluation_ratings (source_id INTEGER, source_type TEXT, subject_id INTEGER, subject_type TEXT, actor_id INTEGER, revision INTEGER DEFAULT 1, result_state INTEGER, $fields INTEGER DEFAULT 0)");
    }

    private function manuscript(int $id, string $kind, string $time = '2026-12-25 03:00:00', ?string $source = 'ai'): void
    {
        $hash = hash('sha256', '分析內容'.$id);
        DB::table('ppb_assignments')->insert(['id' => $id, 'game_id' => 1, 'original_analyst_id' => 7, 'current_analyst_id' => 7, 'kind' => $kind, 'status' => 'active', 'slot_no' => 1]);
        DB::table('ppb_submissions')->insert(['id' => $id, 'game_id' => 1, 'assignment_id' => $id, 'submitted_analyst_id' => 7, 'kind' => $kind,
            'analysis_text' => '分析內容'.$id, 'status' => 'submitted', 'submitted_at' => $time]);
        DB::table('ppb_line_manuscript_states')->insert(['assignment_id' => $id, 'content_sha256' => $hash, 'score_typos' => 20, 'score_tone' => 10]);
        if ($source !== null) {
            LineAudit::event(1, 'line.gpt_score', ['assignment_id' => $id, 'hash' => $hash, 'source' => $source]);
        }
    }

    public function test_preview_then_apply_corrects_only_proven_automatic_tens_once(): void
    {
        $this->prepareScores();
        $this->manuscript(73, 'pick');
        $this->manuscript(83, 'bonus');
        $this->manuscript(62, 'pick', '2026-12-21 15:59:59');
        $this->manuscript(74, 'long');
        $this->manuscript(75, 'pick');
        $this->manuscript(76, 'bonus');
        $this->manuscript(77, 'pick');
        $this->manuscript(78, 'pick');
        DB::table('ppb_submissions')->where('id', 76)->update(['analysis_text' => '改過']);
        DB::table('ppb_submissions')->where('id', 77)->update(['status' => 'legacy_imported', 'legacy_source_pick_id' => 9001]);
        DB::table('ppb_schedule_events')->where('detail_json', 'like', '%"assignment_id":78,%')->delete();
        DB::table('ppb_evaluation_ratings')->insert(['source_id' => 75, 'source_type' => 'v2', 'subject_type' => 'v2', 'subject_id' => 7, 'score_delivery_time' => 30]);

        $records = fn () => app(LocalEvaluationData::class)->records()->keyBy('_source_id');
        $calc = new LegacyScheduleCalculator;
        self::assertSame(10.0, $calc->monthlyRecordTotal($records()[73]) / 3);
        $this->artisan('ppb:repair-evaluation-scores')->expectsOutputToContain('原分數=10 新分數=70')->assertSuccessful();
        $this->artisan('ppb:repair-evaluation-scores --apply')->assertExitCode(2);
        $this->artisan(self::APPLY.' --dry-run')->assertExitCode(2);
        $this->artisan('ppb:repair-evaluation-scores --since="2026-02-30 00:00:00"')->assertExitCode(2);
        $this->artisan(str_replace('--apply', '--dry-run', self::APPLY))->expectsOutput('短文=1 BONUS=1')->assertSuccessful();
        self::assertSame(0, DB::table('ppb_line_manuscript_states')->whereNotNull('score_defaults_sha256')->count());
        $this->artisan(self::APPLY)->expectsOutput('短文=1 BONUS=1')->assertSuccessful();
        $this->artisan(self::APPLY)->expectsOutput('短文=0 BONUS=0')->assertSuccessful();
        self::assertSame([73, 83], DB::table('ppb_line_manuscript_states')->whereNotNull('score_defaults_sha256')->orderBy('assignment_id')->pluck('assignment_id')->all());
        $rows = $records();
        $picks = [];
        foreach ([73 => 1, 83 => 2] as $id => $win) {
            $pick = $rows[$id];
            $pick['is_win'] = $win;
            self::assertSame(70.0, $calc->monthlyRecordTotal($pick) / 3);
            $picks[] = $pick;
        }
        $selected = (new LegacyMonthSelector)->select($picks, 'v2:7', '2026-12', []);
        self::assertCount(2, $selected['rated']);
        $result = $calc->monthly($selected['rated'], 0, 1, 1);
        self::assertEquals([70, 65, 90, 65], [$result['score_delivery_time'], $result['score_compliance'], $result['score_professionalism'], $result['total_score']]);
        $lookup = app(EvaluationRatingLookup::class);
        self::assertSame(30, $lookup->find(['type' => 'v2', 'id' => 7], '2026-12', 'v2:75')['score_delivery_time']);
        self::assertSame(60, $lookup->find(['type' => 'v2', 'id' => 7], '2026-12', 'v2:73')['score_delivery_time']);
        Http::assertNothingSent();
    }

    public function test_replaced_import_keeps_archive_and_skips_manual_legacy_edits(): void
    {
        $this->prepareScores();
        foreach ([81, 82] as $id) {
            $this->manuscript($id, 'bonus');
            DB::table('ppb_submissions')->where('id', $id)->update(['legacy_source_pick_id' => $id + 100]);
            DB::table('ppb_line_manuscript_states')->where('assignment_id', $id)->update(['legacy_source_pick_id' => $id + 100]);
            DB::table('ppb_evaluation_ratings')->insert(['source_type' => 'legacy', 'source_id' => $id + 100, 'revision' => $id === 81 ? 1 : 2]);
        }
        $archive = DB::table('ppb_evaluation_ratings')->get()->toJson();
        $this->artisan(self::APPLY)->expectsOutput('短文=0 BONUS=1')->assertSuccessful();
        self::assertSame([81], DB::table('ppb_line_manuscript_states')->whereNotNull('score_defaults_sha256')->pluck('assignment_id')->all());
        self::assertSame($archive, DB::table('ppb_evaluation_ratings')->get()->toJson());
    }

    public function test_audit_can_run_before_migration_but_writes_cannot(): void
    {
        $this->prepareScores();
        $this->manuscript(83, 'bonus');
        $migration = require database_path('migrations/2026_12_30_000046_add_score_profile_to_manuscript_states.php');
        $migration->down();
        $this->artisan('ppb:repair-evaluation-scores')->expectsOutput('短文=0 BONUS=1')->assertSuccessful();
        $this->artisan(self::APPLY)->assertFailed();
        $migration->up();
        $this->artisan(self::APPLY)->expectsOutput('短文=0 BONUS=1')->assertSuccessful();
    }

    public static function automaticScores(): iterable
    {
        foreach ([0, 10, 20] as $typo) {
            foreach ([0, 5, 10] as $tone) {
                yield "ai $typo/$tone" => [$typo, $tone, 'ai'];
            }
        }
        yield 'fallback' => [20, 10, 'fallback'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('automaticScores')]
    public function test_all_automatic_scores_keep_actual_values(int $typo, int $tone, string $source): void
    {
        $this->prepareScores();
        $this->manuscript(81, 'pick', source: $source);
        $this->manuscript(82, 'bonus', source: $source);
        DB::table('ppb_line_manuscript_states')->update(['score_typos' => $typo, 'score_tone' => $tone]);
        $old = $typo + $tone === 0 ? '-' : round(($typo + $tone) / 3);
        $new = round((180 + $typo + $tone) / 3);
        $this->artisan('ppb:repair-evaluation-scores')->expectsOutputToContain("原分數=$old 新分數=$new")->assertSuccessful();
        $this->artisan(self::APPLY)->expectsOutput('短文=1 BONUS=1')->assertSuccessful();
        $this->artisan(self::APPLY)->expectsOutput('短文=0 BONUS=0')->assertSuccessful();
        $records = app(LocalEvaluationData::class)->records();
        self::assertCount(2, $records);
        foreach ($records as $record) {
            self::assertSame($typo, $record['score_typos']);
            self::assertSame($tone, $record['score_language_appropriateness']);
            self::assertSame($new, round((new LegacyScheduleCalculator)->monthlyRecordTotal($record) / 3));
        }
        Http::assertNothingSent();
    }

    public function test_missing_scores_default_without_faking_a_gpt_result_and_are_repeatable(): void
    {
        $this->prepareScores();
        foreach ([81 => 'pick', 82 => 'bonus', 83 => 'long', 84 => 'pick', 85 => 'long', 86 => 'bonus',
            87 => 'pick', 88 => 'pick', 89 => 'long', 90 => 'bonus', 91 => 'long'] as $id => $kind) {
            $this->manuscript($id, $kind, $id === 85 ? '2026-12-21 15:59:59' : '2026-12-21 16:00:00', null);
        }
        DB::table('ppb_submissions')->where('kind', '!=', 'long')->where('id', '!=', 88)->update(['recommend_pick' => '推主']);
        DB::table('ppb_line_manuscript_states')->update(['score_typos' => null, 'score_tone' => null]);
        DB::table('ppb_line_manuscript_states')->where('assignment_id', 84)->update(['score_tone' => 10]);
        DB::table('ppb_line_manuscript_states')->where('assignment_id', 86)->delete();
        DB::table('ppb_submissions')->where('id', 87)->update(['analysis_text' => '已修改']);
        DB::table('ppb_evaluation_ratings')->insert(['source_type' => 'v2', 'source_id' => 89, 'score_delivery_time' => 30]);
        DB::table('ppb_submissions')->whereIn('id', [90, 91])->update(['legacy_source_pick_id' => 990]);
        DB::table('ppb_line_manuscript_states')->where('assignment_id', 90)->update(['legacy_source_pick_id' => 990]);
        $this->artisan('ppb:repair-evaluation-scores')->expectsOutputToContain('原分數=- 新分數=70')
            ->expectsOutput('pick 長文已有分數或短稿僅單欄有分=1')->expectsOutput('long 早於缺分回補起點=1')
            ->expectsOutput('bonus 缺稿件狀態=1')->expectsOutput('pick 內容雜湊不符=1')
            ->expectsOutput('pick 未完整交稿=1')->expectsOutput('long 人工或既有評鑑=1')
            ->expectsOutput('long 匯入來源不符=1')->assertSuccessful();
        self::assertSame(0, DB::table('ppb_line_manuscript_states')->whereNotNull('score_defaults_sha256')->count());
        $this->artisan(self::APPLY)->expectsOutput('長文=1')->expectsOutput('短文=1 BONUS=2')->assertSuccessful();
        $this->artisan(self::APPLY)->expectsOutput('長文=0')->expectsOutput('短文=0 BONUS=0')->assertSuccessful();
        $records = app(LocalEvaluationData::class)->records()->keyBy('_source_id');
        foreach ([81, 82, 83, 90] as $id) {
            $this->assertDatabaseHas('ppb_line_manuscript_states', ['assignment_id' => $id, 'score_typos' => null,
                'score_tone' => null, 'score_defaults_sha256' => hash('sha256', '分析內容'.$id)]);
            self::assertSame(210.0, (new LegacyScheduleCalculator)->monthlyRecordTotal($records[$id]));
        }
        self::assertNull((new LegacyScheduleCalculator)->monthlyRecordTotal($records[85]));
        Http::assertNothingSent();
    }

    public function test_g65_three_missing_scores_appear_in_monthly_records_but_long_is_not_a_short_rating(): void
    {
        $this->prepareScores();
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-29', 'Asia/Taipei'));
        DB::table('ppb_games')->update(['game_number' => 65, 'recommended_at' => '2026-12-22 08:00:00']);
        foreach ([81 => 'pick', 82 => 'bonus', 83 => 'long'] as $id => $kind) {
            $this->manuscript($id, $kind, '2026-12-22 02:00:00', null);
        }
        DB::table('ppb_submissions')->where('kind', '!=', 'long')->update(['recommend_pick' => '推主']);
        DB::table('ppb_line_manuscript_states')->update(['score_typos' => null, 'score_tone' => null]);
        $selected = function () {
            $rows = app(LocalEvaluationData::class)->records()->map(fn ($p) => array_replace($p,
                ['is_win' => match ($p['_kind']) { 'pick' => 2, 'bonus' => 1, default => 0 }]))->all();

            return (new LegacyMonthSelector)->select($rows, 'v2:7', '2026-12', []);
        };
        $scores = fn () => array_column((new LegacyEvaluationPage)->records([
            'month' => '2026-12', 'current' => ['selected' => $selected()],
        ]), 'total_score');
        self::assertSame([null, null, null], $scores());
        $this->artisan(self::APPLY)->assertSuccessful();
        self::assertSame([210.0, 210.0, 210.0], $scores());
        self::assertCount(2, $selected()['rated']);
        self::assertCount(3, $selected()['cache_update']);
        Http::assertNothingSent();
    }

    public function test_new_long_and_short_submissions_have_defaults_before_scoring(): void
    {
        $this->businessDatabase();
        $this->sendManuscript(3)->assertOk();
        $this->sendManuscript(1, true)->assertOk();
        $records = app(LocalEvaluationData::class)->records()->keyBy('_assignment_id');
        foreach ([1, 3] as $id) {
            self::assertSame(210.0, (new LegacyScheduleCalculator)->monthlyRecordTotal($records[$id]));
        }
        DB::table('ppb_submissions')->where('assignment_id', 3)->update(['analysis_text' => '不同版本']);
        self::assertNull((new LegacyScheduleCalculator)->monthlyRecordTotal(
            app(LocalEvaluationData::class)->records()->firstWhere('_assignment_id', 3)));
        Http::assertNothingSent();
    }
}
