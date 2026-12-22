<?php
namespace Tests\Feature;

use App\Models\PpbGame;
use App\Services\Ppb\GameStartTime;
use App\Services\Ppb\Line\{AnalystPortal,LineManuscriptEffects,LineMessaging};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\{DB,Schema,Http,Cache};
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

class UploadKickoffTest extends TestCase
{
    use LineBusinessFixture;
    private $messages; private int $sequence=0;
    private function setupGame(bool $fixture=false): void
    {
        $this->businessDatabase();Cache::flush();
        Schema::table('ppb_games',fn(Blueprint $t)=>$t->unsignedBigInteger('fixture_id')->nullable());
        DB::statement('CREATE TABLE ppb_sport_fixtures (id INTEGER PRIMARY KEY,starts_at DATETIME,away_team TEXT,home_team TEXT)');
        DB::table('ppb_sport_fixtures')->insert(['id'=>1,'starts_at'=>now('UTC')->addMinute(),'away_team'=>'A','home_team'=>'H']);
        DB::table('ppb_games')->where('id',1)->update(['recommended_at'=>now('UTC'),'starts_at'=>$fixture?null:now('UTC')->addMinute(),'fixture_id'=>$fixture?1:null]);
    }
    private function substitute(int $id): void
    {
        DB::table('ppb_assignments')->where('id',$id)->update(['original_analyst_id'=>8,'current_analyst_id'=>8]);
        DB::table('ppb_submissions')->where('assignment_id',$id)->update(['submitted_analyst_id'=>8]);
        DB::table('ppb_line_manuscript_states')->insert(['assignment_id'=>$id,'open_substitute'=>1]);
    }
    private function snapshot(): array
    {
        $snapshot=[];foreach(['ppb_submissions','ppb_assignments','ppb_line_manuscript_states','ppb_schedule_events','ppb_substitutions','ppb_evaluation_attendance','ppb_publications']as$table)$snapshot[$table]=DB::table($table)->get()->toJson();return $snapshot;
    }
    public static function liffOffers(): array
    {
        $cases=[];foreach([false,true]as$fixture)foreach([[3,false,false],[1,true,false],[3,false,true],[1,true,true]]as[$id,$long,$sub])$cases[]=[$id,$long,$sub,$fixture];return $cases;
    }
    #[DataProvider('liffOffers')]
    public function test_liff_keeps_assignments_visible_and_editable_at_kickoff(int $id,bool $long,bool $sub,bool $fixture): void
    {
        $this->setupGame($fixture);if($sub)$this->substitute($id);
        $page=$long?'longtext':'upload';$portal=app(AnalystPortal::class);
        if($sub&&$long){self::assertFalse(collect($portal->picks(7,'2026-12',$page))->contains('pick_id',$id));$before=$this->snapshot();$this->sendManuscript($id,$long)->assertNotFound();self::assertSame($before,$this->snapshot());Http::assertNothingSent();return;}
        self::assertTrue(collect($portal->picks(7,'2026-12',$page))->contains('pick_id',$id));
        $this->get('https://v2.csdatw.xyz/liff/'.$page)->assertOk()->assertSee('A @ H');
        $effects=Mockery::mock(LineManuscriptEffects::class);$effects->shouldReceive('run')->twice()->with($id,$long?'long':'short')->andReturn(null);$this->app->instance(LineManuscriptEffects::class,$effects);
        $this->sendManuscript($id,$long)->assertOk();$oldMenuToken=$this->token($id);
        $this->travel(60)->seconds();
        self::assertTrue(collect($portal->picks(7,'2026-12',$page))->contains('pick_id',$id));
        $this->get('https://v2.csdatw.xyz/liff/'.$page)->assertOk()->assertSee('A @ H');
        $this->sendManuscript($id,$long,['revision_token'=>$oldMenuToken, $long?'text':'short_analysis'=>'開賽後修改'])->assertOk();
        $this->assertDatabaseHas('ppb_submissions',['assignment_id'=>$id,'analysis_text'=>'開賽後修改']);
        Http::assertNothingSent();
    }
    private function setupBot(): void
    {
        config(['ppb_line.webhook_enabled'=>true,'ppb_line.messaging_channel_id'=>'102','ppb_line.production_messaging_channel_id'=>'202',
            'ppb_line.messaging_channel_secret'=>'synthetic','ppb_line.webhook_destination'=>'U'.str_repeat('c',32),'ppb_line.temporary_names'=>[]]);
        DB::statement('CREATE TABLE ppb_line_pending_contacts (id INTEGER PRIMARY KEY,realm_hash TEXT,user_hash TEXT,line_user_id_encrypted TEXT,line_display_name_encrypted TEXT,status TEXT,created_at DATETIME,updated_at DATETIME)');
        DB::statement('CREATE TABLE ppb_line_webhook_receipts (id INTEGER PRIMARY KEY,realm_hash TEXT,event_hash TEXT,status TEXT,result_code TEXT,created_at DATETIME,updated_at DATETIME)');
        $this->messages=new class extends LineMessaging{
            public array $replies=[],$pushes=[];
            public function reply(string $token,array $message): bool {$this->replies[]=$message;return true;}
            public function push(string $user,string $text): bool {$this->pushes[]=$text;return true;}
        };$this->app->instance(LineMessaging::class,$this->messages);
    }
    private function sendBot(bool $long,?string $choice=null): void
    {
        $event=['type'=>$choice?'postback':'message','webhookEventId'=>'kickoff-'.++$this->sequence,'replyToken'=>'synthetic','source'=>['type'=>'user','userId'=>'U'.str_repeat('a',32)]];
        if($choice)$event['postback']=['data'=>$choice];else$event['message']=['type'=>'text','text'=>$long?str_repeat('長文內容',60):"推薦\n".str_repeat('分析內容',10)];
        $body=json_encode(['destination'=>config('ppb_line.webhook_destination'),'events'=>[$event]],JSON_UNESCAPED_UNICODE);
        $this->call('POST','https://v2.csdatw.xyz/api/line/webhook',[],[],[],['CONTENT_TYPE'=>'application/json','HTTP_ACCEPT'=>'application/json','HTTP_X_LINE_SIGNATURE'=>base64_encode(hash_hmac('sha256',$body,'synthetic',true))],$body)->assertOk();
    }
    private function choice(): string {return end($this->messages->replies)['quickReply']['items'][0]['action']['data'];}
    public static function dmOffers(): array {return [[false,false,false],[true,false,false],[false,true,false],[false,false,true],[true,false,true],[false,true,true]];}
    #[DataProvider('dmOffers')]
    public function test_line_prestart_quick_reply_and_new_menu_work_after_kickoff(bool $long,bool $sub,bool $fixture): void
    {
        $this->setupGame($fixture);if($sub)$this->substitute(3);$this->setupBot();
        $this->mock(LineManuscriptEffects::class)->shouldReceive('run')->once()->andReturn(null);
        $this->sendBot($long);$choice=$this->choice();
        $this->travel(61)->seconds();$this->sendBot($long,$choice);
        self::assertSame('SAVED',DB::table('ppb_line_webhook_receipts')->orderByDesc('id')->value('result_code'));
        $this->assertDatabaseHas('ppb_submissions',['assignment_id'=>$long?1:3,'submitted_analyst_id'=>7,'status'=>'submitted']);
        if ($sub) $this->assertDatabaseHas('ppb_substitutions',['assignment_id'=>3,'to_analyst_id'=>7]);
        $this->sendBot($long);
        self::assertArrayHasKey('quickReply',end($this->messages->replies));
        Http::assertNothingSent();
    }
    public static function nonScheduledGames(): array
    {
        return [['completed'], ['cancelled']];
    }

    #[DataProvider('nonScheduledGames')]
    public function test_liff_lists_and_saves_active_seats_regardless_of_game_status(string $status): void
    {
        $this->setupGame();
        DB::table('ppb_games')->where('id', 1)->update(['status'=>$status, 'starts_at'=>now('UTC')->subHour()]);
        $host = 'https://v2.csdatw.xyz/liff/';
        foreach (['upload'=>3, 'longtext'=>1] as $page=>$id) {
            $picks = $this->get($host.$page)->assertOk()->viewData('picks');
            $seat = collect($picks)->sole('pick_id', $id);
            self::assertTrue($seat['editable']);
            if ($id === 3) self::assertTrue($seat['can_autosave']);
        }
        $this->sendManuscript(3)->assertOk();
        $this->postJson($host.'upload/autosave', [
            'pick_id'=>3, 'revision_token'=>$this->token(3), 'recommend_pick'=>'主勝', 'short_analysis'=>'短文修改',
        ])->assertOk()->assertJsonPath('saved', true);
        $this->sendManuscript(1, true, ['text'=>'長文修改'])->assertOk();
        $this->assertDatabaseHas('ppb_submissions', ['assignment_id'=>3, 'analysis_text'=>'短文修改']);
        $this->assertDatabaseHas('ppb_submissions', ['assignment_id'=>1, 'analysis_text'=>'長文修改']);
        $this->assertDatabaseHas('ppb_games', ['id'=>1, 'status'=>$status]);
        Http::assertNothingSent();
    }

    #[DataProvider('dmBefore')]
    public function test_line_menu_and_submission_allow_completed_games(bool $long, bool $sub): void
    {
        $this->setupGame();
        DB::table('ppb_games')->where('id', 1)->update(['status'=>'completed', 'starts_at'=>now('UTC')->subHour()]);
        if ($sub) $this->substitute(3);
        $this->setupBot();
        $this->mock(LineManuscriptEffects::class)->shouldReceive('run')->once()->andReturn(null);
        $this->sendBot($long);
        self::assertArrayHasKey('quickReply', end($this->messages->replies));
        $this->sendBot($long, $this->choice());
        self::assertSame('SAVED', DB::table('ppb_line_webhook_receipts')->orderByDesc('id')->value('result_code'));
        $this->assertDatabaseHas('ppb_submissions', ['assignment_id'=>$long ? 1 : 3, 'submitted_analyst_id'=>7, 'status'=>'submitted']);
        if ($sub) $this->assertDatabaseHas('ppb_substitutions', ['assignment_id'=>3, 'to_analyst_id'=>7]);
        $this->assertDatabaseHas('ppb_games', ['id'=>1, 'status'=>'completed']);
        Http::assertNothingSent();
    }

    #[DataProvider('dmBefore')]
    public function test_line_choice_survives_window_end_absence_and_publication(bool $long, bool $sub): void
    {
        $this->setupGame();
        $id = $long ? 1 : 3;
        DB::table('ppb_games')->update(['recommended_at'=>now('UTC')->subMinutes(59)]);
        if ($sub) $this->substitute($id);
        DB::table('ppb_schedule_events')->insert(['game_id'=>1, 'event'=>'absence.recorded',
            'detail_json'=>json_encode(['assignment_id'=>$id, 'analyst_id'=>7])]);
        DB::table('ppb_line_manuscript_states')->updateOrInsert(['assignment_id'=>$id], ['wp_status'=>'scheduled']);
        $this->setupBot();
        $this->mock(LineManuscriptEffects::class)->shouldReceive('run')->once()->andReturn(null);
        $this->sendBot($long);
        $choice = $this->choice();
        $this->travel(61)->seconds();
        self::assertSame([], app(AnalystPortal::class)->messagePicks(7, $long ? 'long' : 'short'));
        $this->sendBot($long, $choice);
        self::assertSame('SAVED', DB::table('ppb_line_webhook_receipts')->orderByDesc('id')->value('result_code'));
        $this->assertDatabaseHas('ppb_line_manuscript_states', ['assignment_id'=>$id, 'wp_status'=>'scheduled']);
        $this->assertDatabaseHas('ppb_submissions', ['assignment_id'=>$id, 'submitted_analyst_id'=>7, 'status'=>'submitted']);
        Http::assertNothingSent();
    }

    public static function dmBefore(): array {return [[false,false],[true,false],[false,true]];}
    #[DataProvider('dmBefore')]
    public function test_line_upload_before_kickoff_still_saves_including_open_short_substitute(bool $long,bool $sub): void
    {
        $this->setupGame();if($sub)$this->substitute(3);$this->setupBot();
        $effects=Mockery::mock(LineManuscriptEffects::class);$effects->shouldReceive('run')->once()->andReturn(null);$this->app->instance(LineManuscriptEffects::class,$effects);
        $this->sendBot($long);$this->sendBot($long,$this->choice());
        self::assertSame('SAVED',DB::table('ppb_line_webhook_receipts')->orderByDesc('id')->value('result_code'));
        self::assertSame(7,(int)DB::table('ppb_submissions')->where('assignment_id',$long?1:3)->value('submitted_analyst_id'));Http::assertNothingSent();
    }
    public static function absentStarts(): array {return [[false,false],[true,false],[false,true],[true,true]];}
    #[DataProvider('absentStarts')]
    public function test_missing_explicit_and_bound_start_keeps_existing_recommendation_policy(bool $long,bool $dm): void
    {
        $this->setupGame();DB::table('ppb_games')->where('id',1)->update(['starts_at'=>null,'fixture_id'=>999]);
        DB::table('ppb_sport_fixtures')->where('id',1)->update(['starts_at'=>now('UTC')->subHour()]); // Unbound fixture must never be guessed.
        $this->travel(44)->minutes();$effects=Mockery::mock(LineManuscriptEffects::class);$effects->shouldReceive('run')->once()->andReturn(null);$this->app->instance(LineManuscriptEffects::class,$effects);
        if($dm){$this->setupBot();$this->sendBot($long);$this->sendBot($long,$this->choice());self::assertSame('SAVED',DB::table('ppb_line_webhook_receipts')->orderByDesc('id')->value('result_code'));}
        else $this->sendManuscript($long?1:3,$long)->assertOk();Http::assertNothingSent();
    }
    public function test_explicit_start_overrides_fixture_and_all_comparisons_use_taipei_instants(): void
    {
        $this->setupGame(true);$times=app(GameStartTime::class);$game=PpbGame::find(1);
        self::assertSame('Asia/Taipei',$times->actual($game)->timezoneName);self::assertSame('2026-12-31 23:01:00',$times->actual($game)->format('Y-m-d H:i:s'));
        DB::table('ppb_games')->where('id',1)->update(['starts_at'=>now('UTC')->subMinute()]);self::assertTrue($times->hasStarted($game->fresh()));
        DB::table('ppb_sport_fixtures')->where('id',1)->update(['starts_at'=>now('UTC')->subHour()]);
        DB::table('ppb_games')->where('id',1)->update(['starts_at'=>now('UTC')->addMinute()]);self::assertFalse($times->hasStarted($game->fresh()));
    }
    public static function raceChannels(): array {return [[false],[true]];}
    #[DataProvider('raceChannels')]
    public function test_crossing_kickoff_under_game_lock_does_not_reject_upload(bool $dm): void
    {
        $this->setupGame(true);if($dm){$this->setupBot();$this->sendBot(true);$choice=$this->choice();}
        $fired=false;
        $effects=Mockery::mock(LineManuscriptEffects::class);$effects->shouldReceive('run')->once()->andReturn(null);$this->app->instance(LineManuscriptEffects::class,$effects);
        DB::listen(function($query)use(&$fired){if(!$fired && DB::transactionLevel()>0 && str_starts_with($query->sql,'select * from "ppb_games"')){$fired=true;$this->travel(60)->seconds();}});
        if($dm) $this->sendBot(true,$choice);
        else $this->sendManuscript(1,true)->assertOk();
        self::assertTrue($fired);
        $this->assertDatabaseHas('ppb_submissions',['assignment_id'=>1,'status'=>'submitted']);
        Http::assertNothingSent();
    }
    public function test_non_json_liff_post_saves_at_kickoff_and_schedule_history_stays_visible(): void
    {
        $this->setupGame();$token=$this->token(3);$this->travel(60)->seconds();
        $this->from('https://v2.csdatw.xyz/liff/upload')->post('https://v2.csdatw.xyz/liff/upload',['pick_id'=>3,'revision_token'=>$token,'request_id'=>(string)\Illuminate\Support\Str::uuid(),'recommend_pick'=>'推','short_analysis'=>'文'])
            ->assertRedirect('https://v2.csdatw.xyz/liff/upload')->assertSessionHasNoErrors();
        $this->assertDatabaseHas('ppb_submissions',['assignment_id'=>3,'analysis_text'=>'文']);
        self::assertTrue(collect(app(AnalystPortal::class)->picks(7,'2026-12','schedule'))->contains('pick_id',3));Http::assertNothingSent();
    }
    public function test_line_pagination_after_kickoff_keeps_cached_choices(): void
    {
        $this->setupGame();$this->setupBot();
        foreach(range(4,16) as $id)DB::table('ppb_assignments')->insert(['id'=>$id,'game_id'=>1,'current_analyst_id'=>7,'original_analyst_id'=>7,'kind'=>'pick','status'=>'active','slot_no'=>$id]);
        $this->sendBot(false);$oldChoice=$this->choice();
        $next=collect(end($this->messages->replies)['quickReply']['items'])->first(fn($item)=>$item['action']['label']==='下一頁')['action']['data'];
        $before=$this->snapshot();$this->travel(60)->seconds();$this->sendBot(false,$next);
        self::assertArrayHasKey('quickReply',end($this->messages->replies));
        self::assertSame($before,$this->snapshot());
        $this->sendBot(false,$oldChoice);
        self::assertSame('SAVED',DB::table('ppb_line_webhook_receipts')->orderByDesc('id')->value('result_code'));
        Http::assertNothingSent();
    }
    public function test_bound_fixture_without_time_is_not_a_reason_to_block_upload(): void
    {
        $this->setupGame(true);DB::table('ppb_sport_fixtures')->where('id',1)->update(['starts_at'=>null]);
        self::assertNull(app(GameStartTime::class)->actual(PpbGame::find(1)));
        $this->sendManuscript(1,true)->assertOk();Http::assertNothingSent();
    }


    public function test_bound_fixture_kickoff_does_not_close_liff_or_workbench(): void
    {
        $this->setupGame(true);
        $url = 'https://v2.csdatw.xyz/liff/upload';
        $this->get('https://v2.csdatw.xyz/analyst')->assertOk()->assertSee('data-pick-id="3"', false);
        $picks = $this->get($url)->assertOk()->viewData('picks');
        self::assertTrue(collect($picks)->firstWhere('pick_id',3)['can_autosave']);
        $save = fn () => $this->postJson($url.'/autosave', [
            'pick_id'=>3, 'recommend_pick'=>'推大分', 'short_analysis'=>'分析內容', 'revision_token'=>$this->token(3),
        ]);
        $save()->assertOk();
        $this->travel(60)->seconds();
        $this->get('https://v2.csdatw.xyz/analyst')->assertOk()->assertSee('data-pick-id="3"', false);
        $this->get($url)->assertOk()->assertSee('A @ H');
        $save()->assertOk()->assertJsonPath('saved',true);
        Http::assertNothingSent();
    }

    public function test_only_other_analysts_open_offer_requires_explicit_takeover(): void
    {
        $this->setupGame(true);
        $this->substitute(3);
        $portal = app(AnalystPortal::class);
        $offer = fn ($id) => collect($portal->picks($id, '2026-12', 'upload'))->firstWhere('pick_id',3);
        self::assertSame(1, $offer(7)['is_substitute']);
        self::assertFalse($offer(7)['can_autosave']);
        self::assertTrue($offer(8)['can_autosave']);
        $this->sendManuscript(3)->assertOk();
        $this->assertDatabaseHas('ppb_assignments', ['id'=>3, 'current_analyst_id'=>7]);
        Http::assertNothingSent();
    }

    public function test_autosave_locks_fixture_before_game_and_retries_local_deadlock(): void
    {
        $this->setupGame(true);
        $reads = [];
        DB::listen(function ($query) use (&$reads) {
            if (!DB::transactionLevel() || !preg_match('/select \* from "(ppb_sport_fixtures|ppb_games)"/', $query->sql, $m)) return;
            $reads[] = $m[1];
            if (count($reads) === 2) throw new \PDOException('Deadlock found when trying to get lock');
        });
        $this->postJson('https://v2.csdatw.xyz/liff/upload/autosave', [
            'pick_id'=>3,'revision_token'=>$this->token(3),'recommend_pick'=>'推薦','short_analysis'=>'短文',
        ])->assertOk();
        self::assertSame(['ppb_sport_fixtures','ppb_games','ppb_sport_fixtures','ppb_games'],array_slice($reads,0,4));
        $this->assertDatabaseHas('ppb_submissions',['assignment_id'=>3,'analysis_text'=>'短文']);
        Http::assertNothingSent();
    }
}
