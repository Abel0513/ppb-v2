<?php
namespace Tests\Feature;

use Illuminate\Support\Facades\{DB,Http,Storage};
use Tests\Support\LineAdminFixture;
use Tests\TestCase;

class AnalystListDialogsTest extends TestCase
{
    use LineAdminFixture;
    private const URL='https://v2.csdatw.xyz/admin/analysts';
    protected function setUp(): void
    {
        parent::setUp();$this->database();$this->staff();Storage::fake('labor_private');Http::preventStrayRequests();Http::fake();
        (require database_path('migrations/2026_12_28_000040_add_analyst_schedule_tags.php'))->up();
        DB::statement('ALTER TABLE ppb_analysts ADD COLUMN internal_notes TEXT');
        DB::statement('ALTER TABLE ppb_analysts ADD COLUMN wp_photo INTEGER');
        DB::table('ppb_analysts')->where('id',7)->update(['name'=>'元']);
        DB::table('ppb_analysts')->where('id',8)->update(['name'=>'子乃花']);
        (require database_path('migrations/2026_12_26_000036_create_ppb_analyst_labor_details.php'))->up();
    }
    private function xpath(string $html): \DOMXPath
    {
        $dom=new \DOMDocument;@$dom->loadHTML('<?xml encoding="UTF-8">'.$html);return new \DOMXPath($dom);
    }
    public function test_labor_dialog_has_a_shared_host_outside_line_dialog_styles_on_every_tab(): void
    {
        (require database_path('migrations/2026_12_29_000041_create_ppb_staff_payroll.php'))->up();
        foreach (['admin'=>'陳慧娟','temporary'=>'林秀英'] as $category=>$name) {
            DB::table('ppb_staff')->insert(compact('category','name')+['first_month'=>'2026-11']);
        }
        foreach (['analyst','admin','temporary'] as $tab) {
            $html=$this->get(self::URL.'?category='.$tab)->assertOk()->assertSee('data-analyst-labor', false)->getContent();
            if ($dir=getenv('LABOR_LAYOUT_DIR')) file_put_contents($dir.'/'.$tab.'.html',$html);
            $x=$this->xpath($html);
            self::assertCount(1,$x->query('//div[contains(@class,"analyst-dialog-host")]/dialog[@id="analystLaborDialog"]//div[@class="analyst-labor-grid"]'),$tab);
            self::assertCount(0,$x->query('//*[contains(@class,"line-admin")]//dialog[@id="analystLaborDialog"]'),$tab);
        }
    }

    public function test_list_toggle_updates_only_visibility_and_matches_both_profile_forms(): void
    {
        $url = self::URL.'/7';
        $switch = '//tr[td[1]="#7"]/td[4]/input[@role="switch"]';
        $profile = fn () => (array) DB::table('ppb_analysts')->find(7);
        $before = $profile();
        DB::table('ppb_analyst_tag_links')->insert(['analyst_id'=>7,'tag_id'=>3]);
        $slots = DB::table('ppb_assignments')->orderBy('id')->get()->toJson();
        $page = $this->xpath($this->get(self::URL)->assertOk()->getContent());
        self::assertCount(1, $page->query($switch.'[@checked and @data-schedule-url and not(@disabled)]'));
        $endpoint = $page->evaluate('string('.$switch.'/@data-schedule-url)');
        $this->patchJson('https://v2.csdatw.xyz'.$endpoint, [
            'schedule_visible'=>false, 'status'=>'inactive', 'name'=>'不得改名', 'schedule_tags'=>[1],
        ])->assertOk()->assertExactJson(['schedule_visible'=>false]);
        self::assertSame(array_replace($before, ['schedule_visible'=>0]), $profile());
        $this->assertDatabaseHas('ppb_analyst_tag_links', ['analyst_id'=>7,'tag_id'=>3]);
        $this->assertDatabaseCount('ppb_analyst_tag_links', 1);
        self::assertSame($slots, DB::table('ppb_assignments')->orderBy('id')->get()->toJson());
        foreach (['', '?modal=1'] as $query) {
            $form = $this->xpath($this->get($url.'/edit'.$query)->assertOk()->getContent());
            self::assertCount(1, $form->query('//input[@role="switch" and not(@checked)]'));
            self::assertCount(1, $form->query('//select[@name="status"]/option[@value="active" and @selected]'));
        }
        $this->staff(owner:false);
        $list = $this->xpath($this->get(self::URL)->assertOk()->getContent());
        self::assertCount(1, $list->query($switch.'[not(@checked) and @data-schedule-url]'));
        $this->put($url, ['name'=>$before['name'], 'status'=>'active','user_type'=>0,
            'schedule_visible'=>'1','schedule_tags'=>[3],'modal'=>1])->assertOk();
        $list = $this->xpath($this->get(self::URL)->assertOk()->getContent());
        self::assertCount(1, $list->query($switch.'[@checked]'));
        $this->patchJson($url.'/schedule-visibility', ['schedule_visible'=>0])->assertOk();
        $this->patchJson($url.'/schedule-visibility', ['schedule_visible'=>1])->assertOk();
        $this->patchJson($url.'/schedule-visibility', ['schedule_visible'=>2])->assertUnprocessable();
        $this->assertDatabaseHas('ppb_analysts', ['id'=>7,'schedule_visible'=>1]);
        Http::assertNothingSent();
    }

    public function test_viewers_cannot_toggle_and_inactive_filter_still_uses_status(): void
    {
        DB::table('ppb_analysts')->where('id', 7)->update(['status'=>'inactive']);
        DB::table('ppb_analysts')->where('id', 8)->update(['schedule_visible'=>0]);
        $list = $this->get(self::URL.'?filter=inactive')->assertOk()->assertSeeText('停用');
        $x = $this->xpath($list->getContent());
        self::assertCount(1, $x->query('//tr[td[1]="#7"]/td[4]/input[@checked]'));
        self::assertCount(0, $x->query('//tr[td[1]="#8"]'));
        $this->staff(manage:false, owner:false);
        $list = $this->get(self::URL)->assertOk()->assertDontSee('data-schedule-url');
        $x = $this->xpath($list->getContent());
        self::assertCount(1, $x->query('//tr[td[1]="#8"]/td[4]/input[@disabled and not(@checked)]'));
        $this->patchJson(self::URL.'/8/schedule-visibility', ['schedule_visible'=>true])->assertForbidden();
        $this->assertDatabaseHas('ppb_analysts', ['id'=>8,'schedule_visible'=>0]);
    }

    public function test_each_owner_row_opens_its_own_labor_data_and_edit_dialog_without_navigation(): void
    {
        $html=$this->get(self::URL)->assertOk()->getContent();$x=$this->xpath($html);
        foreach ([7,8] as $id) {
            $button=$x->query('//tr[td[1]="#'.$id.'"]/td[5]//button[@data-analyst-labor]')->item(0);
            self::assertNotNull($button);self::assertSame(self::URL.'/'.$id.'/labor-details',$button->getAttribute('data-read-url'));
            self::assertSame(self::URL.'/'.$id.'/labor-details',$button->getAttribute('data-save-url'));
            foreach (['front','back'] as $side) self::assertSame(self::URL.'/'.$id.'/labor-details/images/'.$side,$button->getAttribute('data-'.$side.'-url'));
            self::assertSame(1,$x->query('//tr[td[1]="#'.$id.'"]//button[@data-analyst-edit="'.self::URL.'/'.$id.'/edit?modal=1"]')->length);
        }
        foreach ([7=>'元',8=>'子乃花'] as $id=>$name) {
            $fields=['name'=>$name,'phone'=>(string)$id,'identity_number'=>'','registered_address'=>'','mailing_address'=>'','account'=>'','payment_method'=>'','nationality'=>''];
            $this->post(self::URL.'/'.$id.'/labor-details',$fields,['Accept'=>'application/json'])->assertOk();
            $this->getJson(self::URL.'/'.$id.'/labor-details')->assertOk()->assertJsonPath('details.name',$name)->assertJsonPath('details.phone',(string)$id);
        }
        self::assertSame(0,$x->query('//a[contains(@href,"/edit")]')->length);
        self::assertSame(1,$x->query('//dialog[@id="analystLaborDialog"]')->length);
        self::assertSame(1,$x->query('//dialog[@id="analystEditDialog"]')->length);
        self::assertSame(1,$x->query('//button[@id="analystEditDismiss"]')->length);
        $this->get(self::URL.'/7/edit')->assertOk()->assertDontSee('analystLaborOpen')->assertDontSee('analystLaborDialog');Http::assertNothingSent();
    }
    public function test_modal_uses_same_fields_rules_and_updates_with_no_standalone_redirect(): void
    {
        $standalone=$this->xpath($this->get(self::URL.'/7/edit')->assertOk()->getContent());
        $modal=$this->get(self::URL.'/7/edit?modal=1')->assertOk()->assertSee('analyst-profile-pair')->assertSee('analyst-profile-actions')->assertDontSee('admin-sidebar')->assertDontSee('analystLaborDialog');
        $x=$this->xpath($modal->getContent());
        $fields=static function(\DOMXPath $x): array {$names=[];foreach($x->query('//form[@class="analyst-profile-form"]//*[self::input or self::select or self::textarea][@name and @name!="modal"]') as $e)$names[]=$e->getAttribute('name');return $names;};
        self::assertSame($fields($standalone),$fields($x));
        foreach (['color'=>'background','wp_photo'=>'author_id','rating_level'=>'analyst_level'] as $a=>$b)
            self::assertSame(1,$x->query('//div[@class="analyst-profile-pair"][.//*[@id="'.$a.'"] and .//*[@id="'.$b.'"]]')->length);
        $this->put(self::URL.'/7',['modal'=>1,'name'=>'元（更新）','status'=>'active','user_type'=>0,'color'=>'#FFFFFF','background'=>'#3730A3','wp_photo'=>123,'author_id'=>456,'rating_level'=>3,'analyst_level'=>1,'internal_notes'=>'保留備註'])
            ->assertOk()->assertSee('ppb-analyst-edit-saved')->assertDontSee('analystLabor');
        $this->assertDatabaseHas('ppb_analysts',['id'=>7,'name'=>'元（更新）','wp_photo'=>123,'author_id'=>456,'internal_notes'=>'保留備註']);
        $this->get(self::URL)->assertSee('元（更新）');
        $this->putJson(self::URL.'/7',['modal'=>1,'name'=>'','status'=>'active','user_type'=>0])->assertUnprocessable()->assertJsonValidationErrors('name');
        $this->assertDatabaseHas('ppb_analysts',['id'=>7,'name'=>'元（更新）']);
        $this->put(self::URL.'/7',['name'=>'元','status'=>'active','user_type'=>0])->assertRedirect(self::URL);Http::assertNothingSent();
    }
    public function test_validation_stays_in_modal_with_values_and_cancel_is_not_a_save(): void
    {
        $this->from(self::URL.'/7/edit?modal=1')->put(self::URL.'/7',['modal'=>1,'name'=>'','status'=>'active','user_type'=>0,'internal_notes'=>'未儲存備註'])->assertRedirect(self::URL.'/7/edit?modal=1')->assertSessionHasErrors('name');
        $this->get(self::URL.'/7/edit?modal=1')->assertOk()->assertSee('未儲存備註')->assertSee('analystEditCancel');
        $this->assertDatabaseHas('ppb_analysts',['id'=>7,'name'=>'元','internal_notes'=>null]);Http::assertNothingSent();
    }
    public function test_nonowner_can_edit_if_authorized_but_never_sees_or_calls_labor_controls(): void
    {
        $this->staff(owner:false);
        $this->get(self::URL)->assertOk()->assertSee('data-analyst-edit')->assertDontSee('data-analyst-labor')->assertDontSee('analystLaborDialog');
        $this->get(self::URL.'/7/edit?modal=1')->assertOk();
        $this->getJson(self::URL.'/7/labor-details')->assertForbidden();$this->postJson(self::URL.'/7/labor-details',[])->assertForbidden();
        $this->get(self::URL.'/7/labor-details/images/front')->assertForbidden();$this->get(self::URL.'/7/labor-details/images/back')->assertForbidden();
        $this->staff(manage:false,owner:false);
        $this->get(self::URL)->assertOk()->assertDontSee('data-analyst-edit')->assertDontSee('analystEditDialog');
        $this->get(self::URL.'/7/edit?modal=1')->assertForbidden();
        $this->put(self::URL.'/7',['modal'=>1,'name'=>'不應寫入','status'=>'active','user_type'=>0])->assertForbidden();
        $this->assertDatabaseHas('ppb_analysts',['id'=>7,'name'=>'元']);Http::assertNothingSent();
    }
    public function test_list_labor_javascript_routes_each_row_and_rejects_old_responses(): void
    {
        $p=new \Symfony\Component\Process\Process(['node',base_path('tests/Support/analyst-labor-list-test.cjs')],base_path());
        $p->mustRun();self::assertStringContainsString('PASS',$p->getOutput());
    }

    public function test_overview_hides_line_id_column_and_keeps_bindings_and_profile_fields_unchanged(): void
    {
        $before=DB::table('ppb_line_bindings')->orderBy('id')->get()->toJson();
        $html=$this->get(self::URL)->assertOk()->getContent();$x=$this->xpath($html);
        $headers=[];foreach($x->query('//table[@id="analystBindingTable"]/thead/tr/th') as $th)$headers[]=$th->textContent;
        self::assertSame(['ID','姓名','身份','賽事排班顯示','資料操作','LINE 顯示名稱','綁定狀態','LINE 操作'],$headers);
        foreach($x->query('//table[@id="analystBindingTable"]/tbody/tr') as $tr) self::assertSame(8,$tr->getElementsByTagName('td')->length);
        foreach (['','?modal=1'] as $query) {
            $form=$this->xpath($this->get(self::URL.'/7/edit'.$query)->assertOk()->getContent());
            self::assertSame(0,$form->query('//input[@name="line_id"] | //input[@name="line_name"]')->length);
        }
        self::assertSame($before,DB::table('ppb_line_bindings')->orderBy('id')->get()->toJson());Http::assertNothingSent();
    }

}
