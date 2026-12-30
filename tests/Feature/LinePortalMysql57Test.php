<?php
namespace Tests\Feature;

use App\Services\Ppb\Line\{AnalystPortal,LinePolicy};
use App\Services\Ppb\Evaluation\LegacyReader;
use Illuminate\Support\Facades\{DB,Http};
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Mockery;
use Tests\Support\DisposableMysql57;
use Tests\TestCase;

class LinePortalMysql57Test extends TestCase
{
    private const HOST='https://v2.csdatw.xyz';
    private function postPick(int $id,array $extra=[],$long=false)
    {
        $this->travel(61)->seconds();
        $a=\App\Models\PpbAssignment::findOrFail($id);
        $r=DB::table('ppb_submissions')->where('assignment_id',$id)->first();
        $p=['revision_token'=>app(AnalystPortal::class)->version($a,$r,$a->game)];
        return $this->postJson(self::HOST.($long?'/liff/longtext':'/liff/upload'),$extra+[
            'pick_id'=>$id,'revision_token'=>$p['revision_token']??str_repeat('0',64),'request_id'=>(string)Str::uuid(),
            ...($long?['text'=>'長文內容','mode'=>'text']:['recommend_pick'=>'推大分 0','short_analysis'=>'<script>alert(1)</script>本人短文']),
        ]);
    }
    public function test_real_self_service_ownership_content_and_atomic_receipts(): void
    {
        $server=new DisposableMysql57;
        try {
            $pdo=$server->pdo();
            config(['app.url'=>self::HOST,'app.key'=>'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
                'ppb_line'=>['enabled'=>true,'mode'=>'production','provider_id'=>'200','channel_id'=>'201','channel_secret'=>'synthetic',
                    'production_provider_id'=>'200','production_channel_id'=>'201','production_analyst_ids'=>[7],
                    'test_analyst_ids'=>[], 'liff_ids'=>array_fill_keys(['analyst','schedule','upload','longtext','stats'],'synthetic-liff')],
                'database.connections.mysql'=>['driver'=>'mysql','database'=>'mysql','username'=>'root','password'=>'','unix_socket'=>$server->socket(),
                    'charset'=>'utf8mb4','collation'=>'utf8mb4_unicode_ci','prefix'=>'','strict'=>true]]);
            DB::purge('mysql');DB::setDefaultConnection('mysql');DB::connection()->setPdo($pdo);
            $sql=[
                'ppb_analysts (id BIGINT UNSIGNED PRIMARY KEY,user_type INT DEFAULT 0,name VARCHAR(100),display_name VARCHAR(100),status VARCHAR(16),line_id VARCHAR(255),line_name VARCHAR(255),account_id BIGINT NULL)',
                'ppb_games (id BIGINT UNSIGNED PRIMARY KEY,game_type INT DEFAULT 1,game_number INT DEFAULT 1,home_team VARCHAR(100),away_team VARCHAR(100),matchup_text VARCHAR(255),play_type INT,play_value VARCHAR(100),status VARCHAR(16),recommended_at DATETIME,wp_locked_at DATETIME NULL,created_at DATETIME NULL,updated_at DATETIME NULL)',
                'ppb_assignments (id BIGINT UNSIGNED PRIMARY KEY,game_id BIGINT UNSIGNED,current_analyst_id BIGINT,original_analyst_id BIGINT,kind VARCHAR(16),slot_no INT,status VARCHAR(16),notes TEXT NULL,created_at DATETIME NULL,updated_at DATETIME NULL)',
                'ppb_submissions (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,game_id BIGINT,assignment_id BIGINT,submitted_analyst_id BIGINT,kind VARCHAR(16),status VARCHAR(24),content_body LONGTEXT NULL,recommend_pick TEXT NULL,analysis_text LONGTEXT NULL,submitted_at DATETIME NULL,last_edited_by_account_id BIGINT NULL,legacy_source_pick_id BIGINT NULL,review_note TEXT NULL,reviewed_by_account_id BIGINT NULL,reviewed_at DATETIME NULL,created_at DATETIME NULL,updated_at DATETIME NULL)',
                'ppb_line_manuscript_states (assignment_id BIGINT UNSIGNED PRIMARY KEY,open_substitute TINYINT DEFAULT 0,legacy_source_pick_id BIGINT NULL,source_analyst_id BIGINT NULL,content_sha256 CHAR(64) NULL,score_defaults_sha256 CHAR(64) NULL,score_typos SMALLINT NULL,score_tone SMALLINT NULL,wp_status VARCHAR(16) DEFAULT \'pending\',wp_site VARCHAR(120) NULL,wp_post_id BIGINT UNSIGNED NULL,wp_request_id CHAR(36) NULL,created_at DATETIME NULL,updated_at DATETIME NULL)',
                'ppb_publications (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,game_id BIGINT,status VARCHAR(24),verified_at DATETIME NULL)',
                'ppb_schedule_events (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,game_id BIGINT,actor_id BIGINT NULL,event VARCHAR(60),detail_json TEXT,created_at DATETIME)',
                'ppb_evaluation_videos (id BIGINT PRIMARY KEY,scheduled_at DATETIME,cancelled TINYINT,guest_1 VARCHAR(32),guest_2 VARCHAR(32),guest_3 VARCHAR(32),week_no INT,sport_label VARCHAR(160),host_name VARCHAR(100),editor_name VARCHAR(100))',
                'ppb_evaluation_attendance (id BIGINT PRIMARY KEY,subject_type VARCHAR(12),subject_id BIGINT,game_id BIGINT,attendance_status TINYINT NULL,waived_submission_id BIGINT NULL)',
                'ppb_evaluation_ratings (id BIGINT AUTO_INCREMENT PRIMARY KEY,source_id BIGINT,source_type VARCHAR(12),result_state TINYINT)',
                'ppb_legacy_pick_contents (source_pick_id BIGINT PRIMARY KEY,game_id BIGINT,kind VARCHAR(16),legacy_analyst_id BIGINT,legacy_is_win TINYINT,legacy_is_substitute TINYINT)',
            ];
            foreach($sql as $table)DB::statement('CREATE TEMPORARY TABLE '.$table.' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
            \Tests\Support\ManuscriptSchema::temporary();
            $user='U'.str_repeat('a',32);
            foreach([7,8,9] as $id)DB::table('ppb_analysts')->insert(['id'=>$id,'name'=>$id===7?'<script>alert(1)</script>':'Other private label','display_name'=>null,'status'=>'active','line_id'=>$id===7?$user:null,'line_name'=>'Formal name']);
            foreach(range(1,8) as $id)DB::table('ppb_games')->insert(['id'=>$id,'home_team'=>'Home','away_team'=>'Away','matchup_text'=>'<script>alert(1)</script>對戰','play_type'=>1,'play_value'=>'2.5','status'=>'scheduled','recommended_at'=>$id===4?'2026-12-01 03:00:00':'2026-12-20 03:00:00']);
            foreach([[1,1,7,7,'pick'],[2,1,8,8,'pick'],[3,2,7,7,'long'],[4,3,7,7,'bonus'],[5,1,9,7,'pick'],[6,4,7,7,'pick'],[7,5,7,7,'pick'],[8,6,7,7,'pick'],[9,7,7,7,'long'],[10,8,7,7,'long']] as [$id,$game,$original,$current,$kind])DB::table('ppb_assignments')->insert(['id'=>$id,'game_id'=>$game,'original_analyst_id'=>$original,'current_analyst_id'=>$current,'kind'=>$kind,'slot_no'=>$id,'status'=>'active']);
            DB::table('ppb_publications')->insert(['game_id'=>5,'status'=>'uploading']);
            DB::table('ppb_submissions')->insert(['game_id'=>6,'assignment_id'=>8,'kind'=>'pick','submitted_analyst_id'=>7,'legacy_source_pick_id'=>50,'status'=>'legacy_imported','analysis_text'=>'不可覆寫歷史']);
            DB::table('ppb_legacy_pick_contents')->insert(['source_pick_id'=>50,'game_id'=>6,'kind'=>'pick','legacy_analyst_id'=>70,'legacy_is_win'=>1,'legacy_is_substitute'=>0]);
            DB::table('ppb_evaluation_videos')->insert(['id'=>1,'scheduled_at'=>'2026-12-19 03:00:00','cancelled'=>0,'guest_1'=>'v2:7','host_name'=>'主持','week_no'=>3]);
            DB::table('ppb_evaluation_videos')->insert(['id'=>2,'scheduled_at'=>'2026-12-19 03:00:00','cancelled'=>0,'guest_1'=>'v2:8','host_name'=>'Other video private']);
            $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-20 00:00:00','UTC'));
            Http::preventStrayRequests();$legacy=Mockery::mock(LegacyReader::class);$legacy->shouldNotReceive('query','snapshot','profiles');$this->app->instance(LegacyReader::class,$legacy);
            $formal=DB::table('ppb_analysts')->orderBy('id')->get()->toJson();
            $identity=['analyst_id'=>7,'context'=>app(LinePolicy::class)->context(),'user_hash'=>app(LinePolicy::class)->userHash($user),'expires'=>time()+3600];
            $this->withSession(['ppb_line_identity'=>$identity]);
            $this->get(self::HOST.'/liff/schedule?month=2026-12&analyst_id=8')->assertOk()->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;',false)->assertDontSee('Other video private')->assertDontSee('Other private label');
            $this->get(self::HOST.'/liff/upload?month=2026-12')->assertOk()->assertSee('【BONUS】')->assertSee('(一)')->assertSee('(二)');
            // LLF:53 getAnalystData includes one's completed substitutions.
            self::assertContains(5,array_column(app(AnalystPortal::class)->picks(7,'2026-12','upload'),'pick_id'));
            self::assertSame('讓分',app(AnalystPortal::class)->picks(7,'2026-12')[0]['play_type']);
            $this->get(self::HOST.'/liff/longtext?month=2026-12')->assertOk()->assertSee('.docx,.odt,.txt,.pdf',false);
            $this->postPick(2)->assertNotFound();
            $this->postPick(1,['line_id'=>$user])->assertUnprocessable();
            $this->postPick(1,['revision_token'=>str_repeat('0',64)])->assertConflict();
            $old=collect(app(AnalystPortal::class)->picks(7,'2026-12'))->firstWhere('pick_id',1);
            DB::table('ppb_games')->where('id',1)->update(['play_value'=>'3.5']);
            $this->postPick(1,['revision_token'=>$old['revision_token']])->assertConflict();
            self::assertNotContains(6, array_column(app(AnalystPortal::class)->picks(7, '2026-12', 'upload'), 'pick_id'));
            $this->postPick(7)->assertOk(); // WP numbering lock does not lock manuscript content.
            $this->postPick(8)->assertOk(); // V2 copy may be overwritten; archived source is unchanged.
            self::assertSame(2,DB::table('ppb_submissions')->count());
            // Production detail_json is TEXT: even matching old event kinds may contain non-JSON.
            DB::table('ppb_schedule_events')->insert([['game_id'=>1,'event'=>'old.legacy','detail_json'=>'historical plain text','created_at'=>now()],['game_id'=>1,'event'=>'line.manuscript_submitted','detail_json'=>'{invalid legacy JSON','created_at'=>now()]]);
            $p=collect(app(AnalystPortal::class)->picks(7,'2026-12'))->firstWhere('pick_id',1);
            $receipt=['request_id'=>(string)Str::uuid(),'revision_token'=>$p['revision_token']];
            $this->postPick(1,$receipt)->assertOk()->assertJsonPath('code',200);
            $this->postPick(1,$receipt)->assertOk();
            self::assertSame(5,DB::table('ppb_schedule_events')->count());
            self::assertSame('{invalid legacy JSON',DB::table('ppb_schedule_events')->where('id',4)->value('detail_json'));
            $event=DB::table('ppb_schedule_events')->orderByDesc('id')->first();self::assertNull($event->actor_id);self::assertStringNotContainsString('<script>', $event->detail_json);
            self::assertSame('line_analyst',json_decode($event->detail_json,true)['actor_boundary']);
            $this->postPick(1,$receipt+['short_analysis'=>'改內容'])->assertConflict();
            $this->postPick(1)->assertOk(); // Legacy permits repeat uploads within the window.
            DB::table('ppb_submissions')->where('assignment_id',1)->update(['status'=>'changes_requested','review_note'=>'請修正']);
            $this->postPick(1,['short_analysis'=>'0'])->assertOk();
            self::assertSame('0',DB::table('ppb_submissions')->where('assignment_id',1)->value('analysis_text'));
            self::assertSame('請修正',DB::table('ppb_submissions')->where('assignment_id',1)->value('review_note'));
            $this->postPick(3,['url'=>'http://169.254.169.254/'],true)->assertUnprocessable();
            $this->postPick(3,['text'=>'本機長文'],true)->assertOk();
            $this->getJson(self::HOST.'/liff/longtext/content/3')->assertOk()->assertJsonPath('content','本機長文');
            $this->getJson(self::HOST.'/liff/longtext/content/2')->assertNotFound();
            $this->getJson(self::HOST.'/liff/longtext/content/3?url=http://169.254.169.254/')->assertUnprocessable();
            // Session uploaded file becomes bounded plain text; no permanent original file is saved.
            $this->postPick(9,['mode'=>'file','text'=>'','file'=>UploadedFile::fake()->createWithContent('analysis.txt','UTF-8 file content')],true)->assertOk();
            self::assertSame('UTF-8 file content',DB::table('ppb_submissions')->where('assignment_id',9)->value('analysis_text'));
            $throw=true;DB::listen(function($q)use(&$throw){if($throw&&str_starts_with($q->sql,'insert into `ppb_schedule_events`'))throw new \RuntimeException('SYNTHETIC_EVENT_FAILURE');});
            $this->postPick(4)->assertStatus(500);$throw=false;
            self::assertSame(0,DB::table('ppb_submissions')->where('assignment_id',4)->count());self::assertSame(0,DB::transactionLevel());
            $sub=DB::table('ppb_submissions')->where('assignment_id',1)->first();DB::table('ppb_evaluation_ratings')->insert(['source_id'=>$sub->id,'source_type'=>'v2','result_state'=>2]);
            $stats=app(AnalystPortal::class)->stats(7,'2026-12');self::assertSame(0,$stats['month']['wins']);self::assertSame(1,$stats['month']['losses']);
            $this->get(self::HOST.'/liff/stats?month=2026-12&id=8')->assertNotFound()->assertSee('找不到分析師'); // No public id allocated yet; never select caller-supplied id.
            $this->postPick(5)->assertOk(); // Completed substitution: same current analyst may overwrite.
            self::assertSame(7,(int)DB::table('ppb_submissions')->where('assignment_id',5)->value('submitted_analyst_id'));
            self::assertSame(0,DB::table('ppb_evaluation_attendance')->count());
            // The recommendation window limits the list only. A current owner can still submit.
            $this->postPick(6, ['short_analysis'=>'跨窗補稿'])->assertOk();
            $this->assertDatabaseHas('ppb_submissions', ['assignment_id'=>6, 'submitted_analyst_id'=>7, 'analysis_text'=>'跨窗補稿']);
            self::assertSame($formal,DB::table('ppb_analysts')->orderBy('id')->get()->toJson());Http::assertNothingSent();
            config(['ppb_line.production_analyst_ids'=>[8]]);
            $this->get(self::HOST.'/analyst')->assertForbidden()->assertHeader('X-Ppb-Line-Reason','LINE_SESSION_CONTEXT');
        } finally { DB::disconnect('mysql');DB::purge('mysql');$server->destroy();self::assertFalse(is_dir($server->directory)); }
    }
}
