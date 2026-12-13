<?php
if(getenv('PPB_ROTATION_HTTP_FIXTURE')!=='1'||getenv('APP_ENV')!=='testing'){http_response_code(404);exit;}
require dirname(__DIR__,2).'/vendor/autoload.php';
$app=require dirname(__DIR__,2).'/bootstrap/app.php';$app->make(Illuminate\Contracts\Http\Kernel::class)->bootstrap();
config(['database.default'=>'rotation_http','database.connections.rotation_http'=>['driver'=>'sqlite','database'=>':memory:','prefix'=>''],'cache.default'=>'array','session.driver'=>'array']);
Illuminate\Support\Facades\DB::purge('rotation_http');
Carbon\CarbonImmutable::setTestNow(Carbon\CarbonImmutable::parse('2026-12-13 12:00:00','Asia/Taipei'));
foreach([
'ppb_games (id INTEGER PRIMARY KEY,game_type INT,game_number INT,month_key TEXT,recommended_at DATETIME,starts_at DATETIME,reviewer_analyst_id INT,play_type INT,play_value TEXT,notes TEXT,matchup_text TEXT)',
'ppb_assignments (id INTEGER PRIMARY KEY,game_id INT,kind TEXT,slot_no INT,current_analyst_id INT,original_analyst_id INT,status TEXT)',
'ppb_submissions (id INTEGER PRIMARY KEY,game_id INT,kind TEXT,status TEXT,submitted_analyst_id INT,legacy_source_pick_id INT)',
'ppb_legacy_pick_contents (source_pick_id INT,game_id INT,kind TEXT,legacy_analyst_id INT)'
] as $table)Illuminate\Support\Facades\DB::statement('CREATE TABLE '.$table);
// Synthetic request-local SQLite only; no real data, files, API calls or deployment DB.
Illuminate\Support\Facades\DB::table('ppb_games')->insert(['id'=>1,'game_type'=>1,'game_number'=>1,'recommended_at'=>now('UTC')->addHour(),'play_type'=>1,'play_value'=>'2.5','matchup_text'=>'Synthetic A @ B']);
$app->handleRequest(Illuminate\Http\Request::capture());
