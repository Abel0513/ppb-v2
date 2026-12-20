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
            ->assertSee('獨家觀點')->assertSee('WP #456')->assertSee('WP #123')->assertSee('未發布')
            ->assertSee('最新上傳時間')->assertDontSee('最新上傳時間（台灣）')
            ->assertDontSee('<th>來源</th>', false)->assertDontSee('<th>版本</th>', false)
            ->assertDontSee('LIFF')->assertDontSee('重發')->assertDontSee('>v2<', false)
            ->assertDontSee('短稿專場')->assertDontSee('無稿賽事')->assertDontSee('禁止顯示')->assertDontSee('unsafe()');
        $this->readOnly($response);
        foreach (['G1', 'A @ H', 'Synthetic 7'] as $keyword) {
            $this->get(self::URL.'?analyst=7&q='.urlencode($keyword))->assertOk()->assertSee('共 1 筆')->assertDontSee('獨家觀點');
        }
        $this->get(self::URL.'?analyst=8&q='.urlencode('觀點'))->assertOk()->assertSee('獨家觀點')->assertDontSee('G1 A @ H');
        $this->get(self::URL.'?analyst=7&q='.urlencode('觀點'))->assertOk()->assertSee('沒有符合條件的長文')->assertSee('colspan="6"', false);
        $this->get(self::URL.'/assignment/2')->assertOk()->assertSee('PRIVATE_8');
        Http::assertNothingSent();
    }

    public function test_only_latest_content_is_accessible_escaped_and_authorized(): void
    {
        $this->fixtures();
        $before = $this->businessSnapshot();
        $response = $this->get(self::URL.'/assignment/1')->assertOk()->assertSee('球評.txt')->assertSee('WP #123')
            ->assertSee('<script>unsafe()</script>')->assertDontSee('<script>unsafe()', false)
            ->assertSee('<img onerror=bad>')->assertDontSee('<img onerror=bad>', false)
            ->assertSee('上傳時間')->assertDontSee('上傳時間（台灣）')->assertDontSee('重發')
            ->assertDontSee('版本紀錄')->assertDontSee('/assignment/1/1')->assertDontSee('第一版')->assertDontSee('不公開加碼');
        $this->readOnly($response);
        $this->get(self::URL.'/assignment/1?version=1')->assertOk()->assertSee('WP #123')->assertDontSee('第一版');
        $this->get(self::URL.'/standalone/1')->assertOk()->assertSee('獨立內文')->assertSee('WP #456')->assertDontSee('第一版');
        foreach (['assignment/1/1', 'assignment/1/2', 'standalone/1/1', 'assignment/1/3', 'assignment/3', 'submission/4', 'standalone/1/2', 'assignment/2/1'] as $path) {
            $this->get(self::URL.'/'.$path)->assertNotFound();
        }
        $this->staff(false);
        $this->get(self::URL)->assertForbidden();
        $this->get(self::URL.'/assignment/1')->assertForbidden();
        self::assertSame($before, $this->businessSnapshot());
        Http::assertNothingSent();
    }

    public function test_v2_uploads_remain_visible_with_only_a_version_or_a_retained_legacy_id(): void
    {
        $this->fixtures();
        DB::table('ppb_submissions')->where('id', 1)->delete();
        $this->get(self::URL.'/assignment/1')->assertOk()->assertSee('WP #123');

        DB::table('ppb_submissions')->where('id', 2)->update(['legacy_source_pick_id' => 12, 'status' => 'submitted']);
        DB::table('ppb_legacy_pick_contents')->insert([
            'game_id' => 1, 'kind' => 'long', 'source_pick_id' => 12, 'legacy_analyst_id' => 82, 'short_analysis' => '歷史原稿',
        ]);
        DB::table('ppb_line_manuscript_states')->insert(['assignment_id' => 2, 'wp_status' => 'published', 'wp_post_id' => 777]);
        $this->get(self::URL)->assertOk()->assertSee('共 3 筆')->assertSee('/assignment/2')->assertDontSee('/legacy/12');
        $this->get(self::URL.'/assignment/2')->assertOk()->assertSee('PRIVATE_8')->assertSee('WP #777')->assertDontSee('歷史原稿');
        $this->get(self::URL.'/legacy/12')->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_imported_submissions_are_excluded_without_querying_any_legacy_tables(): void
    {
        $this->fixtures();
        DB::table('ppb_submissions')->where('id', 2)->update([
            'status' => 'legacy_imported', 'legacy_source_pick_id' => 99, 'analysis_text' => '舊稿',
        ]);
        DB::table('ppb_submissions')->insert([
            'id' => 5, 'game_id' => 1, 'kind' => 'long', 'status' => 'legacy_imported', 'analysis_text' => '無指派舊稿',
        ]);
        DB::enableQueryLog();
        $this->get(self::URL.'?analyst=8')->assertOk()->assertSee('共 1 筆')->assertSee('獨家觀點')
            ->assertDontSee('歷史匯入')->assertDontSee('/assignment/2')->assertDontSee('/submission/5');
        foreach (['legacy/99', 'assignment/2', 'submission/5'] as $path) {
            $this->get(self::URL.'/'.$path)->assertNotFound();
        }
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();
        self::assertStringNotContainsString('ppb_legacy_', implode("\n", $queries));
        Http::assertNothingSent();
    }
}
