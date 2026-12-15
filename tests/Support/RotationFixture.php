<?php
namespace Tests\Support;
use Illuminate\Support\Facades\{DB,Schema};
trait RotationFixture
{
    use LineBusinessFixture;
    protected function prepare():void
    {
        $this->businessDatabase();$this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-13 12:00','Asia/Taipei'));
        Schema::table('ppb_games',function($t){$t->unsignedBigInteger('reviewer_analyst_id')->nullable();$t->boolean('has_long_article')->default(true);});
        Schema::table('ppb_analysts',function($t){$t->string('background')->nullable();$t->string('color')->nullable();});
        Schema::create('ppb_evaluation_ratings',function($t){$t->id();$t->string('source_type');$t->integer('source_id');$t->integer('result_state')->nullable();});
        DB::table('ppb_submissions')->delete();DB::table('ppb_assignments')->delete();DB::table('ppb_games')->delete();
    }
    protected function game(int $id,string $day='2026-12-13 11:15',int $type=1,?int $number=null,array $extra=[]):void
    {
        DB::table('ppb_games')->insert($extra+['id'=>$id,'game_type'=>$type,'game_number'=>$number??$id,'recommended_at'=>\Carbon\CarbonImmutable::parse($day,'Asia/Taipei')->utc(),'matchup_text'=>'A @ H']);
    }
    protected function x(string $html):\DOMXPath{$d=new \DOMDocument;@$d->loadHTML('<?xml encoding="UTF-8">'.$html);return new \DOMXPath($d);}
    protected function ids($response):array{return $response->viewData('cards')->pluck('game.id')->all();}
    protected function seat(int $id,string $kind,int $slot,string $recommend='',string $analysis='',bool $sub=false):void
    {
        DB::table('ppb_assignments')->insert(['id'=>$id,'game_id'=>1,'kind'=>$kind,'slot_no'=>$slot,'current_analyst_id'=>7,'original_analyst_id'=>$sub?8:7,'status'=>'active']);
        DB::table('ppb_submissions')->insert(['id'=>$id,'assignment_id'=>$id,'game_id'=>1,'submitted_analyst_id'=>7,'kind'=>$kind,'recommend_pick'=>$recommend,'analysis_text'=>$analysis]);
    }
}
