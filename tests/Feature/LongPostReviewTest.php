<?php
namespace Tests\Feature;

use App\Services\Ppb\Line\{LongTextFormatter,LongTextReader,LineManuscriptEffects};
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\{DB,Http};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

class LongPostReviewTest extends TestCase
{
    use LineBusinessFixture;
    public function test_legacy_inline_styles_are_literal_without_style_blocks(): void
    {
        $source="運彩分析解盤》標題\n文／作者\n第一行\n第二行\n第三行\n第四行\n第五行\n第六行\n段落▍ 小標\n本場推薦：\n大分";
        $formatter=app(LongTextFormatter::class);$result=$formatter->format($source,'作者','運彩編號123｜&thinsp;A&thinsp;@&thinsp;B','12月31日 23:00');
        self::assertSame((new \Tests\Support\LegacyLongTextOracle)->format($source,'作者','運彩編號123｜&thinsp;A&thinsp;@&thinsp;B','12月31日 23:00'),$result);
        foreach(["font-family:'Noto Sans TC', sans-serif",'color:#339966','color:#ff0000','font-size:25px','line-height:1.5; margin:20px 0;','background:#ff00ff'] as $style)self::assertStringContainsString($style,$result['content']);
        self::assertStringNotContainsString('<style',$result['content']);self::assertStringNotContainsString('ppb-long-gap',$result['content']);
    }
    public static function filteredLines(): array
    {
        return [['────',true],['運彩編號12｜ A@B',true],['賽事時間：12/31 23:00',true],['文／測試作者',true],['A@B',true],['By Author',false]];
    }
    #[DataProvider('filteredLines')]
    public function test_llf_755_filters_only_the_legacy_five_line_conditions(string $line,bool $drop): void
    {
        $this->businessDatabase();$source="運彩分析解盤》標題\n".$line."\n保留段落\n\n下一段";
        $this->sendManuscript(1,true,['text'=>$source])->assertOk();self::assertSame($source,DB::table('ppb_submissions')->where('assignment_id',1)->value('analysis_text'));
        $html=app(LongTextFormatter::class)->format($source,'作者','賽事','時間')['content'];
        if($drop)self::assertStringNotContainsString($line,$html);else self::assertStringContainsString($line,$html);
    }
    public function test_index_four_metadata_drops_and_index_five_is_preserved(): void
    {
        $html=app(LongTextFormatter::class)->format("第一行\n第二行\n第三行\n第四行\n編號第五行要排除\n編號第六行要保留",'作者','賽事','時間')['content'];
        self::assertStringNotContainsString('第五行要排除',$html);self::assertStringContainsString('第六行要保留',$html);
    }
    public function test_recommendation_before_index_six_does_not_switch_mode(): void
    {
        $f=app(LongTextFormatter::class);$early=$f->format("本場推薦：\n大分",'作者','賽事','時間')['content'];
        self::assertStringNotContainsString('font-size:25px',$early);
        $late=$f->format("一\n二\n三\n四\n五\n六\n本場推薦：\n大分",'作者','賽事','時間')['content'];
        self::assertSame(2,substr_count($late,'font-size:25px'));self::assertStringContainsString('<br /><hr /><br />',$late);
    }
    public function test_reader_keeps_inner_blanks_but_title_protection_only_reads_first_line(): void
    {
        $this->businessDatabase();$source=" \r\n\t\r\n  運彩分析解盤》標題  \r\n\r\n  正文  \r\n \r\n";
        self::assertSame("  運彩分析解盤》標題  \n\n  正文  ",app(LongTextReader::class)->text($source));
        self::assertNull(app(LongTextFormatter::class)->originalTitle($source));
    }
    public static function legacyBytePrefixes(): array
    {
        return [['— 引文'],['－ 清單'],['▍ 小標'],['────']];
    }
    #[DataProvider('legacyBytePrefixes')]
    public function test_d16_preserves_llf_769_byte_wise_filter_without_u(string $line): void
    {
        $formatter=app(LongTextFormatter::class);
        self::assertSame(1,preg_match('/^[—－]/',$line));
        self::assertSame($formatter->format('','作者','賽事','時間')['content'],$formatter->format($line,'作者','賽事','時間')['content']);
    }

    public function test_html_escaping_does_not_change_the_legacy_ascii_heading_classification():void
    {
        $text="Boston's late-season pitching remains steady";$f=app(LongTextFormatter::class);$html=$f->format($text,'作者','賽事','時間')['content'];
        self::assertGreaterThan(29,mb_strlen($text));self::assertStringContainsString('font-weight:700 !important;font-size:1rem; color:#0000ff !important;',$html);
        self::assertStringContainsString(e($text),$html);self::assertSame((new \Tests\Support\LegacyLongTextOracle)->format($text,'作者','賽事','時間'),$f->format($text,'作者','賽事','時間'));
    }
    public static function wpRepresentations(): array
    {
        $one='<div class="ppb-long-start"></div><div class="ppb-long-end"></div>';
        return [
            'raw empty rendered marked'=>['',$one,true],
            'raw missing rendered marked'=>[null,$one,true],
            'both unavailable'=>[null,null,false],
            'blank'=>[' ', '',false],
            'unreplaced template'=>['{{content}}',$one,false],
            'elementor without markers'=>['','<div class="elementor">Article</div>',true],
            'raw without markers'=>['<p>Elementor storage</p>',null,true],
            'rendered duplicate'=>['',$one.$one,false],
            'raw duplicate'=>[$one.$one,$one,false],
            'rendered CSS'=>['',$one.'yl-post-card { color:red }',false],
            'raw CSS'=>[$one.'yl-post-card { color:red }',null,false],
            'template stylesheet'=>['','<style>.yl-post-card {color:red}</style>'.$one,true],
            'duplicate cards'=>['','<div class="yl-post-card"></div><div class="yl-post-card"></div>',false],
        ];
    }
    #[DataProvider('wpRepresentations')]
    public function test_structurally_valid_markup_alone_cannot_prove_publication($raw,$rendered,bool $valid): void
    {
        $this->businessDatabase();$this->sendManuscript(1,true)->assertOk();
        config(['ppb_line.mode'=>'production','ppb_line.provider_id'=>'200','ppb_line.channel_id'=>'201','ppb_line.production_analyst_ids'=>[7],
            'ppb_line.wp_publish_enabled'=>true,'ppb_line.wp_site'=>'https://csdatw.com','ppb_line.wp_user'=>'synthetic','ppb_line.wp_app_password'=>'synthetic']);
        Http::swap((new Factory)->preventStrayRequests()->fake(fn($r)=>$r->method()==='POST'?Http::response(['post_id'=>123]):Http::response(['id'=>123,'status'=>'publish','author'=>17,'content'=>['raw'=>$raw,'rendered'=>$rendered]])));
        app(LineManuscriptEffects::class)->run(1,'long');app(LineManuscriptEffects::class)->run(1,'long');
        self::assertSame($valid,app(LongTextFormatter::class)->validPublishedContent($raw,$rendered));
        self::assertSame('uncertain',DB::table('ppb_line_manuscript_states')->where('assignment_id',1)->value('wp_status'));
        self::assertSame(1,DB::table('ppb_schedule_events')->where('event','line.publish_content_mismatch')->count());Http::assertSentCount(2);
    }
}
