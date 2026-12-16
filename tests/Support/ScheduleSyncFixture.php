<?php
namespace Tests\Support;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{DB,Http,Storage,Cache};
use Illuminate\Http\Client\Factory;
trait ScheduleSyncFixture
{
    private function scheduleDatabase():void
    {
        config(['app.url'=>'https://v2.csdatw.xyz','database.default'=>'sqlite','database.connections.sqlite.database'=>':memory:','database.connections.sqlite.url'=>null,'cache.default'=>'array','session.driver'=>'array']);
        DB::purge('sqlite');DB::setDefaultConnection('sqlite');Cache::flush();Storage::fake('local');Storage::fake('public');
        $this->travelTo(CarbonImmutable::parse('2026-12-10 02:00:00','UTC'));
        foreach([
            'ppb_games (id INTEGER PRIMARY KEY AUTOINCREMENT,month_key TEXT,game_type INTEGER,game_number INTEGER,active_number INTEGER,status TEXT,sport TEXT,league TEXT,home_team TEXT,away_team TEXT,recommended_at DATETIME,starts_at DATETIME,matchup_mode TEXT,matchup_text TEXT,fixture_id INTEGER,play_type INTEGER,play_value TEXT,market_type INTEGER,reviewer_analyst_id INTEGER,has_long_article INTEGER,notes TEXT,wp_locked_at DATETIME,cancelled_at DATETIME,cancel_reason TEXT,created_at DATETIME,updated_at DATETIME)',
            'ppb_sport_fixtures (id INTEGER PRIMARY KEY,sport TEXT,league TEXT,home_team TEXT,away_team TEXT,matchup_text TEXT,starts_at DATETIME,source TEXT,source_id TEXT,created_at DATETIME,updated_at DATETIME)',
            'ppb_analysts (id INTEGER PRIMARY KEY,name TEXT,display_name TEXT,status TEXT,user_type INTEGER)',
            'ppb_assignments (id INTEGER PRIMARY KEY,game_id INTEGER,original_analyst_id INTEGER,current_analyst_id INTEGER,kind TEXT,slot_no INTEGER,status TEXT,notes TEXT,created_at DATETIME,updated_at DATETIME)',
            'ppb_submissions (id INTEGER PRIMARY KEY,game_id INTEGER,assignment_id INTEGER,submitted_analyst_id INTEGER,kind TEXT,status TEXT,legacy_source_pick_id INTEGER)',
            'ppb_substitutions (id INTEGER PRIMARY KEY,assignment_id INTEGER)',
            'ppb_publications (id INTEGER PRIMARY KEY,game_id INTEGER,status TEXT,verified_at DATETIME)',
            'ppb_schedule_events (id INTEGER PRIMARY KEY,game_id INTEGER,actor_id INTEGER,event TEXT,detail_json TEXT,created_at DATETIME)',
            'ppb_schedule_scopes (month_key TEXT,game_type INTEGER,UNIQUE(month_key,game_type))',
            'ppb_legacy_pick_contents (source_pick_id INTEGER PRIMARY KEY,game_id INTEGER,kind TEXT,legacy_analyst_id INTEGER)',
        ] as $table)DB::statement('CREATE TABLE '.$table);
        (require database_path('migrations/2026_12_12_000024_create_ppb_schedule_sync_tables.php'))->up();
        Http::swap((new Factory)->preventStrayRequests());
        // Old add/edit modals require 5 short analysts, BONUS and reviewer (add 243-345, edit 95-343).
        foreach ([11, 12, 13, 14, 15, 16] as $id) { DB::table('ppb_analysts')->insert(['id' => $id, 'name' => 'Fixture analyst '.$id, 'status' => 'active', 'user_type' => 0]); }
        DB::table('ppb_analysts')->insert(['id' => 21, 'name' => 'Fixture reviewer', 'status' => 'active', 'user_type' => 1]);
    }
    private function row(string $time='2026-12-10 12:00:00',array $extra=[]):array
    {
        return $extra+['sport'=>'籃球','league'=>'美國職籃','away'=>'測試客','home'=>'測試主','game_time'=>$time];
    }
    private function feed(array $rows=[]):array
    {
        return ['udt'=>now()->getTimestampMs(),'list'=>array_map(fn($r)=>['kdt'=>CarbonImmutable::parse($r['game_time'],'UTC')->timestamp*1000,'sn'=>$r['sport'],'ln'=>$r['league'],'atn'=>$r['away'],'htn'=>$r['home']],$rows?:[$this->row()])];
    }
    private function fixture(int $id=1,array $extra=[]):void
    {
        DB::table('ppb_sport_fixtures')->insert($extra+['id'=>$id,'sport'=>'籃球','league'=>'美國職籃','away_team'=>'測試客','home_team'=>'測試主','matchup_text'=>'測試客@測試主','starts_at'=>'2026-12-10 04:00:00','source'=>'pay_sport_schedule','source_id'=>(string)$id]);
    }
    private function snapshot():string{return DB::table('ppb_sport_fixtures')->orderBy('id')->get()->toJson();}
    private function staff(bool $allowed=true):void
    {
        $actor=\Mockery::mock(\App\Models\PpbAccount::class)->makePartial();$actor->forceFill(['id'=>71,'name'=>'Synthetic staff','username'=>'fixture','is_active'=>true]);$actor->shouldReceive('hasPpbPermission')->andReturn($allowed);
        $roles=\Mockery::mock(\Illuminate\Database\Eloquent\Relations\BelongsToMany::class);$roles->shouldReceive('where')->andReturnSelf();$roles->shouldReceive('exists')->andReturn(false);$actor->shouldReceive('roles')->andReturn($roles);$this->actingAs($actor,'ppb');
        $legacy=\Mockery::mock(\App\Services\Ppb\Evaluation\LegacyPickRows::class);$legacy->shouldReceive('select')->andReturn([]);$this->app->instance(\App\Services\Ppb\Evaluation\LegacyPickRows::class,$legacy);
    }
}
