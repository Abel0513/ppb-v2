<?php
namespace Tests\Feature;

use Illuminate\Support\Facades\{DB,Schema,Storage};
use Tests\Support\LineAdminFixture;
use Tests\TestCase;

class LaborMonthMigrationTest extends TestCase
{
    use LineAdminFixture;
    private function legacyRows(): void
    {
        $this->database();Storage::fake('labor_private');
        (require database_path('migrations/2026_12_25_000033_create_ppb_labor_reports.php'))->up();
        Storage::disk('labor_private')->put('signed.pdf','retained signed bytes');Storage::disk('labor_private')->put('signature.png','retained signature bytes');
        foreach([['analyst_id'=>7,'created_at'=>'2026-11-25 09:28:43','signed_at'=>'2026-12-25 10:00:00'],['analyst_id'=>8,'created_at'=>'2026-11-30 16:00:00','signed_at'=>null]] as $row) {
            DB::table('ppb_labor_reports')->insert($row+['created_by_account_id'=>71,'blank_path'=>'blank.pdf','template_sha256'=>str_repeat('a',64),
                'signed_path'=>'signed.pdf','signature_path'=>'signature.png','signed_sha256'=>str_repeat('b',64),'signature_sha256'=>str_repeat('c',64),'revision'=>3]);
        }
    }
    public function test_migration_preserves_all_existing_data_and_files_and_is_repeatable(): void
    {
        $this->legacyRows();$before=DB::table('ppb_labor_reports')->orderBy('id')->get()->all();
        $migration=require database_path('migrations/2026_12_27_000037_add_labor_report_salary_month.php');$migration->up();$migration->up();
        foreach(DB::table('ppb_labor_reports')->orderBy('id')->get() as $i=>$after) {
            self::assertSame($i===0?'2026-11':'2026-12',$after->salary_month);self::assertNull($after->settlement_json);
            $actual=(array)$after;unset($actual['salary_month'],$actual['settlement_json']);self::assertSame((array)$before[$i],$actual);
        }
        self::assertSame('retained signed bytes',Storage::disk('labor_private')->get('signed.pdf'));self::assertSame('retained signature bytes',Storage::disk('labor_private')->get('signature.png'));
        self::assertTrue(Schema::hasIndex('ppb_labor_reports','ppb_labor_analyst_month_unique'));
        try{$migration->down();self::fail('nonempty rollback must refuse');}catch(\RuntimeException $e){self::assertSame('LABOR_MONTH_ROLLBACK_REQUIRES_PRIVATE_BACKUP',$e->getMessage());}
    }
    public function test_preexisting_same_month_duplicates_fail_before_ddl_without_deleting_anything(): void
    {
        $this->legacyRows();$duplicate=(array)DB::table('ppb_labor_reports')->first();unset($duplicate['id']);DB::table('ppb_labor_reports')->insert($duplicate);
        $before=DB::table('ppb_labor_reports')->orderBy('id')->get()->all();
        try{(require database_path('migrations/2026_12_27_000037_add_labor_report_salary_month.php'))->up();self::fail('must not guess or clean duplicates');}
        catch(\RuntimeException $e){self::assertSame('LABOR_MONTH_DUPLICATE_REQUIRES_REVIEW',$e->getMessage());}
        self::assertFalse(Schema::hasColumn('ppb_labor_reports','salary_month'));self::assertEquals($before,DB::table('ppb_labor_reports')->orderBy('id')->get()->all());
    }
    public function test_database_guards_the_same_month_but_allows_the_next_month(): void
    {
        $this->legacyRows();(require database_path('migrations/2026_12_27_000037_add_labor_report_salary_month.php'))->up();
        $duplicate=(array)DB::table('ppb_labor_reports')->first();unset($duplicate['id']);
        try{DB::table('ppb_labor_reports')->insert($duplicate);self::fail('unique month must reject duplicate');}catch(\Illuminate\Database\UniqueConstraintViolationException){}
        $duplicate['salary_month']='2026-12';DB::table('ppb_labor_reports')->insert($duplicate);self::assertSame(3,DB::table('ppb_labor_reports')->count());
    }
    public function test_empty_table_can_roll_back_the_new_metadata(): void
    {
        $this->database();(require database_path('migrations/2026_12_25_000033_create_ppb_labor_reports.php'))->up();
        $migration=require database_path('migrations/2026_12_27_000037_add_labor_report_salary_month.php');$migration->up();$migration->down();
        self::assertFalse(Schema::hasColumn('ppb_labor_reports','salary_month'));self::assertTrue(Schema::hasTable('ppb_labor_reports'));
    }
}
