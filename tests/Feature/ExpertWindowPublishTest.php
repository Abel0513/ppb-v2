<?php

namespace Tests\Feature;

use App\Models\PpbGame;
use App\Services\Ppb\Line\ExpertPublisher;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\{Artisan, DB, Http};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

class ExpertWindowPublishTest extends TestCase
{
    use LineBusinessFixture;

    private function prepare():void
    {
        $this->businessDatabase();
        // Taipei midnight boundary makes a mistaken local-as-UTC comparison fail.
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-12 00:30:00','Asia/Taipei'));
        config(['ppb_line.mode'=>'production','ppb_line.provider_id'=>'200','ppb_line.channel_id'=>'201',
            'ppb_line.wp_publish_enabled'=>true,'ppb_line.wp_expert_rest_base'=>'expert','ppb_line.wp_site'=>'https://csdatw.com',
            'ppb_line.wp_user'=>'synthetic','ppb_line.wp_app_password'=>'synthetic']);
        DB::table('ppb_games')->delete();
    }
    private function game(int $id,int $offset,string $status='scheduled'):void
    {
        DB::table('ppb_games')->insert(['id'=>$id,'matchup_text'=>'A @ H','status'=>$status,
            'recommended_at'=>now('UTC')->addSeconds($offset),'month_key'=>'2026-12','game_type'=>1,
            'game_number'=>$id,'active_number'=>$id,'play_type'=>1,
            'notes'=>json_encode(['lottery_no'=>(string)$id])]);
    }
    private function fake():void
    {
        Http::swap((new Factory)->preventStrayRequests()->fake(function($r){
            self::assertSame(0,DB::transactionLevel(),'No external action in a transaction');
            if($r->method()==='POST'&&str_ends_with($r->url(),'/wp/v2/expert'))return Http::response(['id'=>1000+(int)substr($r['title'],9)],201);
            return Http::response([],200);
        }));
    }
    public function test_tsk_window_is_inclusive_ordered_taipei_and_skips_only_non_scheduled():void
    {
        $this->prepare();
        foreach([[1,5401],[2,5400],[3,-5400],[4,-5401],[5,0]] as [$id,$offset])$this->game($id,$offset);
        foreach(['cancelled','completed','other'] as $i=>$status)$this->game(6+$i,0,$status);
        $this->fake();$this->artisan('ppb:expert-window-publish')->assertSuccessful();
        $creates=Http::recorded(fn($r)=>$r->method()==='POST'&&str_ends_with($r->url(),'/wp/v2/expert'));
        self::assertSame(['20261212_3','20261212_5','20261212_2'],$creates->map(fn($r)=>$r[0]['title'])->values()->all());
        self::assertSame([2,3,5],DB::table('ppb_game_expert_publications')->orderBy('game_id')->pluck('game_id')->all());Http::assertSentCount(6);
    }
    public function test_cutover_window_uses_imported_expert_id_even_when_game_keys_differ(): void
    {
        $this->prepare();
        $this->game(3,-5400);
        $this->game(4,5400);
        $importer = new \App\Services\Ppb\LegacySnapshot\SnapshotExpertIdentities(DB::connection());
        $plan = $importer->prepare([['id'=>70,'expert_id'=>770],['id'=>80,'expert_id'=>880]]);
        DB::transaction(fn()=>$importer->import($plan,[70=>3,80=>4]));
        $this->fake();
        $this->artisan('ppb:expert-window-publish')->assertSuccessful();
        Http::assertNotSent(fn($r)=>str_ends_with($r->url(),'/wp/v2/expert'));
        foreach ([770,880] as $id) {
            Http::assertSent(fn($r)=>$r->method()==='PUT' && str_ends_with($r->url(),'/wp/v2/expert/'.$id));
        }
    }

    public function test_second_window_run_puts_first_expert_id_without_another_create():void
    {
        $this->prepare();$this->game(1,0);$this->fake();
        $this->artisan('ppb:expert-window-publish')->assertSuccessful();$this->artisan('ppb:expert-window-publish')->assertSuccessful();
        self::assertCount(1,Http::recorded(fn($r)=>$r->method()==='POST'&&str_ends_with($r->url(),'/wp/v2/expert')));
        self::assertCount(1,Http::recorded(fn($r)=>$r->method()==='PUT'&&str_ends_with($r->url(),'/wp/v2/expert/1001')));
        self::assertCount(2,Http::recorded(fn($r)=>str_ends_with($r->url(),'/acf/v3/expert/1001')));
        self::assertSame(1001,DB::table('ppb_game_expert_publications')->sole()->wp_expert_id);Http::assertSentCount(4);
    }
    public static function closedGates():array
    {
        return [['wp_expert_rest_base','posts'],['wp_user','  '],['wp_app_password','  '],
            ['wp_site','https://other.invalid'],['wp_user',''],['wp_app_password','']];
    }
    #[DataProvider('closedGates')]
    public function test_closed_publisher_gate_leaves_http_and_publication_table_untouched(string $key,mixed $value):void
    {
        $this->prepare();$this->game(1,0);config(['ppb_line.'.$key=>$value]);
        $this->artisan('ppb:expert-window-publish')->assertSuccessful();Http::assertNothingSent();
        self::assertSame(0,DB::table('ppb_game_expert_publications')->count());
    }
    public static function masterGates():array
    {
        return [['enabled',false],['mode','test'],['provider_id','other'],['channel_id','other'],['wp_publish_enabled',false]];
    }
    #[DataProvider('masterGates')]
    public function test_only_window_command_bypasses_master_gates(string $key,mixed $value):void
    {
        $this->prepare();$this->game(1,0);$this->fake();
        config(['ppb_line.'.$key=>$value]);
        $this->artisan('ppb:expert-window-publish')->assertSuccessful();
        Http::assertSentCount(2);
        $game=\App\Models\PpbGame::findOrFail(1);
        $publisher=app(ExpertPublisher::class);
        self::assertFalse($publisher->enabled());
        $publisher->republishExisting($game);
        Http::assertSentCount(2);
        $this->artisan('ppb:expert-window-publish')->assertSuccessful();
        Http::assertSentCount(4);
    }
    public function test_one_throwing_game_does_not_prevent_the_next_game():void
    {
        $this->prepare();$this->game(1,-1);$this->game(2,0);$this->fake();
        $publisher=new class extends ExpertPublisher {
            public array $visited=[];
            public function publishWindowGame(\App\Models\PpbGame $hint):void
            {
                $this->visited[]=$hint->id;
                if($hint->id===1)throw new \RuntimeException('SYNTHETIC_ERROR_NOT_FOR_OUTPUT');
                parent::publishWindowGame($hint);
            }
        };
        $this->app->instance(ExpertPublisher::class,$publisher);
        self::assertSame(1,Artisan::call('ppb:expert-window-publish'));
        self::assertStringNotContainsString('SYNTHETIC_ERROR_NOT_FOR_OUTPUT',Artisan::output());
        self::assertSame([1,2],$publisher->visited);self::assertSame(2,DB::table('ppb_game_expert_publications')->sole()->game_id);Http::assertSentCount(2);
    }
    public function test_uncertain_game_is_not_retried_or_allowed_to_block_later_games():void
    {
        $this->prepare();$this->game(1,-1);$this->game(2,0);
        Http::swap((new Factory)->preventStrayRequests()->fake(function($r){
            if($r->method()==='POST'&&str_ends_with($r->url(),'/wp/v2/expert'))return $r['title']==='20261212_1'?Http::response([],500):Http::response(['id'=>1002],201);
            return Http::response([],200);
        }));
        $this->artisan('ppb:expert-window-publish')->assertSuccessful();
        self::assertSame('uncertain',DB::table('ppb_game_expert_publications')->where('game_id',1)->value('status'));
        self::assertSame('published',DB::table('ppb_game_expert_publications')->where('game_id',2)->value('status'));
        $this->artisan('ppb:expert-window-publish')->assertSuccessful();
        self::assertCount(1,Http::recorded(fn($r)=>$r->method()==='POST'&&($r['title']??null)==='20261212_1'));Http::assertSentCount(5);
    }
    public function test_next_scheduled_window_retries_failed_known_id_updates_without_a_create():void
    {
        $this->prepare();$this->game(1,0);
        DB::table('ppb_game_expert_publications')->insert(['game_id'=>1,'wp_site'=>'https://csdatw.com','wp_expert_id'=>1001,'status'=>'published']);
        $puts=0;
        Http::swap((new Factory)->preventStrayRequests()->fake(function($r)use(&$puts){
            if($r->method()==='PUT')return Http::response([],++$puts===1?503:200);
            return Http::response([],200);
        }));
        $this->artisan('ppb:expert-window-publish')->assertSuccessful();
        self::assertSame('pending',DB::table('ppb_game_expert_publications')->sole()->status);
        $this->artisan('ppb:expert-window-publish')->assertSuccessful();
        self::assertSame('published',DB::table('ppb_game_expert_publications')->sole()->status);self::assertSame(2,$puts);
        Http::assertNotSent(fn($r)=>$r->method()==='POST'&&str_ends_with($r->url(),'/wp/v2/expert'));
    }

}
