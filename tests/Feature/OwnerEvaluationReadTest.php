<?php
namespace Tests\Feature;
use App\Models\PpbGame;
use App\Services\Ppb\ScheduleManager;
use App\Services\Ppb\Evaluation\{EvaluationService,LegacyScheduleCalculator};
use Illuminate\Support\Facades\{DB,Schema,Http};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;
class OwnerEvaluationReadTest extends TestCase
{
    use LineBusinessFixture;
    private function prepare():void
    {
        $reader=\Mockery::mock(\App\Services\Ppb\Evaluation\LegacyReader::class);$reader->shouldReceive('ratingHistory')->andReturn([]);$this->app->instance(\App\Services\Ppb\Evaluation\LegacyReader::class,$reader);
        $this->businessDatabase();DB::table('ppb_submissions')->where('id','!=',3)->delete();
        DB::table('ppb_games')->where('id',1)->update(['recommended_at'=>'2026-12-11 03:00:00']);
        DB::table('ppb_submissions')->where('id',3)->update(['status'=>'submitted','submitted_at'=>'2026-12-11 02:00:00']);
        Schema::create('ppb_evaluations',function($t){$t->id();$t->string('subject_type');$t->integer('subject_id');$t->string('month');$t->integer('next_rating_level')->nullable();$t->integer('revision')->default(1);});
        Schema::create('ppb_evaluation_ratings',function($t){$t->id();$t->string('source_type');$t->integer('source_id');$t->string('subject_type');$t->integer('subject_id');$t->string('month');$t->integer('result_state')->nullable();foreach(LegacyScheduleCalculator::RATING_FIELDS as $f)$t->integer($f)->default(0);});
        Schema::create('ppb_evaluation_videos',function($t){$t->id();$t->dateTime('scheduled_at');foreach([1,2,3] as $i)$t->string('guest_'.$i)->nullable();$t->boolean('cancelled')->default(false);});
        DB::table('ppb_evaluation_ratings')->insert(['source_type'=>'v2','source_id'=>3,'subject_type'=>'v2','subject_id'=>7,'month'=>'2026-12','result_state'=>1]);
    }
    private function records(int $id,string $type='v2'):array
    {
        return app(EvaluationService::class)->loadLocal(['type'=>$type,'id'=>$id,'native_id'=>$type==='v2'?$id:7],'2026-12')['current']['selected']['records'];
    }
    public function test_adm_3059_3095_reports_reassignment_immediately_without_monthly_or_rating_writes():void
    {
        $this->prepare();self::assertCount(1,$this->records(7));self::assertCount(0,$this->records(8));$ratings=DB::table('ppb_evaluation_ratings')->get()->toJson();
        $writes=[];DB::listen(function($q)use(&$writes){if(preg_match('/^\s*(insert|update|delete)/i',$q->sql)&&str_contains($q->sql,'ppb_evaluation'))$writes[]=$q->sql;});
        app(ScheduleManager::class)->update(PpbGame::find(1),['month_key'=>'2026-12','game_type'=>1],['short'=>[3=>8]]);
        self::assertCount(0,$this->records(7));self::assertCount(1,$this->records(8));self::assertSame($ratings,DB::table('ppb_evaluation_ratings')->get()->toJson());self::assertSame([],$writes);Http::assertNothingSent();
    }
    public static function removals():array{return [['clear'],['delete']];}
    #[DataProvider('removals')]
    public function test_cleared_or_deleted_native_manuscripts_disappear_from_reports_without_mutating_residual_ratings(string $operation):void
    {
        $this->prepare();self::assertCount(1,$this->records(7));$ratings=DB::table('ppb_evaluation_ratings')->get()->toJson();
        if($operation==='delete')app(ScheduleManager::class)->delete(PpbGame::find(1));else app(ScheduleManager::class)->update(PpbGame::find(1),['month_key'=>'2026-12','game_type'=>1],[]);
        self::assertCount(0,$this->records(7));self::assertSame($ratings,DB::table('ppb_evaluation_ratings')->get()->toJson());self::assertSame(0,DB::table('ppb_evaluations')->count());Http::assertNothingSent();
    }
    public function test_clearing_an_imported_pick_does_not_resurrect_its_preserved_archive_in_the_report():void
    {
        $this->prepare();Schema::table('ppb_legacy_pick_contents',fn($t)=>$t->string('source_sha256')->nullable());
        DB::table('ppb_legacy_pick_contents')->insert(['source_pick_id'=>30,'game_id'=>1,'kind'=>'pick','legacy_analyst_id'=>40,'legacy_is_substitute'=>0,'legacy_is_win'=>1,'short_analysis'=>'原始封存稿','recommend_pick'=>'推薦','source_sha256'=>str_repeat('a',64)]);
        DB::table('ppb_submissions')->where('id',3)->update(['status'=>'legacy_imported','legacy_source_pick_id'=>30]);
        Schema::create('ppb_legacy_analyst_links',function($t){$t->integer('legacy_analyst_id');$t->integer('analyst_id');});DB::table('ppb_legacy_analyst_links')->insert(['legacy_analyst_id'=>40,'analyst_id'=>7]);
        self::assertCount(1,$this->records(40,'legacy'));$archive=DB::table('ppb_legacy_pick_contents')->get()->toJson();
        app(ScheduleManager::class)->update(PpbGame::find(1),['month_key'=>'2026-12','game_type'=>1],[]);
        self::assertCount(0,$this->records(40,'legacy'));self::assertSame($archive,DB::table('ppb_legacy_pick_contents')->get()->toJson());Http::assertNothingSent();
    }
    public function test_full_form_reassigns_imported_content_then_clear_removes_it_from_both_authors_without_rating_writes():void
    {
        $this->prepare();Schema::table('ppb_legacy_pick_contents',fn($t)=>$t->string('source_sha256')->nullable());
        DB::table('ppb_legacy_pick_contents')->insert(['source_pick_id'=>30,'game_id'=>1,'kind'=>'pick','legacy_analyst_id'=>40,'legacy_is_substitute'=>0,'legacy_is_win'=>1,'short_analysis'=>' 原始稿 ','recommend_pick'=>' 推薦 ','source_sha256'=>str_repeat('a',64)]);
        DB::table('ppb_submissions')->where('id',3)->update(['status'=>'legacy_imported','legacy_source_pick_id'=>30]);
        Schema::create('ppb_legacy_analyst_links',function($t){$t->integer('legacy_analyst_id');$t->integer('analyst_id');});DB::table('ppb_legacy_analyst_links')->insert(['legacy_analyst_id'=>40,'analyst_id'=>7]);
        $archive=DB::table('ppb_legacy_pick_contents')->get()->toJson();$ratings=DB::table('ppb_evaluation_ratings')->get()->toJson();
        app(ScheduleManager::class)->update(PpbGame::find(1),['month_key'=>'2026-12','game_type'=>1],['short'=>[3=>8],'_content'=>['3'=>['recommend'=>' 推薦 ','analysis'=>' 原始稿 ']]]);
        self::assertCount(0,$this->records(40,'legacy'));self::assertCount(1,$this->records(8));
        self::assertSame(' 原始稿 ',DB::table('ppb_submissions')->where('id',3)->value('analysis_text'));
        app(ScheduleManager::class)->update(PpbGame::find(1),['month_key'=>'2026-12','game_type'=>1],[]);
        self::assertCount(0,$this->records(40,'legacy'));self::assertCount(0,$this->records(8));
        self::assertSame($archive,DB::table('ppb_legacy_pick_contents')->get()->toJson());self::assertSame($ratings,DB::table('ppb_evaluation_ratings')->get()->toJson());Http::assertNothingSent();
    }
    public function test_removed_archive_receipts_ignore_malformed_json_and_never_remove_a_native_id_collision():void
    {
        $this->prepare();DB::table('ppb_schedule_events')->insert([
            ['game_id'=>1,'event'=>'manuscript.legacy_removed','detail_json'=>'not JSON'],
            ['game_id'=>1,'event'=>'manuscript.legacy_removed','detail_json'=>'{"source_pick_ids":[30]}'],
        ]);
        $rows=[['_source_type'=>'legacy','_source_id'=>30],['_source_type'=>'legacy','_source_id'=>31],['_source_type'=>'v2','_source_id'=>30]];
        self::assertSame([$rows[1],$rows[2]],\App\Services\Ppb\Evaluation\RemovedManuscripts::filter($rows));
    }
}
