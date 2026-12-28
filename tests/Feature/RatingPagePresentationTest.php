<?php
namespace Tests\Feature;
use App\Services\Ppb\RatingPagePresenter as Presenter;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
class RatingPagePresentationTest extends TestCase
{
    public function test_supplied_templates_match_verified_hashes_and_css_is_unchanged():void
    {
        foreach(['index'=>['53e44626b479e16092edcf84e3c1006439a4dca15218d4847a828e9395d0cbed',1626],'salary'=>['83e5217e17437d199d141643ac971130a07db236228734a4809e550755785ac4',1024],'rating'=>['0c950171bac8e27a17d2b5c1130b1d8890e399d8e004074cea963755c16fe440',671]] as $name=>[$hash,$lines]){
            $source=file_get_contents(base_path('tests/Fixtures/rating/'.$name.'.tpl'));self::assertSame($hash,hash('sha256',str_replace("\n","\r\n",$source)));self::assertCount($lines,explode("\n",$source));
            preg_match('~<style>(.*?)</style>~s',$source,$a);$view=file_get_contents(resource_path('views/ppb/rating/'.$name.'.blade.php'));preg_match('~<style>(.*?)</style>~s',$view,$b);self::assertSame($a[1],$name==='salary'?str_replace('nth-child(8)','nth-child(7)',$b[1]):$b[1]);
            foreach(['doSearch','resetSearch','escapeHtml','renderShortPickRows','renderLongPickRows','renderAbsenceRows','renderVideoRows'] as $function){
                $start=strpos($source,'function '.$function.'(');if($start===false)continue;
                $extract=static function($text,$start){$end=strpos($text,"\nfunction ",$start+1);if($end===false)$end=strpos($text,'</script>',$start);return rtrim(substr($text,$start,$end-$start));};
                $normalizedView=str_replace("' + (row.gameNoUnverified ? ' title=\"待查證：賽事編號來源\"' : '') + '",'', $view);
                self::assertSame($extract($source,$start),$extract($normalizedView,strpos($normalizedView,'function '.$function.'(')),'Unchanged legacy inline JS: '.$function);
            }
            self::assertStringNotContainsString('rebuildMonthlyRating',$view);self::assertStringNotContainsString('admin-sidebar',$view);self::assertStringContainsString('target="_top"',$view);
        }
    }
    public function test_month_list_current_eight_insert_selected_then_template_omits_current_and_limits_five():void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-01 00:01','Asia/Taipei'));
        $rows=Presenter::months('2026-11');self::assertCount(8,$rows);self::assertSame('2026-12',$rows[0]['value']);self::assertSame('2026年12月',$rows[0]['label']);
        $old=Presenter::months('2025-06');self::assertCount(9,$old);self::assertSame('2025-06',$old[0]['value']);
        $display=collect($old)->reject(fn($r)=>$r['value']===now('Asia/Taipei')->format('Y-m'))->take(5)->pluck('value')->all();self::assertSame(['2025-06','2026-11','2026-10','2026-09','2026-08'],$display);
    }
    public static function changes():array{return [['S','A','升級','change-up'],['B','A','降級','change-down'],['A','A','維持','change-stay'],['-','S','無資料','change-none'],['D','C','無資料','change-none']];}
    #[DataProvider('changes')]
    public function test_verified_rank_order_and_missing_rules(string $next,string $current,string $text,string $class):void{self::assertSame([$text,$class],Presenter::change($next,$current));}
    public function test_old_intval_display_does_not_mutate_null_source_and_loading_failure_are_explicit():void
    {
        $subject=['type'=>'v2','id'=>7,'label'=>'Synthetic'];$cells=['short'=>null,'rating'=>'無資料','next_rating'=>null];$row=Presenter::row($subject,$cells,'2026-11');self::assertSame(0,Presenter::amount($row,'short_analysis'));self::assertSame('-',$row['rank_current']);self::assertNull($cells['short']);
        self::assertSame('載入中...',Presenter::amount(Presenter::row($subject,null,'2026-11'),'short_analysis'));self::assertSame('讀取失敗',Presenter::amount(Presenter::row($subject,['failed'=>true],'2026-11'),'short_analysis'));
    }
    public function test_synthetic_inner_documents_render_original_tables_totals_and_disabled_update():void
    {
        $subject=['type'=>'v2','id'=>7,'label'=>'Synthetic'];$cells=['short'=>100,'late'=>-50,'absent'=>-100,'long'=>400,'video'=>400,'total'=>750,'rating'=>'A','next_rating'=>'S','score_0'=>59,'score_1'=>60,'score_2'=>0];$row=Presenter::row($subject,$cells,'2026-11');
        foreach(['index','salary','rating'] as $page){
            $html=view('ppb.rating.'.$page,['page'=>$page,'currentMonth'=>'2026-11','monthList'=>Presenter::months('2026-11'),'list'=>[$row],'monthHeaders'=>['rank_next'=>'12月評級','rank_current'=>'11月評級','score_current'=>'11月評分','score_prev1'=>'10月評分','score_prev2'=>'9月評分']])->render();
            if($directory=getenv('PPB_TEST_RATING_HTML_DIR'))file_put_contents($directory.'/'.$page.'.html',$html);
            // Render supplied presentation templates only, never controller/source sections 7–8.
            $legacy=file_get_contents(base_path('tests/Fixtures/rating/'.$page.'.tpl'));
            $legacy=preg_replace('/U\([\'"].*?[\'"]\)/', "'/synthetic'", $legacy);
            $currentMonth='2026-11';$monthList=Presenter::months($currentMonth);$list=[$row];
            $monthHeaders=['rank_next'=>'12月評級','rank_current'=>'11月評級','score_current'=>'11月評分','score_prev1'=>'10月評分','score_prev2'=>'9月評分'];
            ob_start();eval('?>'.$legacy);$original=ob_get_clean();
            $structure=static function($document)use($page){$d=new \DOMDocument;@$d->loadHTML($document);$xp=new \DOMXPath($d);
                // Compare the original analyst table after checking the new category navigation separately.
                if($page==='salary'&&$xp->query('//dialog[@id="salaryOtherDialog"]')->length){
                    self::assertSame(4, $xp->query('//div[@class="payroll"]//nav/a')->length);
                    self::assertSame(1, $xp->query('//div[@class="payroll"]//nav/a[@aria-current="page"]')->length);
                    foreach(iterator_to_array($xp->query('//div[@class="payroll"]|//style[contains(text(),".payroll{")]|//dialog[@id="salaryOtherDialog"]|//style[contains(text(),"#salaryOtherDialog")]|//meta[@name="csrf-token"]|//table[contains(@class,"salary-table")]//tr/*[position()=7]')) as $n)$n->parentNode->removeChild($n);
                }
                return array_map(fn($n)=>$n->getNodePath(),iterator_to_array($xp->query('//body//*[not(self::script) and not(ancestor::script)]')));};
            self::assertSame($structure($original),$structure($html),'Original body elements must stay in the same order.');
            $dom=new \DOMDocument;@$dom->loadHTML($html);$x=new \DOMXPath($dom);self::assertSame(0,$x->query('//aside')->length);self::assertSame(1,$x->query('//a[@target="_top"]')->length);self::assertStringNotContainsString('月評鑑與薪酬',$html);self::assertStringNotContainsString('>作業<',$html);
            if($page!=='rating'){self::assertSame(1,$x->query('//tfoot')->length);self::assertStringContainsString('amount-negative',$html);if($page==='index')self::assertSame(6,$x->query('//tfoot//td[@class="total-empty"]')->length);}
            else self::assertSame(0,$x->query('//tfoot')->length);
            if($page!=='salary'){self::assertSame(1,$x->query('//button[@id="updateLatestRatingBtn" and not(@disabled)]')->length);self::assertSame(1,$x->query('//span[contains(@class,"score-low")]')->length);self::assertStringContainsString('change-up',$html);}
        }
    }
    public function test_initial_html_all_pending_cells_and_totals_match_progressive_states():void
    {
        foreach([null,['failed'=>true]] as $cells)foreach(['index','salary','rating'] as $page){
            $row=Presenter::row(['type'=>'v2','id'=>7,'label'=>'Synthetic'],$cells,'2026-11');$expected=$cells?'讀取失敗':'載入中...';
            $html=view('ppb.rating.'.$page,['page'=>$page,'currentMonth'=>'2026-11','monthList'=>Presenter::months('2026-11'),'list'=>[$row],'monthHeaders'=>array_fill_keys(['rank_next','rank_current','score_current','score_prev1','score_prev2'],'Synthetic')])->render();
            $d=new \DOMDocument;@$d->loadHTML($html);$x=new \DOMXPath($d);
            foreach($x->query('//tbody[@id="tableBody"]/tr/td[position()>1]') as $i=>$td)self::assertSame($page==='salary'&&$i===5?'0':$expected,trim($td->textContent));
            if($page!=='rating')foreach($x->query('//tfoot/tr/td[position()>1 and position()<='.($page==='salary'?8:7).']') as $i=>$td)self::assertSame($page==='salary'&&$i===5?'0':$expected,trim($td->textContent));
            self::assertStringNotContainsString('rel="icon"',$html);
        }
    }

}
