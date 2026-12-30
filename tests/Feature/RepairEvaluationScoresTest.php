<?php

namespace Tests\Feature;

use App\Services\Ppb\Evaluation\EvaluationRatingLookup;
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

    public function test_null_scores_are_reported_separately_and_never_invented_even_with_an_old_event(): void
    {
        $this->prepareScores();
        $this->manuscript(81, 'pick', source: null);
        $this->manuscript(82, 'bonus', source: null);
        $this->manuscript(83, 'pick');
        DB::table('ppb_line_manuscript_states')->update(['score_typos' => null, 'score_tone' => null]);
        DB::table('ppb_line_manuscript_states')->where('assignment_id', 83)->update(['score_tone' => 10]);
        $before = DB::table('ppb_line_manuscript_states')->get()->toJson();
        $this->artisan(self::APPLY)->expectsOutput('自動評分缺值未寫入：短文=2 BONUS=1')
            ->expectsOutput('短文=0 BONUS=0')->assertSuccessful();
        self::assertSame($before, DB::table('ppb_line_manuscript_states')->get()->toJson());
        Http::assertNothingSent();
    }
}
