<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LongNumberLiveDraftTest extends TestCase
{
    private array $post = [];

    private array $template = [];

    private array $numbers = [];

    private int $deleteCount = 0;

    private int $dateCount = 0;

    private int $reads = 0;

    private string $drift = 'natural';

    private ?string $tamper = null;

    private int $tamperAfterReads = 1;

    private bool $failPush = false;

    private string $password;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:', 'database.connections.sqlite.url' => null, 'cache.default' => 'array', 'session.driver' => 'array']);
        DB::purge('sqlite');
        Storage::fake('local');
        $this->password = bin2hex(random_bytes(20));
        config(['ppb_line.wp_site' => 'https://csdatw.com', 'ppb_line.wp_user' => 'synthetic-user', 'ppb_line.wp_app_password' => $this->password, 'ppb_line.mode' => 'test', 'ppb_line.long_number_swap_enabled' => false]);
        Http::swap((new Factory)->preventStrayRequests());
        $tree = [['id' => 'sibling', 'settings' => ['numeric' => 17]], ['id' => 'section', 'elements' => [['id' => 'other'], ['id' => '2fbce247', 'elType' => 'widget', 'widgetType' => 'text-editor', 'settings' => ['editor' => '<article>{{content}}</article>']]]]];
        $this->template = ['id' => 20855, 'author' => 17, 'meta' => ['_elementor_data' => json_encode($tree, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), '_elementor_page_settings' => []]];
    }

    private function fake(): void
    {
        Http::fake(function ($r) {
            self::assertSame(0, DB::transactionLevel());
            self::assertStringNotContainsString('openai', $r->url());
            self::assertStringNotContainsString('elementor/cache', $r->url());
            $path = parse_url($r->url(), PHP_URL_PATH);
            if ($r->method() === 'GET' && $path === '/wp-json/wp/v2/elementor_library/20855') {
                return Http::response($this->template);
            }
            if ($r->method() === 'POST' && $path === '/wp-json/yl/v1/clone-from-template') {
                self::assertSame('draft', $r['post_status']);
                self::assertSame(17, $r['post_author']);
                if (! isset($r['target_post_id'])) {
                    self::assertStringStartsWith('ppb-v2-longnumber-test-', $r['slug']);
                    $this->post = ['id' => 301, 'author' => 17, 'status' => 'draft', 'slug' => $r['slug'], 'link' => 'https://csdatw.com/?p=301', 'title' => ['raw' => $r['post_title']],
                        'date' => '2026-12-10T10:00:00', 'date_gmt' => '2026-12-10T02:00:00', 'content' => ['raw' => '', 'rendered' => ''], 'meta' => ['_elementor_page_settings' => []]];
                } else {
                    self::assertSame(301, $r['target_post_id']);
                }
                $tree = json_decode($this->template['meta']['_elementor_data'], true);
                $editor = str_replace('{{content}}', $r['replacements']['{{content}}'], $tree[1]['elements'][1]['settings']['editor']);
                $tree[1]['elements'][1]['settings']['editor'] = $editor;
                $this->post['meta']['_elementor_data'] = json_encode($tree, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
                $this->post['content']['rendered'] = '<main>'.$editor.'</main>';
                $this->post['title']['raw'] = $r['post_title'];
                if (isset($r['target_post_id'])) {
                    preg_match('/運彩編號([0-9]+)｜/u', $editor, $m);
                    $this->numbers[] = $m[1];
                    if ($this->drift === 'natural') {
                        $this->post['date'] = '2026-12-10T10:00:06';
                        $this->post['date_gmt'] = '2026-12-10T02:00:06';
                    } elseif ($this->drift === 'controlled' && $this->post['date'] < '2026-12-10') {
                        $this->post['date'] = '2026-12-10T10:00:00';
                        $this->post['date_gmt'] = '2026-12-10T02:00:00';
                    }
                    if ($this->failPush) {
                        $this->failPush = false;

                        return Http::response(['private' => $this->password], 500);
                    }
                }

                return Http::response(['post_id' => 301]);
            }
            if ($r->method() === 'GET' && $path === '/wp-json/wp/v2/posts/301') {
                $this->reads++;
                if ($this->reads >= $this->tamperAfterReads) {
                    if ($this->tamper === 'author') {
                        $this->post['author'] = 99;
                    }
                    if ($this->tamper === 'published') {
                        $this->post['status'] = 'publish';
                    }
                    if ($this->tamper === 'id') {
                        $this->post['id'] = 999;
                    }
                    if ($this->tamper === 'title') {
                        $this->post['title']['raw'] = 'not ours';
                    }
                    if ($this->tamper === 'slug') {
                        $this->post['slug'] = 'not-ours';
                    }

                }

                return Http::response($this->post);
            }
            if ($r->method() === 'POST' && $path === '/wp-json/wp/v2/posts/301') {
                self::assertSame(['date', 'date_gmt'], array_keys($r->data()));
                $this->dateCount++;
                $this->post['date'] = $r['date'];
                $this->post['date_gmt'] = $r['date_gmt'];

                return Http::response(['id' => 301]);
            }
            if ($r->method() === 'DELETE' && $path === '/wp-json/wp/v2/posts/301') {
                self::assertSame('force=true', parse_url($r->url(), PHP_URL_QUERY));
                self::assertSame('draft', $this->post['status']);
                self::assertStringStartsWith('ppb-v2-longnumber-test-', $this->post['slug']);
                $this->deleteCount++;

                return Http::response(['deleted' => true]);
            }
            self::fail('Unexpected WP operation');
        });
    }

    public function test_live_draft_without_confirm_only_describes_plan_and_has_zero_http_or_sql(): void
    {
        $queries = [];
        DB::listen(function ($q) use (&$queries) {
            $queries[] = $q->sql;
        });
        self::assertSame(0, Artisan::call('ppb:long-number-live-draft-test'));
        self::assertStringContainsString('--confirm', Artisan::output());
        Http::assertNothingSent();
        self::assertSame([], $queries);
    }

    public static function badConfig(): array
    {
        return [['ppb_line.wp_site', 'https://other.invalid'], ['ppb_line.wp_user', ''], ['ppb_line.wp_app_password', '']];
    }

    #[DataProvider('badConfig')]
    public function test_live_draft_preflight_failure_has_zero_http_writes(string $key, string $value): void
    {
        config([$key => $value]);
        self::assertSame(1, Artisan::call('ppb:long-number-live-draft-test', ['--confirm' => true]));
        self::assertStringContainsString('DRAFT_CONFIG_INVALID', Artisan::output());
        Http::assertNothingSent();
    }

    public function test_live_draft_full_sequence_reuses_production_publisher_and_cleans_own_draft(): void
    {
        $this->fake();
        $queries = [];
        DB::listen(function ($q) use (&$queries) {
            $queries[] = $q->sql;
        });
        self::assertSame(0, Artisan::call('ppb:long-number-live-draft-test', ['--confirm' => true]));
        $out = Artisan::output();
        foreach (['LIVE_DRAFT_ID 301', 'VERIFY_IDENTITY_MATCH YES', 'VERIFY_ELEMENTOR_MATCH YES', 'VERIFY_RENDER_NUMBERS ["335"] EXPECTED ["335"]', 'VERIFY_RENDER_NUMBERS ["336"] EXPECTED ["336"]', 'VERIFY_RENDER_NUMBERS ["8888"] EXPECTED ["8888"]', 'PASS repeat same number exact WP write count', 'PASS three per-update backups', 'DATE_RESTORE_WRITES 1', 'TEST_DRAFT_DELETED 301', 'RESULT: LIVE_DRAFT_DATE_RESTORE_EXERCISED_PASS'] as $line) {
            self::assertStringContainsString($line, $out);
        }
        self::assertSame(['335', '336', '8888'], $this->numbers);
        self::assertSame(1, $this->deleteCount);
        self::assertSame(3, $this->dateCount);
        self::assertSame([], $queries);
        self::assertFalse(config('ppb_line.long_number_swap_enabled'));
        self::assertStringNotContainsString($this->password, $out);
        self::assertStringNotContainsString('Authorization', $out);
        self::assertStringNotContainsString('synthetic-user', $out);
        self::assertCount(3, Storage::disk('local')->files('long-number-backups'));
    }

    public function test_live_draft_controlled_date_drift_is_exercised_only_on_own_draft(): void
    {
        $this->drift = 'controlled';
        $this->fake();
        self::assertSame(0, Artisan::call('ppb:long-number-live-draft-test', ['--confirm' => true]));
        $out = Artisan::output();
        self::assertStringContainsString('CONTROLLED_DRAFT_DATE_DRIFT_CONFIRMED', $out);
        self::assertStringContainsString('DATE_RESTORE_WRITES 1', $out);
        self::assertSame(['335', '336', '8888', '335'], $this->numbers);
        self::assertSame(1, $this->deleteCount);
        self::assertSame(2, $this->dateCount);
    }

    public function test_live_draft_midway_failure_compensates_and_still_deletes_without_secret_output(): void
    {
        $this->failPush = true;
        $this->fake();
        self::assertSame(1, Artisan::call('ppb:long-number-live-draft-test', ['--confirm' => true]));
        $out = Artisan::output();
        self::assertStringContainsString('RESULT: FAIL SWAP_PUSH_FAILED', $out);
        self::assertSame(1, $this->deleteCount);
        self::assertSame(['335', '8888'], $this->numbers);
        self::assertStringNotContainsString($this->password, $out);
    }

    public function test_live_draft_fails_instead_of_claiming_date_restore_was_exercised_when_clone_preserves_dates(): void
    {
        $this->drift = 'none';
        $this->fake();
        self::assertSame(1, Artisan::call('ppb:long-number-live-draft-test', ['--confirm' => true]));
        $out = Artisan::output();
        self::assertStringContainsString('DRAFT_DATE_PATH_NOT_EXERCISED', $out);
        self::assertStringContainsString('DATE_RESTORE_WRITES 0', $out);
        self::assertSame(1, $this->deleteCount);
    }

    public function test_live_draft_stops_all_writes_and_deletion_if_own_draft_becomes_published_mid_run(): void
    {
        $this->tamper = 'published';
        $this->tamperAfterReads = 6;
        $this->fake();
        self::assertSame(1, Artisan::call('ppb:long-number-live-draft-test', ['--confirm' => true]));
        self::assertStringContainsString('DRAFT_OWNERSHIP_FAILED', Artisan::output());
        self::assertSame(0, $this->deleteCount);
        self::assertSame(0, $this->dateCount);
        self::assertSame(['335'], $this->numbers);
        Http::assertNotSent(fn ($r) => $r->method() === 'DELETE');
    }

    public static function foreignPosts(): array
    {
        return [['published'], ['id'], ['title'], ['slug'], ['author']];
    }

    #[DataProvider('foreignPosts')]
    public function test_live_draft_foreign_or_published_post_is_never_updated_or_deleted(string $tamper): void
    {
        $this->tamper = $tamper;
        $this->fake();
        self::assertSame(1, Artisan::call('ppb:long-number-live-draft-test', ['--confirm' => true]));
        self::assertStringContainsString('DRAFT_OWNERSHIP_FAILED', Artisan::output());
        self::assertSame(0, $this->deleteCount);
        self::assertSame([], $this->numbers);
        Http::assertNotSent(fn ($r) => $r->method() === 'DELETE' || ($r->method() === 'POST' && isset($r['target_post_id'])));
    }
}
