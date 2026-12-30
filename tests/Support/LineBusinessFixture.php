<?php
namespace Tests\Support;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB, Schema};
use Carbon\CarbonImmutable;

trait LineBusinessFixture
{
    use LineSqliteFixture;
    private function businessDatabase(): void
    {
        $this->lineDatabase();
        $this->travelTo(CarbonImmutable::parse('2026-12-31 15:00:00', 'UTC'));
        foreach (['ppb_submissions','ppb_schedule_events'] as $table) Schema::table($table, function (Blueprint $t) use ($table) {
            $t->timestamps();
            if ($table === 'ppb_submissions') {
                $t->text('content_body')->nullable(); $t->dateTime('submitted_at')->nullable();
                $t->unsignedBigInteger('last_edited_by_account_id')->nullable();
                $t->text('review_note')->nullable(); $t->unsignedBigInteger('reviewed_by_account_id')->nullable(); $t->dateTime('reviewed_at')->nullable();
            }
        });
        Schema::table('ppb_assignments', fn (Blueprint $t) => $t->timestamps());
        Schema::table('ppb_analysts', fn (Blueprint $t) => $t->integer('user_type')->nullable()->default(0));
        Schema::table('ppb_analysts', fn (Blueprint $t) => $t->unsignedBigInteger('author_id')->nullable());
        foreach ([
            'ppb_games (id INTEGER PRIMARY KEY,home_team TEXT,away_team TEXT,matchup_text TEXT,status TEXT,recommended_at DATETIME,starts_at DATETIME NULL,wp_locked_at DATETIME NULL,month_key TEXT,game_type INT,game_number INT DEFAULT 1,market_type INT DEFAULT 1,active_number INT,play_type INT,play_value TEXT,notes TEXT,created_at DATETIME,updated_at DATETIME)',
            'ppb_legacy_pick_contents (source_pick_id INTEGER PRIMARY KEY,legacy_recommended_time DATETIME,game_id INT,kind TEXT,legacy_analyst_id INT,legacy_is_substitute INT,legacy_is_win INT,recommend_pick TEXT,short_analysis TEXT)',
            'ppb_substitutions (id INTEGER PRIMARY KEY,assignment_id INT,from_analyst_id INT,to_analyst_id INT,performed_by_account_id INT NULL,reason TEXT,changed_at DATETIME)',
            'ppb_evaluation_attendance (id INTEGER PRIMARY KEY,subject_type TEXT,subject_id INT,game_id INT,attendance_status INT,waived_submission_id INT NULL,revision INT,actor_id INT NULL,created_at DATETIME,updated_at DATETIME,UNIQUE(subject_type,subject_id,game_id))',
            'ppb_publications (id INTEGER PRIMARY KEY,game_id INT,wp_site TEXT,wp_post_id TEXT,status TEXT,verified_at DATETIME NULL,created_at DATETIME,updated_at DATETIME)',
            'ppb_schedule_scopes (month_key TEXT,game_type INT,UNIQUE(month_key,game_type))',
        ] as $table) DB::statement('CREATE TABLE '.$table);
        (require database_path('migrations/2026_12_06_000021_create_ppb_line_manuscript_states.php'))->up();
        (require database_path('migrations/2026_12_30_000046_add_score_profile_to_manuscript_states.php'))->up();
        (require database_path('migrations/2026_12_11_000024_create_ppb_game_expert_publications.php'))->up();
        DB::table('ppb_analysts')->where('id', 7)->update(['author_id'=>17]);
        DB::table('ppb_games')->insert(['id'=>1,'home_team'=>'H','away_team'=>'A','matchup_text'=>'A @ H',
            'status'=>'scheduled','recommended_at'=>now('UTC')->addHour(),'month_key'=>'2026-12','game_type'=>1,'active_number'=>1,'play_type'=>1]);
        $this->withSession(['ppb_line_identity'=>$this->lineIdentity()]);
    }
    private function token(int $id): string
    {
        $a=\App\Models\PpbAssignment::findOrFail($id);
        return app(\App\Services\Ppb\Line\AnalystPortal::class)->version($a,DB::table('ppb_submissions')->where('assignment_id',$id)->first(),$a->game);
    }
    private function sendManuscript(int $id, bool $long=false, array $extra=[])
    {
        return $this->postJson('https://v2.csdatw.xyz/liff/'.($long?'longtext':'upload'), $extra+[
            'pick_id'=>$id,'revision_token'=>$this->token($id),'request_id'=>(string)\Illuminate\Support\Str::uuid(),
            ...($long?['mode'=>'text','text'=>'本人長文 <script>alert(1)</script>']:['short_analysis'=>'本人短文','recommend_pick'=>'推大分']),
        ]);
    }
    /** Real portal transaction for message-only offer rules; webhook HTTP/signatures have separate tests. */
    private function sendMessageManuscript(int $id,bool $long=false,array $extra=[])
    {
        $data=$extra+['revision_token'=>$this->token($id),'request_id'=>(string)\Illuminate\Support\Str::uuid(),'short_analysis'=>'本人短文','recommend_pick'=>'推大分','text'=>'本人長文'];
        try{
            app(\App\Services\Ppb\Line\AnalystPortal::class)->submit(7,$id,$long?'long':'short',$long?$data['text']:$data['short_analysis'],$long?'':$data['recommend_pick'],$data['revision_token'],$data['request_id'],true);
            return \Illuminate\Testing\TestResponse::fromBaseResponse(response()->json(['saved'=>true]));
        }catch(\Throwable $e){
            $request=\Illuminate\Http\Request::create('/synthetic-message-upload','POST',[],[],[],['HTTP_ACCEPT'=>'application/json']);
            return \Illuminate\Testing\TestResponse::fromBaseResponse(app(\Illuminate\Contracts\Debug\ExceptionHandler::class)->render($request,$e));
        }
    }

}
