<?php
namespace Tests\Feature;
use App\Services\Ppb\PublicPages\AnalystRotation;
use Illuminate\Support\Facades\{DB,Http,Schema};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

class PublicRotationParityTest extends TestCase
{
    use LineBusinessFixture;
    private function prepare():void
    {
        $this->businessDatabase();$this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-13 12:00','Asia/Taipei'));
        Schema::table('ppb_games',fn($t)=>$t->unsignedBigInteger('reviewer_analyst_id')->nullable());
        Schema::table('ppb_analysts',function($t){$t->string('background')->nullable();$t->string('color')->nullable();});
        Schema::create('ppb_evaluation_ratings',function($t){$t->id();$t->string('source_type');$t->integer('source_id');$t->integer('result_state')->nullable();});
        DB::table('ppb_submissions')->delete();DB::table('ppb_assignments')->delete();DB::table('ppb_games')->delete();
    }
    private function game(int $id,string $day='2026-12-13 11:15',int $type=1,?int $number=null,array $extra=[]):void
    {
        DB::table('ppb_games')->insert($extra+['id'=>$id,'game_type'=>$type,'game_number'=>$number??$id,'recommended_at'=>\Carbon\CarbonImmutable::parse($day,'Asia/Taipei')->utc(),'matchup_text'=>'A @ H']);
    }
    private function x(string $html):\DOMXPath{$d=new \DOMDocument;@$d->loadHTML('<?xml encoding="UTF-8">'.$html);return new \DOMXPath($d);}
    private function ids($response):array{return $response->viewData('cards')->pluck('game.id')->all();}
    private function seat(int $id,string $kind,int $slot,string $recommend='',string $analysis='',bool $sub=false):void
    {
        DB::table('ppb_assignments')->insert(['id'=>$id,'game_id'=>1,'kind'=>$kind,'slot_no'=>$slot,'current_analyst_id'=>7,'original_analyst_id'=>$sub?8:7,'status'=>'active']);
        DB::table('ppb_submissions')->insert(['id'=>$id,'assignment_id'=>$id,'game_id'=>1,'submitted_analyst_id'=>7,'kind'=>$kind,'recommend_pick'=>$recommend,'analysis_text'=>$analysis]);
    }
    public function test_t1_t2_t3_t13_source_css_exact_hash_markup_labels_and_unretained_search_form():void
    {
        $this->prepare();$this->game(1);$this->seat(1,'long',1,'https://example.test/article');
        $html=$this->get('/analysts/rotation?match_no=G1&match_date=2026-12-13')->assertOk()->getContent();$x=$this->x($html);
        foreach(['@else','@endif','@if','@foreach','openRating','<h1','<main','aria-label','toggleWin','deleteMatch','toggleSubstitute','data-pick-id','data-substitute','onclick='] as $not)self::assertStringNotContainsString($not,$html);
        self::assertSame('分析師輪值表',$x->query('//title')->item(0)->textContent);self::assertFalse($x->query('//html')->item(0)->hasAttribute('lang'));
        $css=resource_path('views/ppb/public/rotation-old.css');self::assertSame('cf222aff7f1b43951317dfa8c76b8cbc801fffc5fd4b7d69cb4a12d6e3d75bb1',hash_file('sha256',$css));self::assertStringContainsString(file_get_contents($css),$html);
        $labels=[];foreach($x->query('//div[contains(concat(" ",@class," ")," label-box ")]') as $n)$labels[]=trim($n->textContent);
        self::assertSame([...array_fill(0,5,'推薦＋短文'),'BONUS','分析文'],$labels);self::assertSame(1,$x->query('//div[contains(@class,"label-bouns")]')->length);
        self::assertSame(1,$x->query('//form[@class="card search-card"]')->length);self::assertFalse($x->query('//form')->item(0)->hasAttribute('action'));
        foreach(['match_no','match_date'] as $name)self::assertFalse($x->query('//input[@name="'.$name.'"]')->item(0)->hasAttribute('value'));
        self::assertSame(0,$x->query('//input[@name="r"]')->length);self::assertSame('1',$x->query('//input[@name="p"]')->item(0)->getAttribute('value'));
        Http::assertNothingSent();
    }
    public static function chips():array{return [['03:15:00',null,'11','time-11','8888'],['08:30:00','0','16','time-16','8888'],['08:00:00','   ','16','time-16','8888'],['01:00:00','','09','time-16','8888'],['03:00:00','1207','11','time-11','1207']];}
    #[DataProvider('chips')]
    public function test_t4_t10_time_chips_hide_minutes_and_empty_zero_number_is_placeholder(string $utc,?string $number,string $hour,string $class,string $expected):void
    {
        $this->prepare();$this->game(1,extra:['recommended_at'=>'2026-12-13 '.$utc,'notes'=>json_encode(['lottery_no'=>$number])]);
        $x=$this->x($this->get('/analysts/rotation')->assertOk()->getContent());
        foreach(['desktop-header'=>'  ','mobile-header'=>' '] as $header=>$space){$dates=$x->query('//div[@class="'.$header.'"]//span[contains(@class,"date ")]');self::assertSame('12/13(日)'.$space.$hour.'點',trim($dates->item(0)->textContent));self::assertStringContainsString($class,$dates->item(0)->getAttribute('class'));self::assertSame($expected,trim($dates->item(1)->textContent));}
    }
    public static function plays():array{return [[1,'2.5','推 讓分 +2.5'],[1,'+2.5','推 讓分 +2.5'],[1,'abc','推 讓分 abc'],[2,'主','推 不讓分 主'],[3,'小2.5','推 大小分 小2.5'],[4,'特殊玩法','推 特殊玩法'],[5,'自由文字','自由文字'],[null,'','推  '],[0,'1','推  1'],[99,'x','推  x']];}
    #[DataProvider('plays')]
    public function test_t5_no_prediction_fallback_and_exact_play_branches(?int $type,string $value,string $expected):void
    {
        $this->prepare();$this->game(1,extra:['play_type'=>$type,'play_value'=>$value,'notes'=>json_encode(['_ppb_legacy_game_v1'=>true,'legacy_prediction'=>'NO_FALLBACK'])]);
        $html=$this->get('/analysts/rotation')->assertOk()->getContent();self::assertSame($expected,$this->x($html)->query('//div[@class="prediction"]')->item(0)->textContent);self::assertStringNotContainsString('NO_FALLBACK',$html);
    }
    public function test_t6_suffix_before_empty_placeholder_and_safe_long_link_visibility_and_escaping():void
    {
        $this->prepare();$this->game(1,extra:['matchup_text'=>'<script>unsafe</script>','reviewer_analyst_id'=>8]);$this->seat(1,'pick',1,'','',true);$this->seat(2,'pick',2,'推薦','短文',true);$this->seat(3,'bonus',1,'','',true);$this->seat(4,'long',1,'javascript:alert(1)');
        $html=$this->get('/analysts/rotation')->assertOk()->getContent();$x=$this->x($html);$rec=$x->query('//div[contains(@class,"analyst-recommend")]');
        self::assertSame('( 代Synthetic 8 )',trim($rec->item(0)->textContent));self::assertSame('推薦( 代Synthetic 8 )',trim($rec->item(1)->textContent));self::assertSame('(Synthetic 8代)',trim($rec->item(5)->textContent));
        self::assertSame(0,$x->query('//div[@class="note-inline-full"]//a')->length);self::assertSame(3,$x->query('//div[contains(@class,"label-substitute")]')->length);self::assertSame(1,$x->query('//div[@class="mobile-reviewer"]')->length);
        self::assertStringNotContainsString('<script>unsafe</script>',$html);self::assertStringContainsString('&lt;script&gt;unsafe&lt;/script&gt;',$html);
        DB::table('ppb_analysts')->where('id',7)->delete();self::assertCount(6,$this->get('/analysts/rotation')->assertOk()->viewData('cards')[0]['ordered']);Http::assertNothingSent();
    }
    public function test_t7_literal_prefix_intval_and_unknown_prefix_search_is_parameterized():void
    {
        $this->prepare();$this->game(1,'2026-12-13',1,37);$this->game(2,'2026-12-12',1,37);$this->game(3,'2026-12-12',2,1);$this->game(4,'2026-12-12',1,1);
        foreach(['g37'=>[2,1],'G37abc'=>[2,1],'zzz'=>[4,2,3,1],' G37'=>[4,2,3,1],'G'=>[],'0'=>[1],'E1'=>[3],'G1 OR 1=1'=>[4]] as $query=>$ids){$r=$this->get('/analysts/rotation?'.http_build_query(['match_no'=>$query]))->assertOk();self::assertSame($ids,$this->ids($r),$query);}
        self::assertSame(4,DB::table('ppb_games')->count());
    }
    public function test_t8_only_confirmed_calendar_formats_invalid_dates_empty_and_search_and():void
    {
        $this->prepare();$this->game(1,'2026-12-13 00:00',1,37);$this->game(2,'2026-12-13 23:59',2,1);$this->game(3,'2026-12-03',1,37);$this->game(4,'2026-12-14');
        foreach(['2026-12-13'=>[1,2],'2026/12/13'=>[1,2],'20261213'=>[1,2],'2026.12.13'=>[1,2],'2026-12-3'=>[3],'2026-12-14'=>[4],'abc'=>[],'2026-12-13 11:00:00'=>[],'2026-02-30'=>[],'2026:12:13'=>[]] as $query=>$ids){$r=$this->get('/analysts/rotation?'.http_build_query(['match_date'=>$query]))->assertOk();self::assertSame($ids,$this->ids($r),$query);if(!$ids){self::assertSame(0,$r->viewData('pages'));self::assertSame(0,$this->x($r->getContent())->query('//div[@class="pagination-wrap"]/*')->length);}}
        self::assertSame([1],$this->ids($this->get('/analysts/rotation?match_date=2026-12-13&match_no=G37')->assertOk()));
    }
    public static function invalidPages():array{return array_map(fn($q)=>[$q],[['p'=>'0'],['p'=>'0','match_no'=>'G37'],['p'=>'-1'],['p'=>'abc'],['p'=>'1000001'],['r'=>'0'],['r'=>'-5'],['r'=>'abc'],['r'=>'1.5'],['r'=>'101']]);}
    #[DataProvider('invalidPages')]
    public function test_t10_invalid_p_or_r_returns_404_not_a_redirect(array $query):void{$this->prepare();$this->get('/analysts/rotation?'.http_build_query($query))->assertNotFound();}
    public function test_t9_t11_virtual_totals_p_intval_search_pages_and_full_tie_ordering():void
    {
        $this->prepare();foreach(range(1,684) as $id)$this->game($id,$id<=4?'2026-12-13 11:00':'2026-12-12 11:00',1,$id);
        $first=$this->get('/analysts/rotation')->assertOk();self::assertSame(69,$first->viewData('pages'));self::assertSame(684,$first->viewData('total'));self::assertCount(4,$first->viewData('cards'));
        self::assertSame(228,$this->get('/analysts/rotation?r=3')->assertOk()->viewData('pages'));
        foreach(['1.5','01'] as $p)self::assertSame(1,$this->get('/analysts/rotation?p='.$p)->assertOk()->viewData('page'));
        self::assertSame([682,683,684],$this->ids($this->get('/analysts/rotation?p=2&r=3')->assertOk()));self::assertSame([679,680,681],$this->ids($this->get('/analysts/rotation?p=3&r=3')->assertOk()));
        $far=$this->get('/analysts/rotation?p=999')->assertOk();self::assertCount(0,$far->viewData('cards'));self::assertStringContainsString('第 999 頁',$far->getContent());self::assertSame('69',$this->x($far->getContent())->query('//span[@class="current"]')->item(0)->textContent);
        foreach([1,7,69] as $p){$x=$this->x($this->get('/analysts/rotation?p='.$p)->assertOk()->getContent());$numbers=[];foreach($x->query('//div[@class="pagination-wrap"]/div/*[self::span or @class="num"]') as $n)$numbers[]=(int)$n->textContent;self::assertSame($p===1?range(1,10):($p===7?range(3,12):range(60,69)),$numbers);self::assertSame($p===1?0:1,$x->query('//a[@class="prev"]')->length);self::assertSame($p===69?0:1,$x->query('//a[@class="next"]')->length);}
        DB::table('ppb_games')->where('id','<=',11)->update(['game_number'=>37]);$search=$this->get('/analysts/rotation?match_no=G37')->assertOk();self::assertCount(12,$search->viewData('cards')); // includes original #37
        DB::table('ppb_games')->where('id',37)->update(['game_number'=>1000]);$search=$this->get('/analysts/rotation?match_no=G37')->assertOk();self::assertCount(11,$search->viewData('cards'));self::assertSame(2,$search->viewData('pages'));
        self::assertCount(0,$this->get('/analysts/rotation?match_no=G37&p=2')->assertOk()->viewData('cards'));
        DB::table('ppb_games')->where('id','>',100)->delete();DB::table('ppb_games')->where('id','<=',25)->update(['recommended_at'=>'2026-12-13 03:00:00']);self::assertSame(10,$this->get('/analysts/rotation')->assertOk()->viewData('pages'));
        DB::table('ppb_games')->update(['recommended_at'=>'2026-12-12 03:00:00']);$none=$this->get('/analysts/rotation')->assertOk();self::assertCount(0,$none->viewData('cards'));self::assertSame(11,$none->viewData('pages'));self::assertStringNotContainsString('沒有賽事',$none->getContent());Http::assertNothingSent();
    }
    public function test_source_font_resize_script_runs_at_desktop_and_mobile_boundaries():void
    {
        $p=new \Symfony\Component\Process\Process(['node',base_path('tests/Support/rotation-font-test.cjs')],base_path());$p->mustRun();self::assertStringContainsString('640px PASS',$p->getOutput());
    }

}
