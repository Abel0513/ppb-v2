<?php
namespace Tests\Feature;
use App\Models\PpbAccount;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth,Route};
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** sidebar-spec: navigation only; render with synthetic auth and no database access. */
class SidebarNavigationTest extends TestCase {
 protected function setUp():void {
  parent::setUp();
  config(['ppb_line.liff_ids.analyst'=>'synthetic-workbench']);
 }
 public function test_workbench_uses_the_same_configured_liff_as_the_seventh_help_button():void {
  foreach(['synthetic-workbench','another-workbench'] as $id){
   config(['ppb_line.liff_ids'=>array_fill_keys(['analyst','schedule','upload','longtext','stats'],$id)]);
   [$x,$html]=$this->sidebar();
   $link=$x->query('//nav//a[span="分析師工作台"]');self::assertSame(1,$link->length);
   $message=app(\App\Services\Ppb\Line\LineHelpMenu::class)->message();
   self::assertSame('https://liff.line.me/'.rawurlencode($id),$link->item(0)->getAttribute('href'));
   self::assertSame($message['contents']['body']['contents'][7]['action']['uri'],$link->item(0)->getAttribute('href'));
   self::assertStringNotContainsString('2009944027-WUknN2yS',$html);
  }
 }
 public function test_empty_workbench_liff_hides_only_workbench_without_legacy_fallback():void {
  [$configured]=$this->sidebar();$before=$this->text($configured->query('//nav//a'));
  config(['ppb_line.liff_ids.analyst'=>'','ppb_line.liff_id'=>'synthetic-legacy-fallback']);
  [$x,$html]=$this->sidebar();
  self::assertSame(array_values(array_filter($before,fn($label)=>$label!=='分析師工作台')),$this->text($x->query('//nav//a')));
  self::assertSame(0,$x->query('//nav//a[@target="_blank"]')->length);
  self::assertStringNotContainsString('2009944027-WUknN2yS',$html);
  self::assertStringNotContainsString('synthetic-legacy-fallback',$html);
 }

 private function sidebar(array $permissions=['schedules.view','evaluations.view'],bool $owner=true,bool $active=true,string $route='ppb.games.index'):array {
  $user=Mockery::mock(PpbAccount::class)->makePartial();$user->forceFill(['id'=>71,'name'=>'Synthetic admin','is_active'=>$active]);
  $user->shouldReceive('hasPpbPermission')->andReturnUsing(fn($p)=>in_array($p,$permissions,true));
  $roles=Mockery::mock(BelongsToMany::class);$roles->shouldReceive('where')->with('ppb_roles.code','owner')->andReturnSelf();$roles->shouldReceive('exists')->andReturn($owner);$user->shouldReceive('roles')->andReturn($roles);Auth::guard('ppb')->setUser($user);
  $r=Route::getRoutes()->getByName($route);self::assertNotNull($r);
  $request=Request::create('https://v2.csdatw.xyz/'.$r->uri());$request->setRouteResolver(fn()=>$r);$this->app->instance('request',$request);$this->app['url']->setRequest($request);
  $html=view('ppb.partials.sidebar')->render();$dom=new \DOMDocument;@$dom->loadHTML('<?xml encoding="UTF-8">'.$html);return [new \DOMXPath($dom),$html];
 }
 private function text($nodes):array{return array_map(fn($n)=>trim($n->textContent),iterator_to_array($nodes));}
 public function test_topbar_breadcrumb_matches_the_sidebar_section():void {
  $sections=[
   '首頁'=>['ppb.dashboard','ppb.games.index','ppb.games.show','ppb.games.edit'],
   '排班管理'=>['ppb.schedule.overview','ppb.schedule.articles','ppb.schedule.videos','ppb.schedule.attendance','ppb.analyst-list','ppb.performance','ppb.performance.summary','ppb.evaluations.show'],
   '薪資評級'=>['ppb.rating.index','ppb.rating.salary','ppb.rating.change','ppb.labor.index','ppb.labor.create','ppb.labor.send','ppb.labor.download','ppb.labor.preview'],
   '系統設定'=>['ppb.analysts.index','ppb.analysts.create','ppb.analysts.edit','ppb.accounts.index','ppb.roles.edit'],
   '稿件管理'=>['ppb.manuscripts.index','ppb.manuscripts.show'],
  ];
  foreach($sections as $section=>$routes)foreach($routes as $route){
   [$sidebar]=$this->sidebar(['schedules.view','schedules.manage','evaluations.view'],true,true,$route);
   self::assertContains($section,$this->text($sidebar->query('//nav//span[not(@class)]')),$route);
   self::assertStringContainsString('<span>管理後台</span><span>'.$section.'</span>',view('ppb.partials.topbar')->render(),$route);
  }
 }
 public function test_exact_groups_labels_order_destinations_and_the_only_new_tab_link():void {
  [$x,$html]=$this->sidebar();$groups=[];
  foreach($x->query('//nav/*[self::a or self::div]') as $item)$groups[]=$item->nodeName==='a'?trim($item->lastElementChild->textContent):trim($x->query('./button/span[not(@class)]',$item)->item(0)->textContent);
  self::assertSame(['首頁','排班管理','分析師頁面','薪資評級','分析師工作台','系統設定'],$groups);
  $expected=[['首頁','/admin/games'],['賽事排班總覽','/admin/schedule/overview'],['分析文排班總覽','/admin/schedule/articles'],['影音排班','/admin/schedule/videos'],['出缺勤紀錄表','/admin/schedule/attendance'],['分析師列表','/admin/analyst-list'],['戰績排行榜','/admin/performance'],['分析師輪值表','/analysts/rotation'],['戰績排行榜','/analysts/performance'],['薪資/評級異動','/admin/rating/index'],['分析師薪資','/admin/rating/salary'],['分析師評級異動','/admin/rating/change'],['勞報簽名','/admin/labor-reports'],['分析師工作台','https://liff.line.me/synthetic-workbench'],['帳號管理','/admin/accounts'],['角色與權限','/admin/roles'],['分析師管理','/admin/analysts']];
  $actual=[];foreach($x->query('//nav//a') as $a){$href=$a->getAttribute('href');$actual[]=[trim($a->textContent),str_starts_with($href,'https://liff.line.me/')?$href:parse_url($href,PHP_URL_PATH)];}
  self::assertSame($expected,$actual);$tabs=$x->query('//nav//a[@target="_blank"]');self::assertSame(1,$tabs->length);self::assertSame('分析師工作台',trim($tabs->item(0)->textContent));self::assertSame('noopener noreferrer',$tabs->item(0)->getAttribute('rel'));
  self::assertSame(0,$x->query('//nav//a[contains(@href,"/admin/games/readonly") or contains(@href,"/admin/csda/users")]')->length);
  foreach(['作業管理','報表','CSDA 用戶（唯讀）','賽事排班（唯讀）','薪資與評級','首页'] as $removed)self::assertStringNotContainsString($removed,$html);
  self::assertTrue(Route::has('ppb.games.readonly'));self::assertFalse(Route::has('ppb.csda.users'));
  self::assertSame('App\\Http\\Controllers\\Ppb\\GameController@index',Route::getRoutes()->getByName('ppb.games.index')->getActionName());
  self::assertSame('App\\Http\\Controllers\\Ppb\\PublicAnalystController@rotation',Route::getRoutes()->getByName('ppb.public.rotation')->getActionName());
 }
 public function test_system_submenu_respects_owner_and_schedule_permissions():void {
  foreach([[[],false,true,[]],[['schedules.view'],false,true,['首頁','排班管理','分析師頁面','分析師工作台','系統設定']],[['evaluations.view'],false,true,['薪資評級']],[['accounts.view','accounts.manage'],false,true,[]],[[],true,true,['薪資評級','系統設定']],[[],true,false,[]]] as [$permissions,$owner,$active,$expected]){
   [$x]=$this->sidebar($permissions,$owner,$active);$labels=[];
   foreach($x->query('//nav/*[self::a or self::div]') as $item)$labels[]=$item->nodeName==='a'?trim($item->lastElementChild->textContent):trim($x->query('./button/span[not(@class)]',$item)->item(0)->textContent);
   self::assertSame($expected,$labels);
   $settings = $owner && $active ? ['帳號管理','角色與權限'] : [];
   if (in_array('schedules.view', $permissions, true)) $settings[] = '分析師管理';
   self::assertSame($settings, $this->text($x->query('//div[@data-admin-menu-group="system"]/div[@class="admin-submenu"]/a')));
  }
 }
 public static function activeRoutes():array {
  return [['ppb.labor.index',['勞報簽名']],['ppb.games.index',['首頁']],['ppb.dashboard',['首頁']],['ppb.games.show',['首頁']],['ppb.games.readonly',['首頁']],['ppb.schedule.overview',['賽事排班總覽']],['ppb.schedule.articles',['分析文排班總覽']],['ppb.schedule.videos',['影音排班']],['ppb.schedule.videos.page',['影音排班']],['ppb.schedule.attendance.page',['出缺勤紀錄表']],['ppb.analyst-list.page',['分析師列表']],['ppb.analysts.index',['分析師管理']],['ppb.analysts.create',['分析師管理']],['ppb.analysts.edit',['分析師管理']],['ppb.performance',['戰績排行榜']],['ppb.public.ranking',['戰績排行榜']],['ppb.public.rotation',['分析師輪值表']],['ppb.rating.index',['薪資/評級異動']],['ppb.rating.salary.page',['分析師薪資']],['ppb.rating.change.page',['分析師評級異動']],['ppb.accounts.edit',['帳號管理']],['ppb.roles.index',['角色與權限']],['ppb.line-analysts.index',[]]];
 }
 #[DataProvider('activeRoutes')]
 public function test_active_links_follow_the_current_named_route(string $route,array $expected):void {
  [$x]=$this->sidebar(route:$route);self::assertSame($expected,$this->text($x->query('//nav//a[contains(concat(" ",normalize-space(@class)," ")," active ")]')));
 }
 public function test_labor_link_has_independent_owner_visibility_inside_rating_and_nowhere_in_system():void {
  $salary=['薪資/評級異動','分析師薪資','分析師評級異動'];
  foreach([[['evaluations.view'],true,true,[...$salary,'勞報簽名']],[[],true,true,['勞報簽名']],[['evaluations.view'],false,true,$salary],[[],false,true,[]],[[],true,false,[]]] as [$permissions,$owner,$active,$expected]) {
   [$x]=$this->sidebar($permissions,$owner,$active,'ppb.labor.index');
   self::assertSame($expected,$this->text($x->query('//div[@data-admin-menu-group="rating"]//a')));
   self::assertSame(0,$x->query('//div[@data-admin-menu-group="system"]//a[contains(@href,"/admin/labor-reports")]')->length);
   self::assertSame($owner&&$active?1:0,$x->query('//nav//a[contains(@href,"/admin/labor-reports")]')->length);
   if($owner&&$active)self::assertStringContainsString('<span>管理後台</span><span>薪資評級</span>',view('ppb.partials.topbar')->render());
  }
 }

}
