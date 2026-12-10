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
    public function test_legacy_inline_styles_and_stable_classes_coexist_without_style_blocks(): void
    {
        $this->businessDatabase();
        $result=app(LongTextFormatter::class)->format("運彩分析解盤》標題\n▍ 第一節\n<strong>短段</strong>\n\n▍ 第二節\n".str_repeat('完整分析內容',10)."\n本場推薦\n大分",'作者 名稱','運彩編號123｜A@B','時間');
        $html=$result['content'];
        self::assertStringContainsString('class="ppb-long-start" style="font-size:16px; font-weight:600; color:#800000; line-height:16px; margin-bottom:10px;"',$html);
        self::assertStringContainsString('class="ppb-long-heading" style="color:#339966;"',$html);
        self::assertStringContainsString('<h4><span style="color:#339966;"><strong>▍ 第一節</strong></span></h4>',$html);
        self::assertStringContainsString('class="ppb-long-recommend" style="font-size:25px; font-weight:600; color:#ff0000; line-height:26px; margin-bottom:10px;"',$html);
        self::assertStringContainsString('class="ppb-long-line" style="line-height:1.5;margin:20px 0;"',$html);
        self::assertStringContainsString('font-weight:700;font-size:1rem;color:#0000ff;',$html);
        self::assertStringContainsString('font-weight:400;font-size:1rem;color:#333;',$html);
        self::assertStringContainsString('class="ppb-long-gap" style="height:1em"',$html);
        self::assertStringContainsString('class="ppb-long-end" style="margin-bottom:23px;"',$html);
        self::assertStringContainsString('style="color:#ff00ff;">作者',$html);
        self::assertStringContainsString('style="color:#0000ff;">名稱',$html);
        self::assertStringContainsString('<br><hr><div class="ppb-long-heading"',$html);
        self::assertStringContainsString('<br><hr><br><div class="ppb-long-recommend"',$html);
        self::assertStringNotContainsString('<style',$html);self::assertStringNotContainsString('&lt;strong&gt;',$html);
        self::assertSame('運彩分析解盤》標題',$result['title']);
    }
    public static function filteredLines(): array
    {
        return [['—排除'],['－排除'],['賽事的時間排除'],['文／排除'],['編號排除'],['客@主排除'],['~中華民國運動彩券發展協會排除']];
    }
    #[DataProvider('filteredLines')]
    public function test_all_legacy_filters_are_restored_without_changing_stored_source(string $line): void
    {
        $this->businessDatabase();$source="運彩分析解盤》標題\n".$line."\n保留段落\n\n下一段";
        $this->sendManuscript(1,true,['text'=>$source])->assertOk();
        self::assertSame($source,DB::table('ppb_submissions')->where('assignment_id',1)->value('analysis_text'));
        $html=app(LongTextFormatter::class)->format($source,'作者','賽事','時間')['content'];
        self::assertStringNotContainsString('排除',$html);self::assertStringContainsString('保留段落',$html);
        self::assertSame(1,substr_count($html,'class="ppb-long-gap"'));
    }
    public function test_first_five_filter_ignores_blank_lines_but_does_not_filter_later_metadata(): void
    {
        $this->businessDatabase();$source="第一行\n第二行\n\n第三行\n第四行\n編號第五行要排除\n編號第六行要保留";
        $html=app(LongTextFormatter::class)->format($source,'作者','賽事','時間')['content'];
        self::assertStringNotContainsString('第五行要排除',$html);self::assertStringContainsString('第六行要保留',$html);
    }
    public function test_early_recommendation_is_red_and_separated_even_before_sixth_line(): void
    {
        $this->businessDatabase();$html=app(LongTextFormatter::class)->format("本場推薦\n大分\n▍ 推薦後的小標",'作者','賽事','時間')['content'];
        // Review explicitly requires every recommendation, including an early one, to be separated/styled.
        self::assertStringContainsString('<br><hr><br><div class="ppb-long-recommend" style="font-size:25px; font-weight:600; color:#ff0000;',$html);
        self::assertSame(2,substr_count($html,'<hr>'));
    }
    public function test_only_blank_edge_lines_are_removed_not_spaces_on_nonempty_lines(): void
    {
        $this->businessDatabase();$source=" \r\n\t\r\n  運彩分析解盤》標題  \r\n\r\n  正文  \r\n \r\n";
        $expected="  運彩分析解盤》標題  \n\n  正文  ";
        self::assertSame($expected,app(LongTextReader::class)->text($source));
        self::assertSame('運彩分析解盤》標題',app(LongTextFormatter::class)->originalTitle($source));
        $html=app(LongTextFormatter::class)->format($source,'作者','賽事','時間')['content'];
        self::assertSame(1,substr_count($html,'class="ppb-long-gap"'));
        self::assertStringContainsString('  正文  ',$html);
    }
    public static function wpRepresentations(): array
    {
        $one='<div class="ppb-long-start"></div><div class="ppb-long-end"></div>';
        return [
            'raw empty rendered marked'=>['',$one,true],
            'raw missing rendered marked'=>[null,$one,true],
            'both unavailable'=>[null,null,true],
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
    public function test_elementor_publication_is_unknown_without_markers_but_rejects_positive_mismatch_evidence($raw,$rendered,bool $valid): void
    {
        $this->businessDatabase();$this->sendManuscript(1,true)->assertOk();
        config(['ppb_line.mode'=>'production','ppb_line.provider_id'=>'200','ppb_line.channel_id'=>'201','ppb_line.production_analyst_ids'=>[7],
            'ppb_line.wp_publish_enabled'=>true,'ppb_line.wp_site'=>'https://csdatw.com','ppb_line.wp_user'=>'synthetic','ppb_line.wp_app_password'=>'synthetic']);
        Http::swap((new Factory)->preventStrayRequests()->fake(fn($r)=>$r->method()==='POST'?Http::response(['post_id'=>123]):Http::response(['id'=>123,'status'=>'publish','author'=>17,'content'=>['raw'=>$raw,'rendered'=>$rendered]])));
        app(LineManuscriptEffects::class)->run(1,'long');app(LineManuscriptEffects::class)->run(1,'long');
        self::assertSame($valid?'published':'uncertain',DB::table('ppb_line_manuscript_states')->where('assignment_id',1)->value('wp_status'));
        self::assertSame($valid?0:1,DB::table('ppb_schedule_events')->where('event','line.publish_content_mismatch')->count());Http::assertSentCount(2);
    }
}
