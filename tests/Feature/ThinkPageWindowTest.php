<?php
namespace Tests\Feature;
use App\Services\Ppb\PublicPages\ThinkPageWindow;
use Tests\Support\LegacyThinkPageOracle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
class ThinkPageWindowTest extends TestCase
{
    public static function windows():array
    {
        $out=[];foreach([1,2,9,10,11,14,30,101] as $pages)foreach([0,1,2,5,6,9,10,11,15,30,101,1000000] as $page)$out[]=[(int)$pages,(int)$page,true];
        $out[]=[1,1,false];return $out;
    }
    #[DataProvider('windows')]
    public function test_window_and_navigation_match_actual_pinned_thinkphp_page(int $pages,int $current,bool $hasRows):void
    {
        $window=(new ThinkPageWindow)->build($pages,$current,$hasRows);$actual=[];
        if($window['first']!==null)$actual[]='«';if($window['previous']!==null)$actual[]='‹';
        foreach($window['numbers'] as $n)$actual[]=(string)$n;
        if($window['next']!==null)$actual[]='›';if($window['last']!==null)$actual[]='»';
        self::assertSame(LegacyThinkPageOracle::tokens($pages,$current,$hasRows),$actual);
    }
    public function test_page_one_has_exact_ten_numbers_next_last_and_no_disabled_controls():void
    {
        $window=(new ThinkPageWindow)->build(30,1);
        self::assertSame(range(1,10),$window['numbers']);self::assertNull($window['first']);self::assertNull($window['previous']);
        self::assertSame(2,$window['next']);self::assertSame(30,$window['last']);
    }
    public function test_original_oracle_file_is_unmodified():void
    {
        self::assertSame('ed2e6830f3e9f8a41a418472e0cc79b0a157f6b95752c469e6fda34a4dbebb78',hash_file('sha256',__DIR__.'/../Fixtures/thinkphp-page/Page.class.php'));
    }
}
