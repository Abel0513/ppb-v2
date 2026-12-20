<?php

namespace Tests\Feature;

use App\Models\PpbAccount;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Mockery;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

class LongManuscriptsTest extends TestCase
{
    use LineBusinessFixture;

    private const URL = 'https://v2.csdatw.xyz/admin/manuscripts';

    private function staff(bool $manage = true): void
    {
        $user = Mockery::mock(PpbAccount::class)->makePartial();
        $user->forceFill(['id' => 71, 'is_active' => true, 'name' => 'Staff']);
        $roles = Mockery::mock(BelongsToMany::class);
        $roles->shouldReceive('where')->andReturnSelf();
        $roles->shouldReceive('exists')->andReturn(false);
        $user->shouldReceive('roles')->andReturn($roles);
        $user->shouldReceive('hasPpbPermission')->andReturnUsing(fn ($p) => $p === 'schedules.view' || ($manage && $p === 'schedules.manage'));
        $this->actingAs($user, 'ppb');
    }

    private function fixtures(): void
    {
        $this->businessDatabase();
        DB::statement('CREATE TABLE ppb_legacy_analyst_links (legacy_analyst_id INT, analyst_id INT)');
        DB::statement('CREATE TABLE ppb_legacy_wp_articles (source_pick_id INT, game_id INT, body_text TEXT, wp_post_id INT)');
        DB::table('ppb_games')->insert(['id' => 2, 'matchup_text' => '短稿專場']);
        DB::table('ppb_games')->insert(['id' => 3, 'matchup_text' => '無稿賽事']);
        DB::table('ppb_submissions')->where('id', 3)->update(['game_id' => 2]);
        DB::table('ppb_assignments')->where('id', 3)->update(['game_id' => 2]);
        DB::table('ppb_submissions')->insert(['id' => 4, 'game_id' => 2, 'kind' => 'bonus', 'analysis_text' => '禁止顯示']);
        DB::table('ppb_standalone_posts')->insert([
            'id' => 1, 'submitted_analyst_id' => 7, 'author_analyst_id' => 8, 'category_id' => 1, 'template_id' => 1,
            'title' => '獨家觀點', 'request_id' => 'test', 'content_sha256' => str_repeat('a', 64), 'created_at' => now(),
            'status' => 'published', 'wp_post_id' => 456,
        ]);
        foreach ([
            ['assignment', 1, 'long', 1, 'line_dm', '第一版'],
            ['assignment', 1, 'long', 2, 'republish', '<script>unsafe()</script>'],
            ['standalone', 1, 'standalone', 1, 'liff', '獨立內文'],
            ['assignment', 3, 'pick', 1, 'liff', '不公開短稿'],
            ['assignment', 1, 'bonus', 3, 'liff', '不公開加碼'],
        ] as [$type, $id, $kind, $version, $source, $text]) {
            DB::table('ppb_manuscript_versions')->insert([
                'subject_type' => $type, 'subject_id' => $id, 'kind' => $kind, 'analyst_id' => 7,
                'version_no' => $version, 'source' => $source, 'raw_text' => $text, 'raw_sha256' => hash('sha256', $text),
                'created_at' => now(), 'published_wp_id' => $version === 2 ? 123 : null,
                'adjusted_text' => $version === 2 ? '<img onerror=bad>' : null, 'raw_file_name' => '球評.txt',
            ]);
        }
        $this->staff();
    }

    private function readOnly(TestResponse $response): void
    {
        $main = explode('</main>', explode('<main ', $response->getContent())[1])[0];
        self::assertDoesNotMatchRegularExpression('/<form(?![^>]*method="get")|<textarea|contenteditable|<button(?![^>]*>搜尋)|\/(save|review|delete|edit|publish|republish|create)\b/ui', $main);
    }

    public function test_only_long_articles_with_filters_and_no_mutations(): void
    {
        $this->fixtures();
        $response = $this->get(self::URL)->assertOk()->assertSee('共 3 筆')->assertSee('G1 A @ H')
            ->assertSee('獨家觀點')->assertSee('LIFF')->assertSee('WP #456')->assertSee('重發')->assertSee('v2')
            ->assertDontSee('短稿專場')->assertDontSee('無稿賽事')->assertDontSee('禁止顯示')->assertDontSee('unsafe()');
        $this->readOnly($response);
        foreach (['G1', 'A @ H', 'Synthetic 7'] as $keyword) {
            $this->get(self::URL.'?analyst=7&q='.urlencode($keyword))->assertOk()->assertSee('共 1 筆')->assertDontSee('獨家觀點');
        }
        $this->get(self::URL.'?analyst=8&q='.urlencode('觀點'))->assertOk()->assertSee('獨家觀點')->assertDontSee('G1 A @ H');
        $this->get(self::URL.'?analyst=7&q='.urlencode('觀點'))->assertOk()->assertSee('沒有符合條件的長文');
        $this->get(self::URL.'/assignment/2')->assertOk()->assertSee('PRIVATE_8');
        Http::assertNothingSent();
    }

    public function test_version_scope_escaping_and_authorization(): void
    {
        $this->fixtures();
        $before = $this->businessSnapshot();
        $response = $this->get(self::URL.'/assignment/1')->assertOk()->assertSee('球評.txt')->assertSee('WP #123')
            ->assertSee('<script>unsafe()</script>')->assertDontSee('<script>unsafe()', false)
            ->assertSee('<img onerror=bad>')->assertDontSee('<img onerror=bad>', false)
            ->assertSee('/assignment/1/1')->assertDontSee('第一版')->assertDontSee('不公開加碼');
        $this->readOnly($response);
        $this->get(self::URL.'/assignment/1/1')->assertOk()->assertSee('第一版')->assertSee('LINE')->assertSee('未發布')->assertDontSee('WP #123');
        $this->get(self::URL.'/standalone/1')->assertOk()->assertSee('獨立內文')->assertSee('WP #456')->assertDontSee('第一版');
        foreach (['assignment/1/3', 'assignment/3', 'submission/4', 'standalone/1/2', 'assignment/2/1'] as $path) {
            $this->get(self::URL.'/'.$path)->assertNotFound();
        }
        $this->staff(false);
        $this->get(self::URL)->assertForbidden();
        $this->get(self::URL.'/assignment/1/1')->assertForbidden();
        self::assertSame($before, $this->businessSnapshot());
        Http::assertNothingSent();
    }

    public function test_version_only_and_replaced_import_keep_distinct_bodies_and_wp_ids(): void
    {
        $this->fixtures();
        DB::table('ppb_submissions')->where('id', 1)->delete();
        $this->get(self::URL.'/assignment/1')->assertOk()->assertSee('WP #123');

        DB::table('ppb_submissions')->where('id', 2)->update(['legacy_source_pick_id' => 12, 'status' => 'submitted']);
        DB::table('ppb_legacy_pick_contents')->insert([
            'game_id' => 1, 'kind' => 'long', 'source_pick_id' => 12, 'legacy_analyst_id' => 82, 'short_analysis' => '歷史原稿',
        ]);
        DB::table('ppb_line_manuscript_states')->insert(['assignment_id' => 2, 'wp_status' => 'published', 'wp_post_id' => 777]);
        $this->get(self::URL)->assertOk()->assertSee('共 4 筆')->assertSee('/assignment/2')->assertSee('/legacy/12');
        $this->get(self::URL.'/assignment/2')->assertOk()->assertSee('PRIVATE_8')->assertSee('WP #777')->assertDontSee('歷史原稿');
        $this->get(self::URL.'/legacy/12')->assertOk()->assertSee('歷史原稿')->assertDontSee('PRIVATE_8')->assertDontSee('WP #777');
        Http::assertNothingSent();
    }

    public function test_historical_picks_with_and_without_linked_submissions_or_saved_text(): void
    {
        $this->fixtures();
        DB::table('ppb_submissions')->where('id', 2)->update(['status' => 'legacy_imported', 'legacy_source_pick_id' => 99, 'analysis_text' => null]);
        DB::table('ppb_legacy_analyst_links')->insert(['legacy_analyst_id' => 81, 'analyst_id' => 8]);
        foreach ([98, 99] as $id) {
            DB::table('ppb_legacy_pick_contents')->insert(['game_id' => 1, 'kind' => 'long', 'legacy_analyst_id' => 81,
                'source_pick_id' => $id, 'recommend_pick' => 'https://example.org/'.$id]);
        }
        DB::table('ppb_legacy_wp_articles')->insert(['source_pick_id' => 99, 'game_id' => 1, 'wp_post_id' => 333, 'body_text' => '已封存內文']);
        $this->get(self::URL.'?analyst=8')->assertOk()->assertSee('共 3 筆')->assertSee('歷史匯入')->assertDontSee('/assignment/2');
        $this->get(self::URL.'/legacy/99')->assertOk()->assertSee('已封存內文')->assertSee('WP #333');
        $this->get(self::URL.'/legacy/98')->assertOk()->assertSee('未留存原文')->assertSee('https://example.org/98')->assertDontSee('WP #333');
        Http::assertNothingSent();
    }
}
