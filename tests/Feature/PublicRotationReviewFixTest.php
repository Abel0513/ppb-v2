<?php
namespace Tests\Feature;
use App\Services\Ppb\PublicPages\AnalystRotation;
use App\Services\Ppb\Evaluation\EvaluationSubjects;
use Illuminate\Support\Facades\{DB,Http};
use PHPUnit\Framework\Attributes\DataProvider;

class PublicRotationReviewFixTest extends \Tests\TestCase
{
    use \Tests\Support\RotationFixture;
    public static function suffixes():array{return [
        ['推薦 全場讓分  包裝工-3.5( 代運彩卡特球 )','運彩卡特球',false,'推薦 全場讓分  包裝工-3.5( 代運彩卡特球 )'],
        ['推薦  兩隊是否都進球   是(代運彩勇壯)','運彩勇壯',true,'推薦  兩隊是否都進球   是(運彩勇壯代)'],
        ['推薦( 代舊名 )(舊名代)(代舊名)  ','新名',false,'推薦( 代新名 )'],
        ['推薦','X',false,'推薦( 代X )'],['','X',false,'( 代X )'],['','X',true,'(X代)'],
        ['推 …新世代+1.5',null,false,'推 …新世代+1.5'],['推 …新世代','',false,'推 …新世代'],
        ['推薦(代不是實際代班) ',null,false,'推薦(代不是實際代班) '],
    ];}
    #[DataProvider('suffixes')]
    public function test_a_only_strip_trailing_suffix_when_actual_substitute_exists(string $stored,?string $sub,bool $bonus,string $expected):void
    {self::assertSame($expected,AnalystRotation::recommendation($stored,$sub,$bonus));}
    public function test_a_markup_and_data_recommend_share_the_single_normalized_suffix_without_db_changes():void
    {
        $this->prepare();$this->game(1);$this->seat(1,'pick',1,'推薦( 代Synthetic 8 )( 代Synthetic 8 )','',true);$this->seat(2,'bonus',1,'是(代Synthetic 8)','',true);$this->seat(3,'pick',2,'推 新世代+1.5');
        $before=DB::table('ppb_submissions')->get()->toJson();$x=$this->x($this->get('/analysts/rotation')->assertOk()->getContent());
        foreach([0=>'推薦( 代Synthetic 8 )',1=>'推 新世代+1.5',5=>'是(Synthetic 8代)'] as $index=>$expected){self::assertSame($expected,$x->query('//div[contains(@class,"analyst-recommend")]')->item($index)->textContent);self::assertSame($expected,$x->query('//div[@data-recommend]')->item($index)->getAttribute('data-recommend'));}
        self::assertSame($before,DB::table('ppb_submissions')->get()->toJson());Http::assertNothingSent();
    }
    public function test_b_legacy_mapping_colors_cover_all_seat_kinds_and_both_reviewer_headers_once_per_request():void
    {
        $this->prepare();$this->game(1,extra:['reviewer_analyst_id'=>8]);foreach(['pick','bonus','long'] as $i=>$kind)$this->seat($i+1,$kind,1,'https://example.test/long');
        $subject=\Mockery::mock(EvaluationSubjects::class);$subject->shouldReceive('mappings')->once()->andReturn([15=>7,35=>8]);$this->app->instance(EvaluationSubjects::class,$subject);
        $x=$this->x($this->get('/analysts/rotation')->assertOk()->getContent());
        foreach($x->query('//div[@class="analyst-name" and @data-analyst-name="Synthetic 7"]') as $node){self::assertStringContainsString('background: #dbac5d',$node->getAttribute('style'));self::assertStringContainsString('color: #2B1B0E',$node->getAttribute('style'));}
        self::assertSame(3,$x->query('//div[@class="analyst-name" and @data-analyst-name="Synthetic 7"]')->length);
        foreach(['card-header','mobile-reviewer'] as $cls){$node=$x->query('//div[@class="'.$cls.'"]/span[contains(@style,"border-radius")]')->item(0);self::assertStringContainsString('background: #e6cff2',$node->getAttribute('style'));self::assertStringContainsString('color: #5a3286',$node->getAttribute('style'));}Http::assertNothingSent();
    }
    public function test_b_own_colors_win_and_unmapped_people_retain_default_colors():void
    {
        $this->prepare();$this->game(1,extra:['reviewer_analyst_id'=>8]);$this->seat(1,'pick',1);DB::table('ppb_analysts')->where('id',7)->update(['color'=>'#112233','background'=>'#445566']);
        $subject=\Mockery::mock(EvaluationSubjects::class);$subject->shouldReceive('mappings')->once()->andReturn([15=>7]);$this->app->instance(EvaluationSubjects::class,$subject);
        $x=$this->x($this->get('/analysts/rotation')->assertOk()->getContent());$name=$x->query('//div[@data-analyst-name="Synthetic 7"]')->item(0);self::assertStringContainsString('background: #445566; color: #112233;',$name->getAttribute('style'));
        foreach(['card-header','mobile-reviewer'] as $cls)self::assertStringContainsString('background: #f0f0f0; color: #333;',$x->query('//div[@class="'.$cls.'"]/span[contains(@style,"border-radius")]')->item(0)->getAttribute('style'));
        self::assertStringContainsString('background: #e8f1ff; color: #1e4fa3;',$x->query('//div[@data-analyst-name=""]')->item(0)->getAttribute('style'));Http::assertNothingSent();
    }
    public static function windows():array{return [
        ['r=abc',1,4,0,[['span','current','1']]],['r=0',1,4,0,[['span','current','1']]],['r=-5',1,4,-5,[]],
        ['r=abc&p=2',2,23,0,[['a','prev','‹']]],['r=0&p=3',3,23,0,[['a','prev','‹']]],
        ['r=1000',1,4,1000,[['span','current','1'],['a','num','2'],['a','next','›']]],
        ['r=5',1,4,5,[['span','current','1'],['a','num','2'],['a','num','3'],['a','num','4'],['a','num','5'],['a','num','6'],['a','next','›']]],
        ['r=1.5',1,4,1,null],['p=0&r=0',0,23,0,[['span','current','1']]],['p=-1&r=0',-1,23,0,[['span','current','1']]],
        ['p=2abc&r=5',2,5,5,null],['p=1.5',1,4,10,null],['p=1000001',1000001,0,10,null],['p=99999999',99999999,0,10,null],
    ];}
    #[DataProvider('windows')]
    public function test_c_d_old_intval_limits_raw_r_links_and_pagination_element_sequences(string $query,int $page,int $count,int $size,?array $sequence):void
    {
        $this->prepare();foreach(range(1,27) as $id)$this->game($id,$id<=4?'2026-12-13 11:00':'2026-12-12 11:00');
        $response=$this->get('/analysts/rotation?'.$query)->assertOk();self::assertSame($page,$response->viewData('page'));self::assertSame($size,$response->viewData('size'));self::assertCount($count,$response->viewData('cards'));self::assertStringContainsString('共 27 筆 / 第 '.$page.' 頁',$response->getContent());
        $x=$this->x($response->getContent());$actual=[];foreach($x->query('//div[@class="pagination-wrap"]/div/*') as $n){$actual[]=[$n->nodeName,$n->getAttribute('class'),trim($n->textContent)];if($n->hasAttribute('href')){parse_str(parse_url($n->getAttribute('href'),PHP_URL_QUERY),$link);parse_str($query,$raw);self::assertSame((string)($raw['r']??10),(string)$link['r']);}}
        if($sequence!==null)self::assertSame($sequence,$actual);if($size===0&&$page!==1)self::assertSame(range(5,27),$this->ids($response));Http::assertNothingSent();
    }
    public function test_d_default_r10_is_byte_identical_and_r5_second_page_has_oldest_order_inside_latest_batch():void
    {
        $this->prepare();foreach(range(1,27) as $id)$this->game($id,$id<=4?'2026-12-13 11:00':'2026-12-12 11:00');
        self::assertSame($this->get('/analysts/rotation')->assertOk()->getContent(),$this->get('/analysts/rotation?r=10')->assertOk()->getContent());self::assertSame(range(23,27),$this->ids($this->get('/analysts/rotation?r=5&p=2')->assertOk()));
    }
    public static function legacyPlays():array{return [[null,'','推 兩隊是否進球','推 兩隊是否進球'],[5,'看盤決定','不應使用','看盤決定'],[1,'2.5','不應使用','推 讓分 +2.5'],[0,'','鬍花孟看盤決定','鬍花孟看盤決定'],[null,'',null,'推  '],[null,'','','推  ']];}
    #[DataProvider('legacyPlays')]
    public function test_e_legacy_prediction_is_display_only_and_not_used_for_supported_types(?int $type,string $value,?string $legacy,string $expected):void
    {
        $this->prepare();$this->game(1,extra:['play_type'=>$type,'play_value'=>$value,'notes'=>json_encode(['_ppb_legacy_game_v1'=>true,'legacy_prediction'=>$legacy])]);$before=DB::table('ppb_games')->get()->toJson();
        self::assertSame($expected,$this->x($this->get('/analysts/rotation')->assertOk()->getContent())->query('//div[@class="prediction"]')->item(0)->textContent);self::assertSame($before,DB::table('ppb_games')->get()->toJson());Http::assertNothingSent();
    }
}
