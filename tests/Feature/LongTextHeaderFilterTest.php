<?php
namespace Tests\Feature;

use App\Services\Ppb\Line\LongTextFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LegacyLongTextOracle;
use Tests\TestCase;

class LongTextHeaderFilterTest extends TestCase
{
    public static function prose(): iterable
    {
        yield 'time words in prose'=>['先談談湖人這端，前場比賽與上場時間是用於重現誤刪的觸發詞，這一行是人工組合的回歸探針。'];
        yield 'jersey number'=>['球衣編號23號的球員需要更多支援，這是正常分析內文。'];
        yield 'inline byline characters'=>['這場是文／武雙全的對決，並非作者署名行。'];
        yield 'begins with byline-like prose'=>['文／武雙全只是正文的用詞，不是子乃花的署名。'];
        yield 'inline account'=>['官方推特 @NBA 公布傷兵名單，不可刪除正常分析。'];
        yield 'starts with account'=>['@NBA 公布的資料可供參考，這是正文而非中繼資料。'];
        yield 'plain matchup'=>['費城76人 @ 洛杉磯湖人'];
        yield 'number in narrative'=>['運彩編號335並非這段內文的標頭，句子應保留。'];
        yield 'time label in narrative'=>['分析賽事時間：休息天數與輪替，需要保留這句正文。'];
    }
    #[DataProvider('prose')]
    public function test_prose_survives_every_position_in_the_first_five_nonempty_lines(string $paragraph): void
    {
        $f=new LongTextFormatter;
        for($i=0;$i<5;$i++){
            $text=implode("\n\n",array_merge(array_fill(0,$i,'其他內文'),[$paragraph,'尾段內文']));
            foreach([$f->format($text,'子乃花','運彩編號335｜A@B','12月26日 11:00'),$f->formatStandalone($text,'子乃花')] as $result)
                self::assertStringContainsString(e($paragraph),$result['content']);
        }
    }
    public static function headers(): iterable
    {
        yield ['賽事時間：12月26日 11:00'];
        yield ['  賽事時間:12/26 11:00  '];
        yield ['文／子乃花'];
        yield ['  文／ 子乃花  '];
        yield ['運彩編號335｜ 費城76人@洛杉磯湖人'];
        yield ['運彩編號：335| 費城76人@洛杉磯湖人'];
        yield ['運彩編號—-｜ 丹佛金塊@金州勇士']; // Existing owner-supplied 335 fixture placeholder.
    }
    #[DataProvider('headers')]
    public function test_real_headers_still_drop_only_within_the_existing_five_line_window(string $line): void
    {
        $f=new LongTextFormatter;
        for($i=0;$i<5;$i++){
            $text=implode("\n",array_merge(array_fill(0,$i,'保留內文'),[$line,'尾段內文']));
            self::assertStringNotContainsString(e(trim($line)),$f->formatStandalone($text,'子乃花')['content']);
        }
        $text=implode("\n",array_merge(array_fill(0,5,'保留內文'),[trim($line)]));
        self::assertStringContainsString(e(trim($line)),$f->formatStandalone($text,'子乃花')['content']);
    }
    public function test_reported_fourth_line_trigger_keeps_the_entire_probe_headings_and_recommendation(): void
    {
        // Only title/second heading/trigger words came from the owner. This is NOT version 77's original manuscript.
        $title='運彩分析解盤》NBA聖誕大戰 12/26 費城76人 @ 洛杉磯湖人 By子乃花';
        $heading='東契奇缺陣反催生鐵血防線，湖人無「七」陣容勝率高達八成';
        $paragraph='先談談湖人這端，前場比賽與上場時間是用於重現誤刪的觸發詞，這一行是人工組合的回歸探針。';
        $lines=['第一段小標','第一段測試內文必須保留。',$heading,$paragraph,'第三段小標','第三段測試內文也必須保留。','本場推薦：【測試推薦】'];
        $source=$title."\n\n".implode("\n\n",$lines);$f=new LongTextFormatter;
        self::assertStringNotContainsString(e($paragraph),(new LegacyLongTextOracle)->format($source,'子乃花','賽事','時間')['content']);
        foreach([$f->format($source,'子乃花','運彩編號335｜A@B','12月26日 11:00'),$f->formatStandalone($source,'子乃花')] as $result){
            self::assertSame($title,$result['title']);foreach($lines as $line)self::assertStringContainsString(e($line),$result['content']);
            self::assertStringContainsString('font-size:25px',$result['content']);self::assertStringNotContainsString('<style',$result['content']);
        }
    }
}
