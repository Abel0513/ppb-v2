<?php
namespace Tests\Feature;

use App\Services\Ppb\Line\LongTextFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LongPostBlocks;
use Tests\TestCase;

/** Per-rule cases (tests/Fixtures/longpost/cases.json, built by make_cases.py) + the no-content-lost property. */
class LongPostRulesTest extends TestCase
{
    public static function cases(): iterable
    {
        foreach (json_decode(file_get_contents(__DIR__.'/../Fixtures/longpost/cases.json'), true, 512, JSON_THROW_ON_ERROR) as $c) yield $c['id'] => [$c];
    }

    #[DataProvider('cases')]
    public function test_rule_case(array $c): void
    {
        $f = new LongTextFormatter;
        $r = $f->formatWithReport($c['input'], $c['name'], '運彩編號8888｜ 丹佛金塊 @ 金州勇士', '12月11日 11:00');
        $blocks = LongPostBlocks::of($r['content']);
        $norm = fn (array $a) => array_map(fn ($x) => [$x[0], trim(preg_replace('/\s+/u', ' ', $x[1]))], $a);
        $body = array_values(array_filter($blocks, fn ($x) => !in_array($x[0], ['SIG', 'GAP'], true)));
        $this->assertSame($norm($c['expect']['blocks']), $norm(array_map(fn ($x) => [$x[0], $x[1]], $body)), $c['id'].' '.$c['desc']);
        $this->assertSame($c['expect']['title'], $r['title']);
        $this->assertSame(0, count(array_filter($blocks, fn ($x) => $x[0] === 'GAP')), 'no ppb-long-gap');
        $sig = array_values(array_filter($blocks, fn ($x) => $x[0] === 'SIG'));
        $this->assertCount(1, $sig);
        $this->assertSame($c['name'], $sig[0][2], 'whole analyst name is the pink span');
        $rules = array_column($r['dropped'], 'rule'); $want = $c['expect']['dropped']; sort($rules); sort($want);
        $this->assertSame($want, $rules, 'dropped-line rules');
    }

    public function test_no_content_is_lost_or_invented(): void
    {
        $f = new LongTextFormatter; mt_srand(335);
        $tok = ['本場推薦','：',':','▍','@','文／','文/','賽事時間','編號','~','～','中華民國運動彩券發展協會','—','－','子乃花','　',' ','，','。','abc','運彩分析解盤》','運彩編號','｜','By','11:00','12月11日','#','【','】',"\n","\n","\n","\r\n",'勇士近十場主場七勝三負防守效率聯盟前五攻守兩端都穩定'];
        $ws = fn ($s) => preg_replace('/[\p{Z}\s\x{FEFF}\x{200B}]+/u', '', $s);
        $chars = function ($s) { $a = mb_str_split($s); sort($a, SORT_STRING); return implode('', $a); };
        for ($it = 0; $it < 3000; $it++) {
            $text = ''; for ($i = mt_rand(1, 40); $i > 0; $i--) $text .= $tok[array_rand($tok)];
            $r = $f->formatWithReport($text, '子乃花', 'x', 'y');
            $out = (in_array('title_generated', $r['flags'], true) ? '' : $r['title'])
                .implode('', array_map(fn ($b) => $b[1], array_filter(LongPostBlocks::of($r['content']), fn ($b) => !in_array($b[0], ['SIG', 'GAP'], true))))
                .implode('', array_column($r['dropped'], 'text'));
            $this->assertSame($chars($ws(str_replace("\r", '', $text))), $chars($ws($out)), 'content lost/invented for '.json_encode($text, JSON_UNESCAPED_UNICODE));
        }
    }
}
