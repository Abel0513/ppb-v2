<?php
namespace Tests\Feature;

use App\Models\PpbGame;
use App\Services\Ppb\{ScheduleManager,ScheduleVersion};
use App\Services\Ppb\Line\{LineManuscriptEffects,LineOperations};
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\{DB,Http,Schema,Cache};
use Tests\Support\{LineBusinessFixture,DisposableMysql57};
use Tests\TestCase;

/** Real strict MySQL 5.7, session TEMPORARY tables in existing disposable system schema only. */
class LongPostMysql57Test extends TestCase
{
    use LineBusinessFixture;
    public function test_large_encrypted_snapshot_and_lottery_correction_on_mysql57_text_events(): void
    {
        $this->businessDatabase();$original=implode("\r\n\r\n",array_fill(0,40,str_repeat('長文段落',350)));
        $this->sendManuscript(1,true,['text'=>$original])->assertOk();
        $tables=['ppb_analysts','ppb_games','ppb_assignments','ppb_submissions','ppb_line_manuscript_states','ppb_schedule_events','ppb_manuscript_versions'];$data=[];
        foreach($tables as$table)$data[$table]=DB::table($table)->get()->map(fn($row)=>(array)$row)->all();
        $server=new DisposableMysql57;
        try{
            $pdo=$server->pdo();config(['database.connections.mysql'=>['driver'=>'mysql','database'=>'mysql','username'=>'root','password'=>'','unix_socket'=>$server->socket(),'charset'=>'utf8mb4','collation'=>'utf8mb4_unicode_ci','prefix'=>'','strict'=>true]]);
            DB::purge('mysql');DB::setDefaultConnection('mysql');DB::connection()->setPdo($pdo);
            foreach([
                'ppb_analysts (id BIGINT PRIMARY KEY,user_type INT,name VARCHAR(100),display_name VARCHAR(100),status VARCHAR(16),line_id VARCHAR(255),line_name VARCHAR(255),account_id BIGINT NULL,author_id BIGINT NULL)',
                'ppb_games (id BIGINT PRIMARY KEY,home_team VARCHAR(100),away_team VARCHAR(100),matchup_text VARCHAR(255),status VARCHAR(16),recommended_at DATETIME,starts_at DATETIME NULL,wp_locked_at DATETIME NULL,month_key VARCHAR(7),game_type INT,game_number INT,market_type INT,active_number INT,play_type INT,play_value VARCHAR(100),notes TEXT,created_at DATETIME NULL,updated_at DATETIME NULL)',
                'ppb_assignments (id BIGINT PRIMARY KEY,game_id BIGINT,current_analyst_id BIGINT,original_analyst_id BIGINT,kind VARCHAR(16),status VARCHAR(16),slot_no INT,created_at DATETIME NULL,updated_at DATETIME NULL)',
                'ppb_submissions (id BIGINT AUTO_INCREMENT PRIMARY KEY,assignment_id BIGINT,game_id BIGINT,submitted_analyst_id BIGINT,kind VARCHAR(16),status VARCHAR(24),analysis_text LONGTEXT,recommend_pick TEXT,legacy_source_pick_id BIGINT NULL,content_body LONGTEXT,submitted_at DATETIME NULL,last_edited_by_account_id BIGINT NULL,review_note TEXT,reviewed_by_account_id BIGINT NULL,reviewed_at DATETIME NULL,created_at DATETIME NULL,updated_at DATETIME NULL)',
                "ppb_line_manuscript_states (assignment_id BIGINT PRIMARY KEY,open_substitute TINYINT DEFAULT 0,legacy_source_pick_id BIGINT NULL,source_analyst_id BIGINT NULL,content_sha256 CHAR(64),score_defaults_sha256 CHAR(64) NULL,score_typos SMALLINT NULL,score_tone SMALLINT NULL,wp_status VARCHAR(16) DEFAULT 'pending',wp_site VARCHAR(120),wp_post_id BIGINT UNSIGNED NULL,wp_request_id CHAR(36),created_at DATETIME NULL,updated_at DATETIME NULL)",
                'ppb_schedule_events (id BIGINT AUTO_INCREMENT PRIMARY KEY,game_id BIGINT,actor_id BIGINT NULL,event VARCHAR(40),detail_json TEXT,created_at DATETIME,updated_at DATETIME NULL)',
                'ppb_publications (id BIGINT AUTO_INCREMENT PRIMARY KEY,game_id BIGINT,wp_site VARCHAR(120),wp_post_id VARCHAR(60),status VARCHAR(24),verified_at DATETIME NULL,created_at DATETIME NULL,updated_at DATETIME NULL)',
                'ppb_schedule_scopes (month_key VARCHAR(7),game_type INT,UNIQUE(month_key,game_type))',
                'ppb_substitutions (id BIGINT PRIMARY KEY,assignment_id BIGINT)',
                'ppb_legacy_pick_contents (source_pick_id BIGINT PRIMARY KEY,legacy_recommended_time DATETIME,recommend_pick TEXT,game_id BIGINT,kind VARCHAR(16),legacy_analyst_id BIGINT,legacy_is_win TINYINT,legacy_is_substitute TINYINT)',
            ]as$table)DB::statement('CREATE TEMPORARY TABLE '.$table.' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
            \Tests\Support\ManuscriptSchema::temporary();
            // MySQL information_schema intentionally omits temporary tables; only discovery is adapted.
            Schema::partialMock()->shouldReceive('hasTable')->andReturnUsing(fn($table)=>in_array($table,['ppb_line_manuscript_states','ppb_manuscript_drafts','ppb_expert_publications'],true));
            foreach($data as$table=>$rows)if($rows)DB::table($table)->insert($rows);
            config(['ppb_line.mode'=>'production','ppb_line.provider_id'=>'200','ppb_line.channel_id'=>'201','ppb_line.production_analyst_ids'=>[7],
                'ppb_line.wp_publish_enabled'=>true,'ppb_line.wp_site'=>'https://csdatw.com','ppb_line.wp_user'=>'synthetic','ppb_line.wp_app_password'=>'synthetic']);
            $payloads=[];Http::swap((new Factory)->preventStrayRequests()->fake(function($r)use(&$payloads){
                if($r->method()==='POST'){$payloads[]=$r->data();return Http::response(['post_id'=>123]);}
                return Http::response(['id'=>123,'status'=>'publish','author'=>17,'content'=>['raw'=>end($payloads)['replacements']['{{content}}']]]);
            }));
            $effects=app(LineManuscriptEffects::class);$effects->run(1,'long');
            self::assertSame('published',DB::table('ppb_line_manuscript_states')->value('wp_status'));
            $chunks=DB::table('ppb_schedule_events')->where('event','like','line.render.%')->get();self::assertGreaterThan(1,$chunks->count());
            foreach($chunks as$chunk){self::assertLessThanOrEqual(40,strlen($chunk->event));self::assertLessThan(65535,strlen($chunk->detail_json));self::assertStringNotContainsString('長文段落',$chunk->detail_json);}
            Cache::flush();DB::table('ppb_line_manuscript_states')->update(['wp_status'=>'pending']);$effects->run(1,'long');
            self::assertSame($payloads[0]['replacements']['{{content}}'],$payloads[1]['replacements']['{{content}}']);self::assertSame(123,$payloads[1]['target_post_id']);
            $game=PpbGame::findOrFail(1);self::assertTrue(app(LineOperations::class)->canFillLotteryNumber($game));
            $game=app(ScheduleManager::class)->update($game,['lottery_no'=>'54321'],[],ScheduleVersion::game($game),true);
            app(LineOperations::class)->republishAfterNumberChange($game);
            self::assertCount(3,$payloads);self::assertSame(123,$payloads[2]['target_post_id']);self::assertStringContainsString('運彩編號54321',$payloads[2]['replacements']['{{content}}']);
            self::assertSame(str_replace("\r\n","\n",$original),DB::table('ppb_submissions')->where('assignment_id',1)->value('analysis_text'));
            Http::assertSentCount(6);self::assertSame(0,(int)$pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='mysql' AND TABLE_NAME LIKE 'ppb_%'")->fetchColumn());
            // New primitives exercise real MySQL upsert, version sequencing and both unique indexes.
            $portal=app(\App\Services\Ppb\Line\AnalystPortal::class);
            $drafts=app(\App\Services\Ppb\Line\ManuscriptDrafts::class);
            $draft=['pick_id'=>3,'revision_token'=>$portal->version(\App\Models\PpbAssignment::find(3),DB::table('ppb_submissions')->where('assignment_id',3)->first(),PpbGame::find(1)),'draft_seq'=>2,'recommend_pick'=>'測試','short_analysis'=>'MySQL draft'];
            self::assertTrue($drafts->save(7,$draft));$draft['draft_seq']=1;$draft['short_analysis']='old';self::assertFalse($drafts->save(7,$draft));
            self::assertSame('MySQL draft',DB::table('ppb_manuscript_drafts')->sole()->body);
            $archive=app(\App\Services\Ppb\Line\ManuscriptArchive::class);$version=$archive->latest('assignment',1);self::assertSame(2,$version->version_no);self::assertSame($original,$version->raw_text);
            $service=app(\App\Services\Ppb\Line\StandalonePosts::class);$request=(string)\Illuminate\Support\Str::uuid();$data=['category'=>376,'request_id'=>$request];$post=$service->submit(7,$data,'獨立原文','獨立原文');self::assertSame($post->id,$service->submit(7,$data,'獨立原文','獨立原文')->id);
            self::assertSame(1,DB::table('ppb_standalone_posts')->count());
            $expert=['assignment_id'=>3,'wp_site'=>'https://csdatw.com','wp_expert_id'=>777,'status'=>'uncertain','payload_sha256'=>str_repeat('a',64),'created_at'=>now(),'updated_at'=>now()];DB::table('ppb_expert_publications')->insert($expert);
            self::assertTrue(PpbGame::find(1)->hasUnresolvedWp());
            try{$expert['assignment_id']=2;DB::table('ppb_expert_publications')->insert($expert);self::fail('Expert site/ID uniqueness missing');}catch(\Illuminate\Database\QueryException $e){self::assertSame('23000',$e->errorInfo[0]);}
            Http::assertSentCount(6);
            fwrite(STDOUT,"\nLONG_POST_MYSQL57 TEMPORARY/TEXT(65535)/event(40)/encrypted_chunks/idempotence/number_correction PASS\n");
        }finally{DB::disconnect('mysql');DB::purge('mysql');$server->destroy();self::assertFalse(is_dir($server->directory));}
    }
}
