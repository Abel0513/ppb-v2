<?php
namespace Tests\Feature;

use App\Services\Ppb\Evaluation\EvaluationService;
use App\Services\Ppb\Line\AnalystPortal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\DisposableMysql57;
use Tests\TestCase;

class LineAttributionMysql57Test extends TestCase
{
    public function test_native_month_recent_and_portal_share_author_mapping_and_exact_game_subject_submission_waiver(): void
    {
        $server=new DisposableMysql57;
        try {
            $pdo=$server->pdo();config(['database.connections.parity_mysql'=>['driver'=>'mysql','database'=>'mysql','username'=>'root','password'=>'','unix_socket'=>$server->socket(),'charset'=>'utf8mb4','collation'=>'utf8mb4_unicode_ci','prefix'=>'','strict'=>true]]);
            DB::purge('parity_mysql');DB::setDefaultConnection('parity_mysql');DB::connection()->setPdo($pdo);
            foreach([
                'ppb_games (id BIGINT PRIMARY KEY,status VARCHAR(16) DEFAULT \'scheduled\',recommended_at DATETIME,game_type INT DEFAULT 1,game_number INT DEFAULT 1,market_type INT DEFAULT 1)',
                'ppb_assignments (id BIGINT PRIMARY KEY,game_id BIGINT,kind VARCHAR(16),original_analyst_id BIGINT,current_analyst_id BIGINT)',
                'ppb_submissions (id BIGINT PRIMARY KEY,assignment_id BIGINT,game_id BIGINT,submitted_analyst_id BIGINT,kind VARCHAR(16),status VARCHAR(24),submitted_at DATETIME,legacy_source_pick_id BIGINT NULL,recommend_pick TEXT,analysis_text TEXT,content_body TEXT)',
                'ppb_evaluations (id BIGINT PRIMARY KEY,month CHAR(7),subject_type VARCHAR(12),subject_id BIGINT)',
                'ppb_evaluation_videos (id BIGINT PRIMARY KEY,scheduled_at DATETIME)',
                'ppb_evaluation_ratings (id BIGINT AUTO_INCREMENT UNIQUE,source_id BIGINT PRIMARY KEY,source_type VARCHAR(12),subject_type VARCHAR(12),subject_id BIGINT,result_state TINYINT)',
                'ppb_evaluation_attendance (id BIGINT PRIMARY KEY,game_id BIGINT,subject_type VARCHAR(12),subject_id BIGINT,waived_submission_id BIGINT,attendance_status TINYINT NULL)',
                'ppb_legacy_pick_contents (source_pick_id BIGINT PRIMARY KEY,game_id BIGINT,kind VARCHAR(16),legacy_analyst_id BIGINT,legacy_is_substitute INT,legacy_is_win INT)',
                'ppb_legacy_analyst_links (legacy_analyst_id BIGINT PRIMARY KEY,analyst_id BIGINT)',
            ] as $table) DB::statement('CREATE TEMPORARY TABLE '.$table.' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            // hasTable information_schema does not list TEMPORARY tables; mock only schema discovery,
            // while every SQL read, SHA2/JSON_ARRAY and attribution decision is real MySQL.
            \Tests\Support\ManuscriptSchema::temporary();
            \Illuminate\Support\Facades\Schema::partialMock()->shouldReceive('hasTable')->andReturnUsing(fn($t)=>$t==='ppb_legacy_analyst_links');
            \Illuminate\Support\Facades\Schema::shouldReceive('hasColumn')->with('ppb_legacy_pick_contents','legacy_recommended_time')->andReturn(false);
            DB::table('ppb_legacy_analyst_links')->insert(['legacy_analyst_id'=>90,'analyst_id'=>8]);
            foreach([[1,7,'pick',1],[2,8,'pick',2],[3,8,'pick',1],[4,8,'pick',2],[5,7,'bonus',2],[6,8,'bonus',1],[7,7,'long',1]] as [$id,$original,$kind,$result]) {
                DB::table('ppb_games')->insert(['id'=>$id,'recommended_at'=>'2026-12-'.str_pad((string)$id,2,'0',STR_PAD_LEFT).' 00:00:00']);
                DB::table('ppb_assignments')->insert(['id'=>$id,'game_id'=>$id,'kind'=>$kind,'original_analyst_id'=>$original,'current_analyst_id'=>7]);
                DB::table('ppb_submissions')->insert(['id'=>$id,'assignment_id'=>$id,'game_id'=>$id,'submitted_analyst_id'=>7,'kind'=>$kind,'status'=>'submitted','submitted_at'=>'2026-12-01 00:00:00','analysis_text'=>'Synthetic body']);
                DB::table('ppb_evaluation_ratings')->insert(['source_id'=>$id,'source_type'=>'v2','subject_type'=>'v2','subject_id'=>7,'result_state'=>$result]);
            }
            foreach([[1,2,'legacy',90,2],[2,3,'v2',8,3],[3,99,'legacy',90,4],[4,6,'legacy',90,6]] as [$id,$game,$type,$subject,$submission]) DB::table('ppb_evaluation_attendance')->insert(['id'=>$id,'game_id'=>$game,'subject_type'=>$type,'subject_id'=>$subject,'waived_submission_id'=>$submission]);
            $service=app(EvaluationService::class);$subject=['type'=>'v2','id'=>7,'native_id'=>7];
            $monthly=app(\App\Services\Ppb\Evaluation\LocalEvaluationData::class)
                ->context(CarbonImmutable::parse('2026-12-01','Asia/Taipei'))['records']->get('v2:7')->all();
            $monthPicks=array_values(array_filter($monthly,fn($r)=>$r['_author_key']==='v2:7'&&!$r['_is_substitution']&&!$r['is_long']&&!$r['is_bonus']));
            self::assertSame([1,2],array_column($monthPicks,'_source_id'));self::assertNull($monthPicks[1]['_absence_key']);self::assertSame(64,strlen($monthPicks[0]['_manuscript_sha256']));
            $recent=(new \ReflectionMethod($service,'nativeRecent'))->invoke($service,$subject);self::assertSame([2,1],array_column($recent,'id'));self::assertSame([2,1],array_column($recent,'is_win'));
            $stats=app(AnalystPortal::class)->stats(7,'2026-12');self::assertSame(['wins'=>1,'losses'=>1,'rate'=>50],$stats['month']);self::assertSame(['wins'=>1,'losses'=>1,'rate'=>50],$stats['bonus']);
            DB::table('ppb_evaluation_attendance')->where('id',1)->update(['attendance_status'=>2]);
            self::assertSame([1],array_column((new \ReflectionMethod($service,'nativeRecent'))->invoke($service,$subject),'id'));
            self::assertSame(0,app(AnalystPortal::class)->stats(7,'2026-12')['month']['losses']);

            // More than 2000 settled substitutes must not hide eligible older results.
            DB::table('ppb_games')->insert([['id'=>99,'recommended_at'=>'2000-01-01 00:00:00'],['id'=>100,'recommended_at'=>'1999-01-01 00:00:00']]);
            DB::table('ppb_assignments')->insert([['id'=>99,'game_id'=>99,'kind'=>'pick','original_analyst_id'=>8,'current_analyst_id'=>7],['id'=>100,'game_id'=>100,'kind'=>'pick','original_analyst_id'=>7,'current_analyst_id'=>7]]);
            $old=[];$ratings=[];
            foreach([...range(1000,3001),...range(4000,4024)] as $id){
                $game=$id<4000?99:100;
                $old[]=['id'=>$id,'assignment_id'=>$game,'game_id'=>$game,'submitted_analyst_id'=>7,'kind'=>'pick','status'=>'submitted','submitted_at'=>'1999-01-01 00:00:00'];
                $ratings[]=['source_id'=>$id,'source_type'=>'v2','subject_type'=>'v2','subject_id'=>7,'result_state'=>1];
            }
            foreach(array_chunk($old,500) as $chunk)DB::table('ppb_submissions')->insert($chunk);
            foreach(array_chunk($ratings,500) as $chunk)DB::table('ppb_evaluation_ratings')->insert($chunk);
            $writes=0;DB::listen(function($q)use(&$writes){if(preg_match('/^(insert|update|delete)/i',$q->sql))$writes++;});
            $read=fn()=>(new \ReflectionMethod($service,'nativeRecent'))->invoke($service,$subject);
            self::assertSame([1,...range(4024,4006)],array_column($read(),'id'));
            self::assertSame(0,$writes);
            DB::table('ppb_submissions')->where('id','>=',4000)->update(['status'=>'draft']);
            $writes=0;self::assertSame([1],array_column($read(),'id'));self::assertSame(0,$writes);

        } finally {DB::disconnect('parity_mysql');DB::purge('parity_mysql');$server->destroy();self::assertFalse(is_dir($server->directory));}
    }
}
