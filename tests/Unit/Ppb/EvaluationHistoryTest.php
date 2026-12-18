<?php
namespace Tests\Unit\Ppb;
use Tests\Support\LegacyReader;
use App\Services\Ppb\Evaluation\{EvaluationService,EvaluationSubjects,LegacyMonthSelector,EvaluationReport,LegacyScheduleCalculator,LegacyRatingCalculator};
use PHPUnit\Framework\TestCase;
final class EvaluationHistoryTest extends TestCase
{
    public function test_runtime_has_no_reader_or_socket(): void
    {
        foreach (['app','routes'] as $dir) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__,3).'/'.$dir)) as $file) {
                if ($file->getExtension() !== 'php') continue;
                self::assertDoesNotMatchRegularExpression('/LegacyReader|ppb-v2-legacy-reader[.]sock|pay[.]pay_/',file_get_contents($file),$file->getPathname());
            }
        }
    }
    public function test_wrong_analyst_or_month_response_is_not_accepted_as_a_source_snapshot(): void
    {
        $reader=new class extends LegacyReader{
            public function query(array $query):array{return ['transaction_isolation'=>'REPEATABLE-READ','snapshot'=>['format'=>'ppb-evaluation-source-v1','analyst_id'=>99,'month'=>'2026-05','profile'=>['id'=>99],'transactional_tables_verified'=>7,'source_sha256'=>str_repeat('a',64)]];}
        };
        $this->expectException(\RuntimeException::class);$this->expectExceptionMessage('LEGACY_SNAPSHOT_SCOPE_NOT_PROVEN');$reader->snapshot(2,'2026-05');
    }

    public function test_incomplete_video_month_coverage_cannot_be_interpreted_as_zero(): void
    {
        foreach([[],['2026-04'=>0],['2026-04'=>0,'2026-05'=>null],['2026-04'=>0,'2026-05'=>-1],['2026-04'=>0,'2026-05'=>'0']] as $counts){
            $reader=new class($counts) extends LegacyReader{
                public function __construct(private array $counts){}
                public function query(array $query):array{return ['transaction_isolation'=>'REPEATABLE-READ','snapshot'=>[
                    'format'=>'ppb-evaluation-source-v1','analyst_id'=>2,'month'=>'2026-05','previous_month'=>'2026-04',
                    'profile'=>['id'=>2],'transactional_tables_verified'=>7,'source_sha256'=>str_repeat('a',64),
                    'picks'=>[],'pick_columns'=>[],'schedules'=>[],'attendance'=>[],'evaluations'=>[],'ratings'=>[],'recent'=>[],
                    'video_counts'=>$this->counts]];}
            };
            try{$reader->snapshot(2,'2026-05');self::fail('Incomplete or invalid coverage must not become normal zero pay.');}
            catch(\RuntimeException $e){self::assertSame('LEGACY_SNAPSHOT_COVERAGE_NOT_PROVEN',$e->getMessage());}
        }
    }

}
