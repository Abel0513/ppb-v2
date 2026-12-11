<?php
namespace Tests\Feature;
use Illuminate\Support\Facades\{DB,Schema};
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;
class AuthorPickerLinksMigrationTest extends TestCase
{
    use LineBusinessFixture;
    public function test_p9_insert_only_idempotent_preserves_existing_and_down_only_owns_three_links():void
    {
        $this->businessDatabase();Schema::create('ppb_legacy_analyst_links',function($t){$t->unsignedBigInteger('legacy_analyst_id')->primary();$t->unsignedBigInteger('analyst_id')->unique();$t->string('source');$t->timestamps();});
        foreach([3,5,35,49] as $id)DB::table('ppb_analysts')->insert(['id'=>$id,'name'=>'Synthetic '.$id,'status'=>'active']);
        DB::table('ppb_legacy_analyst_links')->insert(['legacy_analyst_id'=>49,'analyst_id'=>49,'source'=>'existing']);
        $before=DB::table('ppb_analysts')->get()->toJson();$migration=require database_path('migrations/2026_12_13_000025_link_standalone_author_picker_analysts.php');
        $migration->up();$migration->up();self::assertSame([3=>3,5=>5,35=>35,49=>49],DB::table('ppb_legacy_analyst_links')->orderBy('legacy_analyst_id')->pluck('analyst_id','legacy_analyst_id')->all());
        self::assertSame($before,DB::table('ppb_analysts')->get()->toJson());$migration->down();self::assertSame(49,DB::table('ppb_legacy_analyst_links')->sole()->analyst_id);
        DB::table('ppb_legacy_analyst_links')->insert(['legacy_analyst_id'=>3,'analyst_id'=>7,'source'=>'preexisting']);$migration->up();self::assertSame(7,DB::table('ppb_legacy_analyst_links')->where('legacy_analyst_id',3)->value('analyst_id'));
        $migration->down();self::assertSame(2,DB::table('ppb_legacy_analyst_links')->count());
    }
}
