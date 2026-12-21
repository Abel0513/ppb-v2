<?php

namespace Tests\Feature;

use App\Models\PpbAssignment;
use App\Services\Ppb\Line\AnalystPortal;
use Illuminate\Support\Facades\{DB, Http};
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

class LiffUploadParityTest extends TestCase
{
    use LineBusinessFixture;

    private function prepare(): void
    {
        $this->businessDatabase();
        DB::table('ppb_analysts')->update(['name'=>'', 'display_name'=>'']);
    }

    public function test_session_token_refresh_requires_the_analyst_and_returns_current_uncached_token(): void
    {
        $this->prepare();
        $url = 'https://v2.csdatw.xyz/liff/session-token';
        $first = $this->getJson($url)->assertOk()->assertJsonStructure(['token','viewer']);
        self::assertStringContainsString('no-store', $first->headers->get('Cache-Control'));
        $viewer = $first->json('viewer');
        $this->get('https://v2.csdatw.xyz/liff/upload')->assertOk()->assertSee($viewer);
        $this->withSession(['_token'=>str_repeat('z', 40)])->getJson($url)->assertOk()
            ->assertJsonPath('viewer', $viewer)->assertJsonPath('token', str_repeat('z', 40));
        $this->flushSession();
        $this->getJson($url)->assertForbidden();
    }

    public function test_liff_session_rotation_keeps_original_payload_and_only_retries_once(): void
    {
        $process = new \Symfony\Component\Process\Process(['node', base_path('tests/Support/liff-session-test.cjs')], base_path());
        $process->mustRun();
        self::assertStringContainsString('preserved files PASS', $process->getOutput());
    }

    private function offer(bool $legacy = false): void
    {
        DB::table('ppb_assignments')->where('id',3)->update(['current_analyst_id'=>8, 'original_analyst_id'=>8]);
        DB::table('ppb_submissions')->where('id',3)->update(['submitted_analyst_id'=>8, 'recommend_pick'=>'existing recommendation', 'analysis_text'=>'existing analysis']);
        if ($legacy) {
            DB::table('ppb_submissions')->where('id',3)->update(['status'=>'legacy_imported','legacy_source_pick_id'=>103]);
            DB::table('ppb_legacy_pick_contents')->insert(['source_pick_id'=>103,'game_id'=>1,'kind'=>'pick','legacy_analyst_id'=>108,'legacy_is_substitute'=>1,'recommend_pick'=>'archived recommendation','short_analysis'=>'archived analysis']);
        } else DB::table('ppb_line_manuscript_states')->insert(['assignment_id'=>3,'open_substitute'=>1]);
    }

    private function listed(string $page = 'upload'): array
    {
        return $this->get('https://v2.csdatw.xyz/liff/'.$page)->assertOk()->viewData('picks');
    }

    public static function offerKinds(): array { return [[false,'pick'],[false,'bonus'],[true,'pick']]; }

    #[DataProvider('offerKinds')]
    public function test_a_foreign_open_offer_is_listed_prefilled_and_claimed_with_absence(bool $legacy,string $kind): void
    {
        $this->prepare();$this->offer($legacy);
        if($kind==='bonus'){
            DB::table('ppb_assignments')->where('id',3)->update(['kind'=>'bonus']);
            DB::table('ppb_submissions')->where('id',3)->update(['kind'=>'bonus']);
        }
        $response=$this->get('https://v2.csdatw.xyz/liff/upload')->assertOk()->assertSee('【代班】');
        $pick=collect($response->viewData('picks'))->firstWhere('pick_id',3);
        self::assertNotNull($pick);self::assertTrue($pick['editable']);self::assertSame(1,$pick['is_substitute']);
        self::assertSame($legacy?'archived recommendation':'existing recommendation',$pick['recommend_pick']);
        self::assertSame($legacy?'archived analysis':'existing analysis',$pick['short_analysis']);
        $this->sendManuscript(3)->assertOk();
        self::assertSame(7,DB::table('ppb_assignments')->where('id',3)->value('current_analyst_id'));
        self::assertSame(7,DB::table('ppb_submissions')->where('id',3)->value('submitted_analyst_id'));
        $absence=DB::table('ppb_evaluation_attendance')->sole();self::assertSame(2,$absence->attendance_status);
        self::assertSame($legacy?'legacy':'v2',$absence->subject_type);self::assertSame($legacy?108:8,$absence->subject_id);
        self::assertFalse((bool)DB::table('ppb_line_manuscript_states')->where('assignment_id',3)->value('open_substitute'));
        Http::assertNothingSent();
    }

    public function test_b_own_pick_beyond_24_hours_is_not_listed_and_cannot_be_submitted(): void
    {
        $this->prepare();DB::table('ppb_games')->where('id',1)->update(['recommended_at'=>now('UTC')->addHours(25)]);
        self::assertNotContains(3,array_column($this->listed(),'pick_id'));$before=$this->businessSnapshot();
        $this->sendManuscript(3)->assertStatus(422);self::assertSame($before,$this->businessSnapshot());Http::assertNothingSent();
    }

    public function test_c_completed_substitution_remains_listed_and_can_be_overwritten(): void
    {
        $this->prepare();$this->offer();$this->sendManuscript(3)->assertOk();
        $first=DB::table('ppb_submissions')->where('id',3)->sole();
        self::assertContains(3,array_column($this->listed(),'pick_id'));
        $this->sendManuscript(3,false,['recommend_pick'=>'updated recommendation','short_analysis'=>'updated analysis'])->assertOk();
        $updated=DB::table('ppb_submissions')->where('id',3)->sole();self::assertSame($first->id,$updated->id);
        self::assertSame('updated recommendation',$updated->recommend_pick);self::assertSame('updated analysis',$updated->analysis_text);
        self::assertSame(8,DB::table('ppb_assignments')->where('id',3)->value('original_analyst_id'));
        self::assertSame(1,DB::table('ppb_substitutions')->count());self::assertSame(1,DB::table('ppb_evaluation_attendance')->count());Http::assertNothingSent();
    }

    public function test_completed_takeover_is_listed_prefilled_editable_but_no_longer_labeled_substitute(): void
    {
        // liff_upload.html:157 labels only is_substitute==1; old uploadPick stores the original analyst id after takeover.
        $this->prepare();$this->offer();
        $open=collect($this->listed())->firstWhere('pick_id',3);self::assertNotNull($open);self::assertSame(1,$open['is_substitute']);
        $this->get('https://v2.csdatw.xyz/liff/upload')->assertOk()->assertSee('【代班】');
        $this->sendManuscript(3,false,['recommend_pick'=>'B pick','short_analysis'=>'B analysis'])->assertOk();
        self::assertSame(7,DB::table('ppb_assignments')->where('id',3)->value('current_analyst_id'));
        self::assertSame(8,DB::table('ppb_assignments')->where('id',3)->value('original_analyst_id'));
        $response=$this->get('https://v2.csdatw.xyz/liff/upload')->assertOk()->assertDontSee('【代班】');
        $done=collect($response->viewData('picks'))->firstWhere('pick_id',3);
        self::assertNotNull($done);self::assertSame(0,$done['is_substitute']);self::assertTrue($done['editable']);
        self::assertSame('B pick',$done['recommend_pick']);self::assertSame('B analysis',$done['short_analysis']);
        $this->sendManuscript(3,false,['recommend_pick'=>'B pick 2','short_analysis'=>'B analysis 2'])->assertOk();
        $row=DB::table('ppb_submissions')->where('id',3)->sole();
        self::assertSame('B pick 2',$row->recommend_pick);self::assertSame('B analysis 2',$row->analysis_text);self::assertSame(7,$row->submitted_analyst_id);
        self::assertSame(1,DB::table('ppb_evaluation_attendance')->count());Http::assertNothingSent();
    }

    public function test_imported_completed_substitution_is_editable_without_recording_absence_again(): void
    {
        $this->prepare();
        DB::table('ppb_submissions')->where('id',3)->update(['status'=>'legacy_imported','legacy_source_pick_id'=>103]);
        DB::table('ppb_legacy_pick_contents')->insert(['source_pick_id'=>103,'game_id'=>1,'kind'=>'pick','legacy_analyst_id'=>107,'legacy_is_substitute'=>108,'recommend_pick'=>'imported recommendation','short_analysis'=>'imported analysis']);
        $pick=collect($this->listed())->firstWhere('pick_id',3);self::assertNotNull($pick);
        self::assertSame('imported recommendation',$pick['recommend_pick']);self::assertSame('imported analysis',$pick['short_analysis']);
        $this->sendManuscript(3)->assertOk();self::assertSame(7,DB::table('ppb_submissions')->where('id',3)->value('submitted_analyst_id'));
        self::assertSame(0,DB::table('ppb_evaluation_attendance')->count());Http::assertNothingSent();
    }

    public static function windows(): array { return [[-3601,false],[-3600,true],[86400,true],[86401,false]]; }

    #[DataProvider('windows')]
    public function test_d_short_window_has_inclusive_lower_and_upper_boundaries(int $seconds,bool $allowed): void
    {
        $this->prepare();DB::table('ppb_games')->where('id',1)->update(['recommended_at'=>now('UTC')->addSeconds($seconds)]);
        self::assertSame($allowed,in_array(3,array_column($this->listed(),'pick_id'),true));
        $r=$this->sendManuscript(3);$allowed?$r->assertOk():$r->assertStatus(422);Http::assertNothingSent();
    }

    public function test_e_long_upload_keeps_no_upper_bound_and_remains_own_only(): void
    {
        $this->prepare();$this->offer();DB::table('ppb_games')->where('id',1)->update(['recommended_at'=>now('UTC')->addHours(30)]);
        self::assertSame([1],array_column($this->listed('longtext'),'pick_id'));
        $this->sendManuscript(1,true)->assertOk();$this->sendManuscript(2,true)->assertNotFound();Http::assertNothingSent();
    }

    public function test_f_message_window_and_ownership_policy_are_unchanged(): void
    {
        $this->prepare();$p=app(AnalystPortal::class);
        DB::table('ppb_games')->where('id',1)->update(['recommended_at'=>now('UTC')->addHours(30)]);
        self::assertNotContains(3,array_column($p->messagePicks(7,'short'),'id'));
        $this->offer();self::assertContains(3,array_column($p->messagePicks(7,'short'),'id'));
        self::assertNotContains(3,array_column($this->listed(),'pick_id'));
        self::assertTrue($p->messageAccessible(PpbAssignment::find(3),7,'short'));
        self::assertContains(1,array_column($p->messagePicks(7,'long'),'id'));
        DB::table('ppb_games')->where('id',1)->update(['recommended_at'=>now('UTC')->subHour()]);
        self::assertNotContains(3,array_column($p->messagePicks(7,'short'),'id')); // DM lower bound remains strict.
        self::assertContains(3,array_column($this->listed(),'pick_id'));Http::assertNothingSent();
    }

    public function test_started_inactive_cancelled_and_long_offers_stay_out_of_short_uploads(): void
    {
        $this->prepare();$this->offer();DB::table('ppb_line_manuscript_states')->insert(['assignment_id'=>2,'open_substitute'=>1]);
        self::assertNotContains(2,array_column($this->listed(),'pick_id'));
        DB::table('ppb_games')->where('id',1)->update(['starts_at'=>now('UTC')]);self::assertSame([],$this->listed());
        $before=$this->businessSnapshot();$this->sendManuscript(3)->assertUnprocessable()->assertJsonPath('message','此場比賽已開賽，無法上傳。');self::assertSame($before,$this->businessSnapshot());
        DB::table('ppb_games')->where('id',1)->update(['starts_at'=>null,'status'=>'cancelled']);self::assertSame([],$this->listed());
        DB::table('ppb_games')->where('id',1)->update(['status'=>'scheduled']);DB::table('ppb_assignments')->where('id',3)->update(['status'=>'cancelled']);self::assertSame([],$this->listed());Http::assertNothingSent();
    }

    public function test_upload_and_long_notices_match_legacy_text(): void
    {
        $this->prepare();$this->get('https://v2.csdatw.xyz/liff/upload')->assertOk()->assertSee('上傳後將由系統自動發佈，請確認內容無誤')->assertDontSee('GPT／WP 開關關閉時只存 V2，標示待發布。')->assertDontSee('可上傳推薦時間前 24 小時');
        $this->get('https://v2.csdatw.xyz/liff/longtext')->assertOk()->assertSee('上傳後將由系統自動發佈，請確認內容無誤')->assertDontSee('GPT／WP 開關關閉時只存 V2，標示待發布。')->assertDontSee('本人長文可上傳至推薦時間後 1 小時');Http::assertNothingSent();
    }

    public function test_liff_success_message_starts_with_legacy_alert_and_keeps_publication_state(): void
    {
        $this->prepare();
        // Switches off: stored as pending, so the legacy alert is followed by the V2 state.
        $this->sendManuscript(3)->assertOk()->assertJsonPath('msg','上傳成功！（待發布）')->assertJsonPath('publication_status','pending');
        $this->sendManuscript(1,true)->assertOk()->assertJsonPath('msg','上傳成功！（待發布）');
        $this->post('https://v2.csdatw.xyz/liff/longtext',[
            'pick_id'=>1,'revision_token'=>$this->token(1),'request_id'=>(string)\Illuminate\Support\Str::uuid(),'mode'=>'text','text'=>'長文表單送出',
        ])->assertRedirect('https://v2.csdatw.xyz/liff/longtext')->assertSessionHas('line_status','上傳成功！（待發布）');
        $this->get('https://v2.csdatw.xyz/liff/longtext')->assertOk()->assertSee('上傳成功！（待發布）');
        $this->post('https://v2.csdatw.xyz/liff/upload',[
            'pick_id'=>3,'revision_token'=>$this->token(3),'request_id'=>(string)\Illuminate\Support\Str::uuid(),
            'recommend_pick'=>'推大分','short_analysis'=>'本人短文二版',
        ])->assertRedirect('https://v2.csdatw.xyz/liff/upload')->assertSessionHas('line_status','上傳成功！（待發布）');
        $this->get('https://v2.csdatw.xyz/liff/upload')->assertOk()->assertSee('上傳成功！（待發布）')->assertDontSee('上傳成功，已存 V2');
        Http::assertNothingSent();
    }
}
