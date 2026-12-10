<?php
namespace Tests\Support;

use App\Services\Ppb\Line\LinePolicy;
use Illuminate\Support\Facades\{DB,Http};
use Illuminate\Http\Client\Factory;

/** In-memory SQLite only: real binding/session lookups, no mock authority or persistent DB. */
trait LineSqliteFixture
{
    private function lineDatabase(): void
    {
        config(['app.url'=>'https://v2.csdatw.xyz','app.key'=>'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
            'database.connections.line_memory'=>['driver'=>'sqlite','database'=>':memory:','prefix'=>'','foreign_key_constraints'=>true],
            'database.default'=>'line_memory','cache.default'=>'array','session.driver'=>'array',
            'ppb_line'=>['enabled'=>true,'mode'=>'test','provider_id'=>'100','channel_id'=>'101','channel_secret'=>'synthetic',
                'production_provider_id'=>'200','production_channel_id'=>'201','test_analyst_ids'=>[7,8],
                'liff_ids'=>array_fill_keys(['analyst','schedule','upload','longtext','stats'],'synthetic-liff')]]);
        DB::purge('line_memory');DB::setDefaultConnection('line_memory');
        self::assertSame(':memory:',DB::connection()->getDatabaseName());
        foreach([
            'ppb_analysts (id INTEGER PRIMARY KEY,name TEXT,display_name TEXT,status TEXT,line_id TEXT,line_name TEXT,account_id INTEGER NULL)',
            'ppb_line_bindings (id INTEGER PRIMARY KEY,provider_id TEXT,channel_id TEXT,user_hash TEXT,analyst_id INTEGER)',
            'ppb_assignments (id INTEGER PRIMARY KEY,game_id INTEGER,current_analyst_id INTEGER,original_analyst_id INTEGER,kind TEXT,status TEXT,slot_no INTEGER)',
            'ppb_submissions (id INTEGER PRIMARY KEY,assignment_id INTEGER,game_id INTEGER,submitted_analyst_id INTEGER,kind TEXT,status TEXT,analysis_text TEXT,recommend_pick TEXT,legacy_source_pick_id INTEGER NULL)',
            'ppb_schedule_events (id INTEGER PRIMARY KEY,game_id INTEGER,actor_id INTEGER NULL,event TEXT,detail_json TEXT)',
        ] as $table)DB::statement('CREATE TABLE '.$table);
        (require database_path('migrations/2026_12_11_000023_create_ppb_manuscript_features.php'))->up();
        foreach([7,8] as $id){
            DB::table('ppb_analysts')->insert(['id'=>$id,'name'=>'Synthetic '.$id,'status'=>'active','line_id'=>'FORMAL_UNCHANGED_'.$id,'line_name'=>'Formal '.$id]);
            DB::table('ppb_line_bindings')->insert(['id'=>$id,'analyst_id'=>$id,'provider_id'=>'100','channel_id'=>'101','user_hash'=>$this->lineHash($id)]);
        }
        foreach([[1,7,'long'],[2,8,'long'],[3,7,'pick']] as [$id,$actor,$kind]){
            DB::table('ppb_assignments')->insert(['id'=>$id,'game_id'=>1,'current_analyst_id'=>$actor,'original_analyst_id'=>$actor,'kind'=>$kind,'status'=>'active','slot_no'=>$id]);
            DB::table('ppb_submissions')->insert(['id'=>$id,'game_id'=>1,'assignment_id'=>$id,'submitted_analyst_id'=>$actor,'kind'=>$kind,'status'=>'draft','analysis_text'=>'PRIVATE_'.$actor,'recommend_pick'=>'original']);
        }
        DB::table('ppb_schedule_events')->insert(['id'=>1,'game_id'=>1,'event'=>'historical','detail_json'=>'not JSON']);
        Http::swap((new Factory)->preventStrayRequests());
    }
    private function lineHash(int $id): string {return app(LinePolicy::class)->userHash('U'.str_repeat($id===7?'a':'b',32));}
    private function lineIdentity(int $id=7): array
    {
        return ['analyst_id'=>$id,'user_hash'=>$this->lineHash($id),'context'=>app(LinePolicy::class)->context(),'expires'=>time()+3600];
    }
    private function businessSnapshot(): array
    {
        return [DB::table('ppb_submissions')->orderBy('id')->get()->toJson(),DB::table('ppb_schedule_events')->orderBy('id')->get()->toJson()];
    }
}
