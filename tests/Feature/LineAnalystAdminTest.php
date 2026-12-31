<?php
namespace Tests\Feature;
use App\Models\PpbAnalyst;
use App\Services\Ppb\Line\{LineBindingAdmin,LineBindings,LinePendingContacts,LinePolicy};
use App\Support\Ppb\MaskedLineId;
use Illuminate\Support\Facades\{DB,Schema,Http,Route};
use Tests\Support\LineAdminFixture;
use Tests\TestCase;
class LineAnalystAdminTest extends TestCase
{
    use LineAdminFixture;
    private const URL='https://v2.csdatw.xyz/admin/line-analysts';
    private const INDEX='https://v2.csdatw.xyz/admin/analysts';
    public function test_analyst_directory_keeps_search_and_binding_table_without_the_top_hints(): void
    {
        $this->database();
        $this->staff();

        $this->get(self::INDEX.'?q=Synthetic%207')->assertOk()
            ->assertDontSeeText('分析師身分與登入帳號分開管理')
            ->assertDontSeeText('分析師請先私訊官方帳號，再由此頁綁定既有分析師')
            ->assertSee('<h1 class="heading">人員管理</h1>', false)
            ->assertDontSeeText('分析師綁定總覽')
            ->assertSeeInOrder(['<div class="card">', '<nav class="staff-tabs"', '<div class="toolbar">'], false)
            ->assertSeeTextInOrder(['分析師', '行政人員', '臨時人員', '姓名搜尋', '綁定狀態', 'Synthetic 7'])
            ->assertViewHas('analysts', fn ($rows) => $rows->total() === 1 && $rows->first()['id'] === 7);
    }

    public function test_directory_hides_optional_columns_but_still_searches_display_names(): void
    {
        $this->database();
        DB::table('ppb_analysts')->where('id', 7)->update(['display_name' => 'Hidden alias']);

        foreach ([true, false] as $owner) {
            $this->staff(owner: $owner);
            $columns = $owner ? 8 : 5;
            $response = $this->get(self::INDEX.'?q=Hidden')->assertOk()
                ->assertSeeText('Synthetic 7')->assertDontSeeText('Hidden alias')
                ->assertSee('<th>身份</th>', false)
                ->assertDontSeeText('對外顯示')->assertDontSeeText('後台帳號（選用）');

            $document = new \DOMDocument();
            $document->loadHTML($response->getContent(), LIBXML_NOERROR);
            $xpath = new \DOMXPath($document);
            $headers = $xpath->query('(//table)[1]/thead/tr/th');
            self::assertSame($columns, $headers->length);
            self::assertSame('賽事排班顯示', $headers->item(3)->textContent);
            self::assertSame('編輯', $headers->item(4)->textContent);
            if ($owner) self::assertSame('LINE 顯示名稱', $headers->item(5)->textContent);
            self::assertSame($columns, $xpath->query('(//table)[1]/tbody/tr[1]/td')->length);

            $this->get(self::INDEX.'?q=NoSuchAnalyst')->assertOk()
                ->assertSee('<td colspan="'.$columns.'" class="empty">目前尚無分析師資料', false);
        }
    }

    public function test_binding_dialog_and_pending_card_share_contacts_without_inline_row_forms(): void
    {
        $this->database();
        $this->staff();
        $this->get(self::INDEX)->assertOk()
            ->assertSeeText('目前沒有待綁定 LINE，請先私訊官方帳號')
            ->assertDontSee('name="contact_id"', false);

        $contact = $this->contact();
        $version = app(LinePendingContacts::class)->version($contact);
        $response = $this->get(self::INDEX)->assertOk()
            ->assertDontSee('formal_name')->assertDontSeeText('正式姓名')
            ->assertSee('data-version="'.$version.'"', false)
            ->assertSee('data-bind="'.self::URL.'/contacts/1/bind"', false)
            ->assertSee('action="'.self::URL.'/contacts/1/bind"', false)
            ->assertSee('name="revision_token" value="'.$version.'"', false)
            ->assertSee('data-revision="'.$this->revision(8).'"', false)
            ->assertSee('form="line-unbind-8"', false);

        $document = new \DOMDocument();
        $document->loadHTML($response->getContent(), LIBXML_NOERROR);
        $xpath = new \DOMXPath($document);
        self::assertSame(0, $xpath->query('(//table)[1]//form | (//table)[1]//select')->length);
        self::assertSame(1, $xpath->query('//dialog//select[@name="contact_id"]')->length);
        self::assertSame(1, $xpath->query('(//table)[2]//select[@name="analyst_id"]')->length);
        foreach ([7 => ['綁定', '勞報資料'], 8 => ['換綁', '解除綁定', '勞報資料']] as $id => $expected) {
            $buttons = $xpath->query("//tr[td[1]='#$id']/td[last()]//button");
            self::assertSame($expected, array_map(fn ($button) => trim($button->textContent), iterator_to_array($buttons)));
        }
    }

    public function test_blocked_swap_still_allows_unbind_and_excludes_occupied_contacts(): void
    {
        $this->database();
        $this->staff();
        $this->production(false);
        $this->contact();
        DB::table('ppb_analysts')->where('id', 7)->update(['line_id' => 'U'.str_repeat('d', 32)]);
        $this->get(self::INDEX)->assertOk()
            ->assertSeeText('目前沒有待綁定 LINE，請先私訊官方帳號')
            ->assertSeeText('此 LINE 已綁定給其他分析師')
            ->assertSee('disabled>換綁</button>', false)
            ->assertSee('disabled>綁定</button>', false)
            ->assertDontSee('disabled>解除綁定</button>', false);
    }

    public function test_directory_and_pending_pagers_preserve_each_others_position_and_safe_filters(): void
    {
        $this->database();
        $this->staff();
        for ($id = 10; $id <= 30; $id++) {
            DB::table('ppb_analysts')->insert(['id' => $id, 'name' => "Directory $id", 'status' => 'active']);
            $this->contact($id, sprintf('%02x', $id), "Contact $id");
        }

        $identity = 'U'.str_repeat('d', 32);
        $response = $this->get(self::INDEX."?q=Directory&filter=unbound&page=2&pending_page=2&extra=$identity")
            ->assertOk()->assertSee('<td>Contact 10</td>', false)->assertDontSee('<td>Contact 30</td>', false)
            ->assertSee('Contact 30')->assertDontSee($identity);
        $response->assertViewHas('analysts', fn ($rows) => $rows->total() === 21 && $rows->first()['id'] === 10);
        $response->assertViewHas('linePending', fn ($pending) => $pending['contacts']->currentPage() === 2);
        $response->assertSee(self::INDEX.'?q=Directory&filter=unbound&pending_page=2&page=1')
            ->assertSee(self::INDEX.'?q=Directory&filter=unbound&page=2&pending_page=1')
            ->assertSee('U0a0…0a0a');
    }

    public function test_bookmark_redirect_and_directory_privacy(): void
    {
        $this->database();
        $this->contact();
        $this->staff();
        $this->get(self::URL)->assertRedirect(self::INDEX);
        $this->staff(true, true, true, false);
        $this->get(self::URL)->assertForbidden();
        $this->get(self::INDEX)->assertOk()->assertSee('Synthetic 7')
            ->assertDontSee('姓名搜尋')->assertDontSee('ppb-list-filters')->assertDontSee('LINE ID')->assertDontSee('LINE 顯示名稱')->assertDontSee('綁定狀態')
            ->assertDontSee('LINE 待綁定清單')->assertDontSee('Synthetic LINE contact')
            ->assertDontSee('解除綁定')->assertDontSee('換綁')->assertDontSee('line-analysts');
    }
    public function test_owner_can_release_imported_identity_and_bind_outside_test_list(): void
    {
        $this->database();
        $this->staff();
        $contact = $this->contact();
        config(['ppb_line.test_analyst_ids' => [8]]);
        $formal = 'U'.str_repeat('f', 32);
        DB::table('ppb_analysts')->where('id', 7)->update(['line_id' => $formal]);
        $this->get(self::INDEX.'?filter=bound')->assertOk()
            ->assertSee('class="search-row ppb-list-filters"', false)->assertSee('<label>姓名搜尋<input', false)
            ->assertSee('<span class="status enabled">已綁定</span>', false)->assertDontSeeText('已綁定（正式）')
            ->assertDontSee(MaskedLineId::mask($formal))->assertDontSee($formal)
            ->assertSee(self::URL.'/7/unbind')->assertSee(self::URL.'/7/swap')
            ->assertViewHas('analysts', fn($rows) => $rows->total() === 2)
            ->assertViewHas('linePending', fn($data) => $data['targets']->isEmpty());
        $this->get(self::INDEX.'?filter=unbound')->assertViewHas('analysts', fn($rows) => $rows->total() === 0);
        $token = $this->revision();
        DB::table('ppb_analysts')->where('id',7)->update(['rating_level'=>3]);
        $this->unbind(7, ['revision_token'=>$token])->assertRedirect();
        self::assertSame(3, (int) PpbAnalyst::findOrFail(7)->rating_level);
        self::assertNull(PpbAnalyst::findOrFail(7)->line_id);
        $this->assertDatabaseHas('ppb_line_pending_contacts', ['status'=>'pending','user_hash'=>app(LinePolicy::class)->userHash($formal)]);
        $this->assertDatabaseHas('ppb_line_binding_history', ['action'=>'unbind','analyst_id'=>7]);
        $this->assertDatabaseHas('ppb_auth_audits', ['event'=>'line-admin:unbind#7']);
        $this->get(self::INDEX.'?filter=unbound')
            ->assertViewHas('analysts', fn($rows) => $rows->total() === 1)
            ->assertViewHas('linePending', fn($data) => $data['targets']->sole()->id === 7);
        $this->bind($contact)->assertRedirect();
        self::assertTrue(app(LineBindings::class)->testQuery()->where('analyst_id',7)->exists());
        self::assertNull(app(LineBindings::class)->resolve('U'.str_repeat('d',32)));
    }

    public function test_empty_list_allows_formal_swap_and_dual_release_only_for_admin(): void
    {
        $this->database();
        $this->staff();
        config(['ppb_line.test_analyst_ids'=>[]]);
        self::assertFalse(app(LinePolicy::class)->ready());
        $contact = $this->contact();
        $analyst = DB::table('ppb_analysts')->where('id',7);
        $analyst->update(['line_id'=>'U'.str_repeat('f',32)]);
        $this->postJson(self::URL.'/7/swap', [
            'revision_token'=>$this->revision(), 'contact_id'=>1, 'confirm'=>'1',
            'contact_revision'=>app(LinePendingContacts::class)->version($contact),
        ])->assertRedirect();
        self::assertNull(PpbAnalyst::findOrFail(7)->line_id);
        $analyst->update(['line_id'=>'U'.str_repeat('a',32)]);
        $this->get(self::INDEX.'?q=Synthetic+7&filter=bound')->assertOk()->assertSee('<span class="status enabled">已綁定</span>', false)
            ->assertViewHas('analysts', fn($rows) => $rows->first()['masked_id'] === 'Uddd…dddd');
        $this->unbind()->assertRedirect();
        self::assertNull(PpbAnalyst::findOrFail(7)->line_id);
        self::assertFalse(app(LineBindings::class)->testQuery()->where('analyst_id',7)->exists());
        self::assertSame(3,DB::table('ppb_line_pending_contacts')->where('status','pending')->count());
        self::assertSame(2,DB::table('ppb_line_binding_history')->where('action','unbind')->count());
    }

    private function production(bool $index=true):void
    {
        config(['ppb_line.mode'=>'production','ppb_line.provider_id'=>'200','ppb_line.channel_id'=>'201','ppb_line.messaging_channel_id'=>'202','ppb_line.production_analyst_ids'=>[7,8],'ppb_line.admin_production_bind_enabled'=>true]);
        DB::table('ppb_analysts')->update(['line_id'=>null,'line_name'=>null]);
        if($index)(require database_path('migrations/2026_12_16_000029_add_unique_line_id_to_ppb_analysts.php'))->up();
    }
    private function revision(int $id=7):string{return app(LineBindingAdmin::class)->revision(PpbAnalyst::findOrFail($id));}
    private function unbind(int $id=7,array $extra=[]){return $this->postJson(self::URL.'/'.$id.'/unbind',$extra+['revision_token'=>$this->revision($id),'confirm'=>'1']);}
    public function test_owner_only_all_actions_and_no_reveal_or_obsolete_binding_routes():void
    {
        $this->database();$row=$this->contact();
        foreach([false,true] as $manage){$this->staff(true,$manage,true,false);$this->get(self::URL)->assertForbidden();$this->bind($row)->assertForbidden();$this->unbind()->assertForbidden();$this->postJson(self::URL.'/7/swap',[])->assertForbidden();}
        $this->staff(true,true,false);$this->get(self::URL)->assertForbidden();
        self::assertFalse(Route::has('ppb.line-analysts.reveal'));self::assertFalse(Route::has('ppb.analysts.line-pending.bind'));
        $this->get(self::URL.'/reveal')->assertNotFound();$this->postJson(self::URL.'/reveal',[])->assertNotFound();
    }
    public function test_mask_overview_filters_and_merged_directory_contains_pending():void
    {
        $this->database();$this->staff();$row=$this->contact();$this->contact(2,'e',null);
        self::assertSame('••••',MaskedLineId::mask('12345678901'));self::assertSame('1234…9012',MaskedLineId::mask('123456789012'));
        $res=$this->get(self::INDEX)->assertOk()
            ->assertSee('<span class="status disabled">未綁定</span>', false)
            ->assertSee('<span class="status enabled">已綁定</span>', false)
            ->assertDontSeeText('已綁定（測試）')->assertDontSeeText('正式 line_id：');
        self::assertDoesNotMatchRegularExpression('/U[0-9a-f]{32}/',$res->getContent());$res->assertDontSee('顯示完整');self::assertStringContainsString('no-store',$res->headers->get('Cache-Control'));
        $res->assertSee('LINE 待綁定清單')->assertSee('Synthetic LINE contact')->assertSee('解除綁定')->assertSee('換綁')->assertSee('Uddd…dddd');
        DB::table('ppb_analysts')->where('id',8)->update(['status'=>'inactive']);$this->get(self::INDEX.'?filter=inactive')->assertOk()->assertSee('Synthetic 8')->assertDontSee('<td>#7</td>',false);
        $this->get(self::INDEX.'?q=7&filter=unbound')->assertOk()->assertSee('Synthetic 7');Http::assertNothingSent();
    }
    public function test_test_unbind_swap_and_rebind_retain_rows_and_history_and_revoke_sessions():void
    {
        $this->database();$this->staff();$d=$this->contact();$e=$this->contact(2,'e');
        config(['ppb_line.temporary_names' => ['Synthetic 7']]);
        DB::table('ppb_analysts')->where('id', 7)->update(['display_name' => 'Synthetic 7']);
        $formal=DB::table('ppb_analysts')->get()->toJson();
        $this->bind($d)->assertRedirect(self::INDEX)->assertSessionHas('status','LINE 已綁定至既有分析師。');$bound=DB::table('ppb_line_bindings')->where('analyst_id',7)->first();
        $this->postJson(self::URL.'/7/swap',['revision_token'=>$this->revision(),'contact_id'=>2,'contact_revision'=>app(LinePendingContacts::class)->version($e),'confirm'=>'1'])->assertRedirect(self::INDEX)->assertSessionHas('status','LINE 已換綁，原綁定已保留歷史並返回待綁定清單。');
        self::assertNotNull(DB::table('ppb_line_bindings')->where('id',$bound->id)->value('revoked_at'));self::assertSame('pending',DB::table('ppb_line_pending_contacts')->where('id',1)->value('status'));
        self::assertSame('unbound',app(LineBindings::class)->lookup('U'.str_repeat('d',32))['state']);self::assertSame('bound',app(LineBindings::class)->lookup('U'.str_repeat('e',32))['state']);
        $this->unbind()->assertRedirect(self::INDEX)->assertSessionHas('status','LINE 已解除綁定，原紀錄已保留並返回待綁定清單。');self::assertNull(app(LineBindings::class)->sessionAnalyst(7,app(LinePolicy::class)->userHash('U'.str_repeat('e',32))));
        $d=DB::table('ppb_line_pending_contacts')->where('id',1)->first();$this->bind($d)->assertRedirect();self::assertSame(3,DB::table('ppb_line_bindings')->where('analyst_id',7)->count());self::assertSame(4,DB::table('ppb_line_binding_history')->count());
        self::assertSame($formal,DB::table('ppb_analysts')->get()->toJson());
        foreach(['ppb_auth_audits','ppb_line_binding_history'] as $table){$json=DB::table($table)->get()->toJson();self::assertStringNotContainsString('U'.str_repeat('d',32),$json);self::assertStringNotContainsString('Synthetic LINE contact',$json);}Http::assertNothingSent();
    }
    public function test_production_flag_and_index_gate_then_atomic_binding_and_name_fill_only():void
    {
        $this->database();$this->staff();$this->production(false);$d=$this->contact();
        config(['ppb_line.admin_production_bind_enabled'=>false]);$this->bind($d)->assertConflict()->assertJsonPath('message','LINE_PROD_BIND_DISABLED');self::assertNull(DB::table('ppb_analysts')->where('id',7)->value('line_id'));
        config(['ppb_line.admin_production_bind_enabled'=>true]);$this->bind($d)->assertConflict()->assertJsonPath('message','LINE_UNIQUE_INDEX_REQUIRED');
        (require database_path('migrations/2026_12_16_000029_add_unique_line_id_to_ppb_analysts.php'))->up();DB::table('ppb_analysts')->where('id',7)->update(['line_name'=>'Keep existing name']);
        $before=DB::table('ppb_line_bindings')->get()->toJson();$this->bind($d)->assertRedirect();self::assertSame('U'.str_repeat('d',32),DB::table('ppb_analysts')->where('id',7)->value('line_id'));self::assertSame('Keep existing name',DB::table('ppb_analysts')->where('id',7)->value('line_name'));
        self::assertSame('bound',app(LineBindings::class)->lookup('U'.str_repeat('d',32))['state']);self::assertSame($before,DB::table('ppb_line_bindings')->get()->toJson());
        $e=$this->contact(2,'e');$this->bind($e)->assertConflict();$this->bind($d,['analyst_id'=>8])->assertConflict();
        $this->get(self::INDEX)->assertOk()->assertSee('<span class="status enabled">已綁定</span>', false)->assertDontSee('U'.str_repeat('d',32));
        $this->unbind()->assertRedirect();self::assertNull(DB::table('ppb_analysts')->where('id',7)->value('line_id'));$d=DB::table('ppb_line_pending_contacts')->where('id',1)->first();$this->bind($d,['analyst_id'=>8])->assertRedirect();self::assertSame('Synthetic LINE contact',DB::table('ppb_analysts')->where('id',8)->value('line_name'));Http::assertNothingSent();
    }
    public function test_production_duplicate_overview_and_realm_isolation():void
    {
        $this->database();$this->staff();$test=$this->contact();$this->production(false);$this->contact(2,'e','Production pending');
        DB::table('ppb_analysts')->update(['line_id'=>'U'.str_repeat('f',32)]);
        $this->get(self::INDEX.'?filter=anomaly')->assertOk()->assertSee('<span class="status enabled">已綁定</span>', false)
            ->assertDontSeeText('異常：重複')->assertSee('Production pending')->assertDontSee('Synthetic LINE contact')->assertDontSee('U'.str_repeat('f',32));
        $this->bind($test)->assertConflict();Http::assertNothingSent();
    }
    public function test_stale_bound_version_confirmation_and_swapped_user_conflict_rollback():void
    {
        $this->database();$this->staff();$d=$this->contact();$this->bind($d)->assertRedirect();$before=DB::table('ppb_line_bindings')->get()->toJson();
        $this->unbind(7,['revision_token'=>str_repeat('0',64)])->assertConflict();$this->unbind(7,['confirm'=>'0'])->assertUnprocessable();
        $b=$this->contact(2,'b');$this->postJson(self::URL.'/7/swap',['revision_token'=>$this->revision(),'contact_id'=>2,'contact_revision'=>app(LinePendingContacts::class)->version($b),'confirm'=>'1'])->assertConflict();
        self::assertSame($before,DB::table('ppb_line_bindings')->get()->toJson());self::assertSame('resolved',DB::table('ppb_line_pending_contacts')->where('id',1)->value('status'));self::assertSame(1,DB::table('ppb_line_binding_history')->count());
    }
    public function test_unique_candidate_refuses_empty_and_duplicate_values_without_modifying_data_and_down_refuses():void
    {
        $this->database();$migration=require database_path('migrations/2026_12_16_000029_add_unique_line_id_to_ppb_analysts.php');
        foreach(['','U'.str_repeat('a',32)] as $v){DB::table('ppb_analysts')->update(['line_id'=>$v]);$before=DB::table('ppb_analysts')->get()->toJson();try{$migration->up();self::fail();}catch(\RuntimeException $e){self::assertSame('ANALYST_LINE_ID_DUPLICATES_PRESENT',$e->getMessage());}self::assertSame($before,DB::table('ppb_analysts')->get()->toJson());}
        DB::table('ppb_analysts')->update(['line_id'=>null]);$migration->up();self::assertTrue(Schema::hasIndex('ppb_analysts','ppb_analysts_line_id_uq'));
        try{$migration->down();self::fail();}catch(\LogicException $e){self::assertSame('ANALYST_LINE_ID_UNIQUE_ROLLBACK_REQUIRES_REVIEW',$e->getMessage());}
    }
    public function test_manual_master_field_is_masked_owner_gated_and_uses_same_conflict_history_rules():void
    {
        $this->database();$this->staff();$this->production();
        DB::statement('CREATE TABLE ppb_accounts (id INTEGER PRIMARY KEY,name TEXT,username TEXT,email TEXT,is_active INT)');
        DB::statement('CREATE TABLE ppb_roles (id INTEGER PRIMARY KEY,code TEXT)');DB::statement('CREATE TABLE ppb_account_roles (account_id INT,role_id INT)');
        $put=fn($id,$user)=>$this->putJson('https://v2.csdatw.xyz/admin/analysts/'.$id,['name'=>'Synthetic '.$id,'status'=>'active','user_type'=>0,'line_id'=>$user]);
        $d='U'.str_repeat('d',32);$e='U'.str_repeat('e',32);
        $put(7,$d)->assertRedirect();self::assertSame(1,DB::table('ppb_line_binding_history')->count());
        $put(8,$d)->assertStatus(302)->assertSessionHasErrors(['line_id'=>LineBindingAdmin::MANUAL_ERRORS['LINE_PENDING_BIND_CONFLICT']]);self::assertNull(DB::table('ppb_analysts')->where('id',8)->value('line_id'));
        $put(7,$e)->assertRedirect();self::assertSame('pending',DB::table('ppb_line_pending_contacts')->value('status'));self::assertSame(2,DB::table('ppb_line_binding_history')->count());
        $this->get('https://v2.csdatw.xyz/admin/analysts/7/edit')->assertOk()->assertDontSee($e)->assertDontSee('Ueee…eeee')->assertDontSee('name="line_id"',false);
        $put(7,'')->assertRedirect();self::assertSame($e,DB::table('ppb_analysts')->where('id',7)->value('line_id'));self::assertSame(2,DB::table('ppb_line_binding_history')->count());
        config(['ppb_line.admin_production_bind_enabled'=>false]);$put(7,$d)->assertStatus(302)->assertSessionHasErrors(['line_id'=>LineBindingAdmin::MANUAL_ERRORS['LINE_PROD_BIND_DISABLED']]);
        $this->staff(true,true,true,false);$put(7,$d)->assertStatus(302)->assertSessionHasErrors(['line_id'=>LineBindingAdmin::MANUAL_ERRORS['LINE_OWNER_REQUIRED']]);Http::assertNothingSent();
    }

    public function test_strict_ids_throttle_and_sanitized_pagination_never_echo_complete_identity():void
    {
        $this->database();$this->staff();$d=$this->contact();
        foreach([true,7.1,'7e0','07',[],0] as $bad)$this->bind($d,['analyst_id'=>$bad])->assertUnprocessable()->assertJsonPath('message','LINE_PENDING_INPUT');
        $identity='U'.str_repeat('d',32);DB::table('ppb_analysts')->where('id',7)->update(['name'=>$identity,'display_name'=>$identity]);
        $this->get(self::INDEX.'?q='.urlencode($identity).'&extra='.urlencode($identity))->assertOk()->assertDontSee($identity);
        $this->get(self::INDEX)->assertOk()->assertDontSee($identity);
        \Illuminate\Support\Facades\Cache::flush();
        for($i=0;$i<20;$i++)$this->bind($d,['analyst_id'=>0])->assertUnprocessable();
        $this->bind($d)->assertStatus(429);self::assertSame(0,DB::table('ppb_line_binding_history')->count());Http::assertNothingSent();
    }
    public function test_production_inactive_allowlist_and_unbind_swap_flag_are_enforced_without_writes():void
    {
        $this->database();$this->staff();$this->production();$d=$this->contact();
        DB::table('ppb_analysts')->where('id',7)->update(['status'=>'inactive']);$this->bind($d)->assertUnprocessable()->assertJsonPath('message','LINE_PENDING_TARGET_DENIED');
        DB::table('ppb_analysts')->where('id',7)->update(['status'=>'active']);config(['ppb_line.production_analyst_ids'=>[8]]);$this->bind($d)->assertUnprocessable()->assertJsonPath('message','LINE_PENDING_TARGET_DENIED');
        config(['ppb_line.production_analyst_ids'=>[7,8]]);$this->bind($d)->assertRedirect();$e=$this->contact(2,'e');$before=DB::table('ppb_analysts')->get()->toJson();
        config(['ppb_line.admin_production_bind_enabled'=>false]);$this->unbind()->assertConflict()->assertJsonPath('message','LINE_PROD_BIND_DISABLED');
        $this->postJson(self::URL.'/7/swap',['revision_token'=>$this->revision(),'contact_id'=>2,'contact_revision'=>app(LinePendingContacts::class)->version($e),'confirm'=>'1'])->assertConflict()->assertJsonPath('message','LINE_PROD_BIND_DISABLED');
        self::assertSame($before,DB::table('ppb_analysts')->get()->toJson());self::assertSame(1,DB::table('ppb_line_binding_history')->count());Http::assertNothingSent();
    }

    public function test_production_swap_preserves_line_name_and_history_and_returns_original_to_pending():void
    {
        $this->database();$this->staff();$this->production();$d=$this->contact();$e=$this->contact(2,'e','Next contact');
        $this->bind($d)->assertRedirect();$oldHash=app(LinePolicy::class)->userHash('U'.str_repeat('d',32));
        $this->postJson(self::URL.'/7/swap',['revision_token'=>$this->revision(),'contact_id'=>2,'contact_revision'=>app(LinePendingContacts::class)->version($e),'confirm'=>'1'])->assertRedirect();
        self::assertSame('U'.str_repeat('e',32),PpbAnalyst::findOrFail(7)->line_id);self::assertSame('Synthetic LINE contact',PpbAnalyst::findOrFail(7)->line_name);
        self::assertSame('pending',DB::table('ppb_line_pending_contacts')->where('id',1)->value('status'));self::assertSame('resolved',DB::table('ppb_line_pending_contacts')->where('id',2)->value('status'));
        self::assertSame($oldHash,DB::table('ppb_line_binding_history')->where('action','swap')->value('old_user_hash'));self::assertNull(app(LineBindings::class)->sessionAnalyst(7,$oldHash));Http::assertNothingSent();
    }

    public function test_missing_lifecycle_schema_is_readable_but_cannot_write():void
    {
        $this->database();$this->staff();$d=$this->contact();Schema::drop('ppb_line_binding_history');
        $this->get(self::INDEX)->assertOk()->assertSee('目前無法記錄綁定異動，請聯繫管理員。')->assertDontSeeText('migration');$this->bind($d)->assertConflict()->assertJsonPath('message','LINE_BINDING_HISTORY_REQUIRED');
        Schema::drop('ppb_line_bindings');$this->get(self::INDEX)->assertOk()->assertSee('目前無法載入 LINE 待綁定清單，請聯繫管理員。');Http::assertNothingSent();
    }


    public function test_only_pending_scheduled_games_prevent_deactivation(): void
    {
        $this->database();
        $this->staff();
        $data = ['name'=>'Synthetic 7','status'=>'inactive','user_type'=>0];
        DB::table('ppb_games')->update(['starts_at'=>now()->addDay(),'status'=>'scheduled']);
        $this->putJson(self::INDEX.'/7',$data)->assertUnprocessable()
            ->assertJsonPath('message','這位分析師仍有尚未開賽的有效排班，請先重新指派後再停用。');
        $this->assertDatabaseHas('ppb_analysts',['id'=>7,'status'=>'active']);
        DB::table('ppb_games')->update(['starts_at'=>now()->subMonth(),'recommended_at'=>now()->subMonth()]);
        DB::table('ppb_submissions')->update(['status'=>'legacy_imported']);
        $this->putJson(self::INDEX.'/7',$data)->assertRedirect(self::INDEX);
        $this->assertDatabaseHas('ppb_analysts',['id'=>7,'status'=>'inactive']);
    }

    public function test_reviewer_only_must_remain_eligible_until_kickoff(): void
    {
        $this->database();
        $this->staff();
        DB::table('ppb_assignments')->where('current_analyst_id', 7)->update(['status'=>'cancelled']);
        DB::table('ppb_analysts')->where('id', 7)->update(['user_type'=>2]);
        DB::table('ppb_games')->update(['reviewer_analyst_id'=>7, 'starts_at'=>now()->addHour()]);
        $edit = fn ($type, $status) => $this->putJson(self::INDEX.'/7', [
            'name'=>'核稿人員', 'user_type'=>$type, 'status'=>$status,
        ]);
        foreach ([[2,'inactive'], [0,'active'], [3,'active']] as [$type,$status]) {
            $edit($type, $status)->assertUnprocessable()->assertJsonPath('message','仍有尚未開賽的核稿班次，請先改派核稿人員。');
        }
        $this->assertDatabaseHas('ppb_analysts',['id'=>7,'status'=>'active','user_type'=>2]);
        $edit(1, 'active')->assertRedirect();
        DB::table('ppb_games')->update(['starts_at'=>now()->subDay()]);
        $edit(1, 'inactive')->assertRedirect();
        $this->assertDatabaseHas('ppb_analysts',['id'=>7,'status'=>'inactive']);
    }

    public function test_future_assignment_requires_a_qualified_writer(): void
    {
        $this->database();
        $this->staff();
        DB::table('ppb_analysts')->where('id',7)->update(['user_type'=>0]);
        $data = ['name'=>'分析師','status'=>'active'];
        $this->putJson(self::INDEX.'/7', $data+['user_type'=>2])->assertUnprocessable();
        $this->putJson(self::INDEX.'/7', $data+['user_type'=>1])->assertRedirect();
        DB::table('ppb_games')->update(['status'=>'cancelled']);
        $this->putJson(self::INDEX.'/7', $data+['user_type'=>3])->assertRedirect();
    }

    public static function promotions(): array
    {
        return [[2,0], [3,0], [2,1], [3,1]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('promotions')]
    public function test_promotion_allocates_one_public_identity_for_liff(int $before, int $after): void
    {
        $this->database();
        $this->staff();
        (require database_path('migrations/2026_12_15_000028_create_ppb_public_analyst_ids.php'))->up();
        DB::table('ppb_analysts')->where('id',8)->update(['user_type'=>$before]);
        $data = ['name'=>'新分析師','status'=>'active','user_type'=>$after];
        $this->putJson(self::INDEX.'/8', $data)->assertRedirect();
        $id = DB::table('ppb_public_analyst_ids')->where('subject_type','v2')->where('subject_id',8)->sole()->public_id;
        self::assertGreaterThan(0, $id);
        $this->putJson(self::INDEX.'/8', $data)->assertRedirect();
        $this->assertDatabaseHas('ppb_public_analyst_ids',['public_id'=>$id,'subject_id'=>8,'subject_type'=>'v2']);
        config(['ppb_line.enabled'=>true]);
        $this->withSession(['ppb_line_identity'=>$this->lineIdentity(8)])->get('https://v2.csdatw.xyz/liff/stats')
            ->assertRedirect('https://v2.csdatw.xyz/eveonline_AdminSchedule_analyststatsLiff.html?id='.$id);
        Http::assertNothingSent();
    }

    public function test_retained_long_history_is_not_a_future_duty_when_unchecked(): void
    {
        $this->database();
        $this->staff();
        if (!Schema::hasColumn('ppb_games','has_long_article')) {
            DB::statement('ALTER TABLE ppb_games ADD COLUMN has_long_article INTEGER DEFAULT 1');
        }
        DB::table('ppb_games')->update(['status'=>'scheduled','starts_at'=>now()->addDay(),'has_long_article'=>1]);
        DB::table('ppb_assignments')->where('kind','!=','long')->update(['status'=>'cancelled']);
        $data = ['name'=>'Synthetic 7','status'=>'inactive','user_type'=>0];
        $this->putJson(self::INDEX.'/7',$data)->assertUnprocessable();
        DB::table('ppb_games')->update(['has_long_article'=>0]);
        $this->putJson(self::INDEX.'/7',$data)->assertRedirect(self::INDEX);
    }
}
