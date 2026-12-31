<?php

namespace Tests\Feature;

use App\Services\Ppb\Line\{LineManuscriptEffects, PendingLong};
use App\Models\{PpbAnalyst, PpbAssignment};
use Illuminate\Support\Facades\{DB, Http};
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

class WpAuthorRecoveryTest extends TestCase
{
    use LineBusinessFixture;

    private function production(): void
    {
        config(['ppb_line.mode'=>'production', 'ppb_line.provider_id'=>'200', 'ppb_line.channel_id'=>'201',
            'ppb_line.wp_publish_enabled'=>true, 'ppb_line.wp_site'=>'https://csdatw.com',
            'ppb_line.wp_user'=>'synthetic', 'ppb_line.wp_app_password'=>'synthetic']);
    }

    private function pending(): void
    {
        $this->businessDatabase();
        $this->sendManuscript(1, true)->assertOk();
        $this->production();
    }

    public function test_missing_author_reports_saved_but_not_published_and_alerts_management(): void
    {
        $this->businessDatabase();
        DB::table('ppb_analysts')->where('id', 7)->update(['author_id'=>null]);
        $this->sendManuscript(1, true)->assertOk()
            ->assertJsonPath('msg', '長文已儲存，尚未設定 WordPress 作者帳號。請聯絡管理員，請勿重複上傳。');
        $this->assertDatabaseHas('ppb_schedule_events', ['event'=>'line.publish_blocked']);
        $this->assertDatabaseMissing('ppb_schedule_events', ['event'=>'line.publish_started']);
        $this->production();
        $row = app(\App\Services\Ppb\LongManuscripts::class)->detail('assignment', 1)['row'];
        self::assertStringContainsString('尚未設定 WordPress 作者帳號', $row->publication);
        $this->artisan('ppb:publish-pending-long --assignment=1 --apply')->assertFailed();
        Http::assertNothingSent();
    }

    public function test_wp_unique_author_only_is_filled_and_repeat_is_safe(): void
    {
        $this->businessDatabase();
        $this->production();
        DB::table('ppb_analysts')->where('id', 8)->update(['name'=>'阿WI']);
        DB::table('ppb_analysts')->insert(['id'=>9, 'name'=>'同名', 'status'=>'active']);
        DB::table('ppb_analysts')->insert(['id'=>10, 'name'=>'已占用', 'status'=>'active']);
        Http::fake(['https://csdatw.com/wp-json/wp/v2/users*'=>Http::response([
            ['id'=>41,'name'=>'阿WI'], ['id'=>42,'name'=>'同名'], ['id'=>43,'name'=>'同名'], ['id'=>17,'name'=>'已占用'],
        ], 200, ['X-WP-Total'=>'4','X-WP-TotalPages'=>'1'])]);
        $this->artisan('ppb:map-wp-authors')->expectsOutputToContain('8 阿WI WP=41')->assertSuccessful();
        $this->assertDatabaseHas('ppb_analysts', ['id'=>8, 'author_id'=>null]);
        for ($i=0; $i<2; $i++) $this->artisan('ppb:map-wp-authors --apply')->assertSuccessful();
        foreach ([7=>17, 8=>41, 9=>null, 10=>null] as $id=>$author) {
            $this->assertDatabaseHas('ppb_analysts', ['id'=>$id, 'author_id'=>$author]);
        }
        Http::assertNotSent(fn ($r) => $r->method() !== 'GET');
    }

    public function test_normalized_names_must_be_unique_and_slug_alone_is_only_a_hint(): void
    {
        $this->businessDatabase();
        $this->production();
        DB::table('ppb_analysts')->where('id', 8)->update(['display_name'=>'阿WI']);
        foreach ([9=>'黃浩雲（MIX)', 10=>'JOY', 11=>'七七', 12=>'元', 13=>'小明', 14=>'小 明', 15=>'小陳'] as $id=>$name) {
            DB::table('ppb_analysts')->insert(['id'=>$id, 'name'=>$name, 'status'=>'active']);
        }
        Http::fake(['*'=>Http::response([
            ['id'=>41,'name'=>'阿　wi','slug'=>rawurlencode('阿wi')],
            ['id'=>42,'name'=>'黃浩雲 (mix）','slug'=>'mix'],
            ['id'=>43,'name'=>'其他人','slug'=>'joy'],
            ['id'=>44,'name'=>'七 七'], ['id'=>45,'name'=>'七七'],
            ['id'=>46,'name'=>'元'], ['id'=>47,'name'=>'別名','slug'=>rawurlencode('元')],
            ['id'=>48,'name'=>'小明'],
        ], 200, ['X-WP-Total'=>'8','X-WP-TotalPages'=>'1'])]);
        $this->artisan('ppb:map-wp-authors --apply')
            ->expectsOutputToContain('10 JOY WP=略過 僅 slug 相符，請人工核對 WP ID 43')
            ->expectsOutputToContain('15 小陳 WP=略過 無明確對應')->assertSuccessful();
        Http::assertSent(fn ($r) => $r->method() === 'GET' && $r['_fields'] === 'id,name,slug');
        $this->assertDatabaseHas('ppb_analysts', ['id'=>8, 'author_id'=>41]);
        $this->assertDatabaseHas('ppb_analysts', ['id'=>9, 'author_id'=>42]);
        self::assertSame(0, DB::table('ppb_analysts')->where('id','>=',10)->whereNotNull('author_id')->count());
    }

    public function test_legacy_author_requires_the_explicit_mapping_and_a_real_wp_user(): void
    {
        $this->businessDatabase();
        $this->production();
        DB::statement('CREATE TABLE ppb_legacy_analyst_links (analyst_id INTEGER, legacy_analyst_id INTEGER)');
        DB::table('ppb_legacy_analyst_links')->insert(['analyst_id'=>8,'legacy_analyst_id'=>100]);
        Http::fake(['*'=>Http::response([['id'=>55,'name'=>'別名']], 200, ['X-WP-Total'=>'1','X-WP-TotalPages'=>'1'])]);
        $path = tempnam(sys_get_temp_dir(), 'profiles');
        try {
            file_put_contents($path, '[{"id":100,"author_id":55}]');
            $this->artisan('ppb:map-wp-authors', ['--profiles'=>$path, '--apply'=>true, '--analyst'=>'8'])->assertSuccessful();
            $this->assertDatabaseHas('ppb_analysts', ['id'=>8,'author_id'=>55]);
        } finally {
            unlink($path);
        }
    }

    public function test_recover_once_with_verified_post_and_never_update_on_repeated_apply(): void
    {
        $this->pending();
        $this->artisan('ppb:publish-pending-long --assignment=1')->expectsOutputToContain('WP author=17')->assertSuccessful();
        $this->assertDatabaseMissing('ppb_schedule_events', ['event'=>'line.publish_started']);
        Http::assertNothingSent();
        Http::fake(function ($r) {
            if ($r->method() === 'POST') return Http::response(['post_id'=>123]);
            return Http::response(['id'=>123,'slug'=>'1231_l01-2','link'=>'https://csdatw.com/1231_l01-2/',
                'status'=>'publish','author'=>17,'content'=>['raw'=>DB::table('ppb_manuscript_versions')->latest('id')->value('render_html')]]);
        });
        $this->artisan('ppb:publish-pending-long --assignment=1 --apply')->expectsOutputToContain('WP #123')->assertSuccessful();
        $this->artisan('ppb:publish-pending-long --assignment=1 --apply')->assertFailed();
        Http::assertSentCount(2);
        Http::assertSent(fn ($r) => $r->method() === 'POST' && $r['post_author'] === 17 && !isset($r['target_post_id']));
    }

    public function test_invalid_recovery_and_post_claim_race_are_blocked(): void
    {
        $this->pending();
        $state = DB::table('ppb_line_manuscript_states')->where('assignment_id', 1);
        $a = PpbAssignment::findOrFail(1);
        $expected = PendingLong::inspect($a, $a->game, DB::table('ppb_submissions')->find(1), $state->first(), PpbAnalyst::find(7));
        self::assertArrayHasKey('hash', $expected);
        foreach ([['wp_post_id'=>88], ['wp_request_id'=>'old'], ['wp_status'=>'uncertain'], ['content_sha256'=>str_repeat('0',64)]] as $change) {
            $old = $state->value(key($change));
            $state->update($change);
            $this->artisan('ppb:publish-pending-long --assignment=1 --apply')->assertFailed();
            $state->update([key($change)=>$old]);
        }
        DB::table('ppb_games')->update(['status'=>'cancelled']);
        $this->artisan('ppb:publish-pending-long --assignment=1 --apply')->assertFailed();
        DB::table('ppb_games')->update(['status'=>'scheduled']);
        DB::table('ppb_analysts')->where('id',7)->update(['author_id'=>123]);
        app(LineManuscriptEffects::class)->publishPending($a, $expected);
        $this->assertDatabaseMissing('ppb_schedule_events', ['event'=>'line.publish_started']);
        Http::assertNothingSent();
    }

    public function test_incomplete_wp_directory_cannot_be_used_even_if_first_page_matches(): void
    {
        $this->businessDatabase();
        $this->production();
        Http::fakeSequence()->push([['id'=>44,'name'=>'Synthetic 8']], 200, ['X-WP-Total'=>'101','X-WP-TotalPages'=>'2'])
            ->push([], 403);
        $this->artisan('ppb:map-wp-authors --apply')->assertFailed();
        $this->assertDatabaseHas('ppb_analysts', ['id'=>8, 'author_id'=>null]);
    }

    public function test_recovery_checks_publish_permission_and_prior_send_history(): void
    {
        $this->pending();
        config(['ppb_line.production_analyst_ids'=>[8]]);
        $this->artisan('ppb:publish-pending-long --assignment=1 --apply')->expectsOutputToContain('未獲發布授權')->assertFailed();
        config(['ppb_line.production_analyst_ids'=>[7]]);
        DB::table('ppb_schedule_events')->insert(['game_id'=>1,'event'=>'line.publish_phase',
            'detail_json'=>json_encode(['phase'=>'sending','assignment_id'=>1])]);
        $this->artisan('ppb:publish-pending-long --assignment=1 --apply')->expectsOutputToContain('已有送出紀錄')->assertFailed();
        Http::assertNothingSent();
    }

    public function test_unknown_result_is_not_retried(): void
    {
        $this->pending();
        Http::fake(['*'=>Http::failedConnection()]);
        for ($i=0; $i<2; $i++) $this->artisan('ppb:publish-pending-long --assignment=1 --apply')->assertFailed();
        $this->assertDatabaseHas('ppb_line_manuscript_states', ['assignment_id'=>1,'wp_status'=>'uncertain']);
        self::assertSame(1, DB::table('ppb_schedule_events')->where('event','line.publish_started')->count());
    }
}
