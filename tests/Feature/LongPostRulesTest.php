<?php
namespace Tests\Feature;
use App\Services\Ppb\Line\LongTextFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LegacyLongTextOracle;
use Tests\TestCase;

/** Owner superseded speculative hardening rules with LLF:745-833; retain every adversarial input. */
class LongPostRulesTest extends TestCase
{
    public static function cases(): iterable
    {
        foreach(json_decode(file_get_contents(__DIR__.'/../Fixtures/longpost/cases.json'),true,512,JSON_THROW_ON_ERROR) as $case)yield $case['id']=>[$case];
    }
    #[DataProvider('cases')]
    public function test_rule_case_matches_source_oracle(array $case): void
    {
        $f=new LongTextFormatter;$oracle=new LegacyLongTextOracle;
        $actual=$f->format($case['input'],$case['name'],'運彩編號8888｜ 丹佛金塊 @ 金州勇士','12月11日 11:00');
        self::assertSame($oracle->format($case['input'],$case['name'],'運彩編號8888｜ 丹佛金塊 @ 金州勇士','12月11日 11:00'),$actual,$case['id']);
        self::assertSame($actual,$f->format($case['input'],$case['name'],'運彩編號8888｜ 丹佛金塊 @ 金州勇士','12月11日 11:00'));
        self::assertStringNotContainsString('<style',$actual['content']);self::assertStringNotContainsString('<script',$actual['content']);
    }
    public function test_random_manuscripts_match_external_legacy_algorithm(): void
    {
        $f=new LongTextFormatter;$oracle=new LegacyLongTextOracle;mt_srand(335);
        $tokens=['本場推薦：','▍','@','文／','賽事時間','編號','~中華民國運動彩券發展協會','—','－','　','句子。','abc','運彩分析解盤》','12/11 A@B By作者','#標籤',"\n","\r\n"];
        for($i=0;$i<3000;$i++){$text='';for($j=mt_rand(1,40);$j>0;$j--)$text.=$tokens[array_rand($tokens)];
            self::assertSame($oracle->format($text,'子乃花','賽事','時間'),$f->format($text,'子乃花','賽事','時間'));
        }
    }
}
