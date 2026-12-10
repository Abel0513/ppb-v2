<?php

namespace Tests\Feature;

use App\Models\PpbGame;
use App\Services\Ppb\Line\HttpLongNumberWp;
use App\Services\Ppb\Line\LineManuscriptEffects;
use App\Services\Ppb\Line\LongNumberDocument;
use App\Services\Ppb\Line\LongNumberException;
use App\Services\Ppb\Line\LongNumberSwap;
use App\Services\Ppb\Line\LongNumberWp;
use App\Services\Ppb\ScheduleVersion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

/** All posts are synthetic; every HTTP request is prohibited unless explicitly faked. */
class LongNumberSwapTest extends TestCase
{
    use LineBusinessFixture;

    private FakeLongNumberWp $wp;

    private string $originalMeta;

    private function prepare(bool $baseline = true): void
    {
        $this->businessDatabase();
        Storage::fake('local');
        // Only one active long publication is eligible; historical other assignments stay untouched.
        DB::table('ppb_assignments')->where('id', 2)->update(['status' => 'cancelled']);
        DB::table('ppb_line_manuscript_states')->insert(['assignment_id' => 1, 'wp_status' => 'published', 'wp_post_id' => 301, 'wp_site' => 'https://csdatw.com', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('ppb_publications')->insert(['game_id' => 1, 'wp_site' => 'https://csdatw.com', 'wp_post_id' => '301', 'status' => 'published', 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('ppb_games')->where('id', 1)->update(['wp_locked_at' => now()]);
        DB::table('ppb_schedule_events')->insert(['game_id' => 1, 'event' => 'line.publish_verified', 'detail_json' => json_encode(['assignment_id' => 1, 'post_id' => 301, 'placeholder_number' => true]), 'created_at' => now()]);
        config(['ppb_line.long_number_swap_enabled' => true, 'ppb_line.mode' => 'production', 'ppb_line.provider_id' => '200', 'ppb_line.channel_id' => '201', 'ppb_line.wp_publish_enabled' => true]);
        $this->wp = new FakeLongNumberWp;
        $this->app->instance(LongNumberWp::class, $this->wp);
        $this->originalMeta = $this->wp->p['meta']['_elementor_data'];
        if ($baseline) {
            $this->remember();
        }
    }

    private function remember(): void
    {
        app(LongNumberSwap::class)->remember(PpbGame::findOrFail(1), 1, $this->wp->p, FakeLongNumberWp::CONTENT, $this->wp->p['title']['raw']);
        Storage::disk('local')->assertExists('long-number-baselines/301.json');
    }

    private function change(?string $n = '12345', ?string $version = null): array
    {
        $g = PpbGame::findOrFail(1);

        return app(LongNumberSwap::class)->change($g, $n, [], [], $version ?? ScheduleVersion::game($g));
    }

    private function rejected(?string $n, string $code): void
    {
        try {
            $this->change($n);
            self::fail('Expected guarded rejection '.$code);
        } catch (ValidationException $e) {
            self::assertStringContainsString($code, $e->errors()['lottery_no'][0]);
        }
    }

    public function test_number_only_bytes_identity_dates_backup_and_no_gpt(): void
    {
        $this->prepare();
        $old = $this->wp->p;
        $this->wp->moveDate = true;
        $before = DB::table('ppb_submissions')->get()->toJson();
        self::assertSame(['status' => 'published'], $this->change());
        self::assertSame(str_replace('8888', '12345', $this->originalMeta), $this->wp->p['meta']['_elementor_data']);
        self::assertSame(str_replace('8888', '12345', $old['title']['raw']), $this->wp->p['title']['raw']);
        foreach (['id', 'slug', 'link', 'author', 'status', 'date', 'date_gmt'] as $k) {
            self::assertSame($old[$k], $this->wp->p[$k]);
        }
        self::assertSame(1, $this->wp->pushes);
        self::assertSame(1, $this->wp->dateWrites);
        self::assertSame('12345', PpbGame::find(1)->lotteryNumber());
        self::assertSame('published', DB::table('ppb_line_manuscript_states')->where('assignment_id', 1)->value('wp_status'));
        self::assertSame($before, DB::table('ppb_submissions')->get()->toJson());
        $files = Storage::disk('local')->files('long-number-backups');
        self::assertCount(1, $files);
        $saved = json_decode(Storage::disk('local')->get($files[0]), true);
        self::assertSame($this->originalMeta, $saved['before']['elementor']);
        self::assertSame(0600, fileperms(Storage::disk('local')->path($files[0])) & 0777);
        Http::assertNothingSent();
    }

    public function test_same_number_is_idempotent_and_owned_clear_restores_only_number(): void
    {
        $this->prepare();
        $original = $this->wp->p;
        $this->change();
        $count = DB::table('ppb_schedule_events')->count();
        $reads = $this->wp->reads;
        self::assertSame(['status' => 'unchanged'], $this->change());
        self::assertSame(1, $this->wp->pushes);
        self::assertSame($reads, $this->wp->reads);
        self::assertSame($count, DB::table('ppb_schedule_events')->count());
        self::assertTrue(app(LongNumberSwap::class)->canClear(PpbGame::find(1)));
        $this->change(null);
        self::assertSame($original, $this->wp->p);
        self::assertNull(PpbGame::find(1)->lotteryNumber());
    }

    public static function blockedPosts(): array
    {
        return [
            'raw content' => ['raw', 'SWAP_RAW_CONTENT'], 'rendered mismatch' => ['rendered', 'SWAP_RENDERED_MISMATCH'],
            'manual sibling' => ['layout', 'SWAP_MANUAL_LAYOUT'], 'duplicate widget' => ['duplicate', 'SWAP_WIDGET_STRUCTURE'],
            'changed body' => ['body', 'SWAP_MANUAL_CONTENT'], 'changed title' => ['title', 'SWAP_MANUAL_CONTENT'],
            'changed old number' => ['number', 'SWAP_MANUAL_CONTENT'], 'custom page settings' => ['page', 'SWAP_PAGE_SETTINGS'],
            'style text' => ['style', 'SWAP_CSS_POLLUTION'], 'bare CSS' => ['css', 'SWAP_CSS_POLLUTION'],
            'template drift' => ['template', 'SWAP_MANUAL_LAYOUT'],
        ];
    }

    #[DataProvider('blockedPosts')]
    public function test_each_blocker_prevents_any_wp_or_business_write(string $change, string $code): void
    {
        $this->prepare();
        $before = DB::table('ppb_games')->get()->toJson();
        $state = DB::table('ppb_line_manuscript_states')->get()->toJson();
        $tree = json_decode($this->wp->p['meta']['_elementor_data'], true);
        switch ($change) {
            case 'raw':$this->wp->p['content']['raw'] = 'manual';
                break;
            case 'rendered':$this->wp->p['content']['rendered'] = 'different';
                break;
            case 'layout':$tree[0]['settings']['manual'] = true;
                break;
            case 'duplicate':$tree[] = $tree[1]['elements'][1];
                break;
            case 'body':case 'number':case 'style':case 'css':
                $tree[1]['elements'][1]['settings']['editor'] = str_replace('原文 A &lt; B', match ($change) {
                    'body' => '人工改稿','number' => '原文 A &lt; B','style' => 'style leaked','css' => 'yl-post-card { color:red; }'
                }, $tree[1]['elements'][1]['settings']['editor']);
                if ($change === 'number') {
                    $tree[1]['elements'][1]['settings']['editor'] = str_replace('8888', '9999', $tree[1]['elements'][1]['settings']['editor']);
                }break;
            case 'title':$this->wp->p['title']['raw'] .= ' manual';
                break;
            case 'page':$this->wp->p['meta']['_elementor_page_settings'] = ['background' => 'red'];
                break;
            case 'template':$this->wp->t['meta']['_elementor_data'] = str_replace('sibling', 'changed', $this->wp->t['meta']['_elementor_data']);
                break;
        }
        if (in_array($change, ['layout', 'duplicate', 'body', 'number', 'style', 'css'], true)) {
            $this->wp->setTree($tree);
        }
        $this->rejected('12345', $code);
        self::assertSame(0, $this->wp->pushes);
        self::assertSame($before, DB::table('ppb_games')->get()->toJson());
        self::assertSame($state, DB::table('ppb_line_manuscript_states')->get()->toJson());
        Http::assertNothingSent();
        foreach (DB::table('ppb_schedule_events')->where('event', 'line.number_swap_blocked')->pluck('detail_json') as $json) {
            self::assertSame(['code' => $code], json_decode($json, true));
        }
    }

    public static function invalidNumbers(): array
    {
        return [[''], [' '], ['123 45'], ['<b>123</b>'], ['8888'], ['188889'], [str_repeat('1', 256)], ['12A']];
    }

    #[DataProvider('invalidNumbers')]
    public function test_invalid_number_is_rejected_without_reads_or_writes(string $n): void
    {
        $this->prepare();
        $reads = $this->wp->reads;
        $this->rejected($n, 'SWAP_NUMBER_INVALID');
        self::assertSame($reads, $this->wp->reads);
        self::assertSame(0, $this->wp->pushes);
    }

    public function test_missing_baseline_and_unowned_clear_are_blocked(): void
    {
        $this->prepare(false);
        $this->rejected('12345', 'SWAP_BASELINE_MISSING');
        self::assertSame(0, $this->wp->pushes);
        DB::table('ppb_games')->where('id', 1)->update(['notes' => json_encode(['lottery_no' => '12345'])]);
        $this->rejected(null, 'SWAP_CLEAR_NOT_OWNED');
        self::assertSame(0, $this->wp->pushes);
    }

    public static function busyStates(): array
    {
        return [['processing'], ['uncertain']];
    }

    #[DataProvider('busyStates')]
    public function test_unresolved_publication_is_never_retried(string $status): void
    {
        $this->prepare();
        DB::table('ppb_line_manuscript_states')->where('assignment_id', 1)->update(['wp_status' => $status]);
        $this->rejected('12345', 'SWAP_PUBLICATION_BUSY');
        self::assertSame(0, $this->wp->pushes);
    }

    public function test_unknown_write_result_is_compensated_from_private_backup(): void
    {
        $this->prepare();
        $old = $this->wp->p;
        $this->wp->failFirstPush = true;
        $this->rejected('12345', 'SWAP_PUSH_FAILED');
        self::assertSame($old, $this->wp->p);
        self::assertNull(PpbGame::find(1)->lotteryNumber());
        self::assertSame(2, $this->wp->pushes);
        self::assertSame('published', DB::table('ppb_line_manuscript_states')->where('assignment_id', 1)->value('wp_status'));
    }

    public function test_restore_failure_keeps_uncertain_claim_and_never_retries(): void
    {
        $this->prepare();
        $this->wp->failEveryPush = true;
        $this->rejected('12345', 'SWAP_RESTORE_UNCERTAIN');
        self::assertSame(2, $this->wp->pushes);
        self::assertSame('uncertain', DB::table('ppb_line_manuscript_states')->where('assignment_id', 1)->value('wp_status'));
        $this->rejected('12345', 'SWAP_PUBLICATION_BUSY');
        self::assertSame(2, $this->wp->pushes);
    }

    public function test_date_restore_failure_stays_uncertain_even_after_compensation(): void
    {
        $this->prepare();
        $this->wp->moveDate = true;
        $this->wp->failDate = true;
        $this->rejected('12345', 'SWAP_RESTORE_UNCERTAIN');
        self::assertSame(1, $this->wp->dateWrites);
        self::assertSame(2, $this->wp->pushes);
        self::assertSame('uncertain', DB::table('ppb_line_manuscript_states')->where('assignment_id', 1)->value('wp_status'));
    }

    public function test_post_identity_verification_failure_restores_and_blocks_uncertain(): void
    {
        $this->prepare();
        $this->wp->wrongId = true;
        $this->rejected('12345', 'SWAP_RESTORE_UNCERTAIN');
        self::assertSame(2, $this->wp->pushes);
        self::assertSame('uncertain', DB::table('ppb_line_manuscript_states')->where('assignment_id', 1)->value('wp_status'));
    }

    public function test_slug_verification_failure_is_compensated(): void
    {
        $this->prepare();
        $old = $this->wp->p;
        $this->wp->wrongSlug = true;
        $this->rejected('12345', 'SWAP_VERIFY_FAILED');
        self::assertSame($old, $this->wp->p);
        self::assertSame(2, $this->wp->pushes);
    }

    public function test_backups_are_pruned_to_latest_thirty(): void
    {
        $this->prepare();
        foreach (range(1, 32) as $i) {
            Storage::disk('local')->put('long-number-backups/0000-'.sprintf('%03d', $i).'.json', 'synthetic', ['visibility' => 'private']);
        }$this->change();
        self::assertCount(30, Storage::disk('local')->files('long-number-backups'));
        Storage::disk('local')->assertMissing('long-number-backups/0000-001.json');
    }

    public function test_stale_revision_rolls_back_local_claim_before_wp_write(): void
    {
        $this->prepare();
        $this->rejectedWithStaleVersion();
        self::assertSame(0, $this->wp->pushes);
        self::assertNull(PpbGame::find(1)->lotteryNumber());
        self::assertSame('published', DB::table('ppb_line_manuscript_states')->where('assignment_id', 1)->value('wp_status'));
    }

    private function rejectedWithStaleVersion(): void
    {
        try {
            $this->change('12345', str_repeat('0', 64));
            self::fail('Stale token accepted');
        } catch (ValidationException $e) {
            self::assertStringContainsString('SWAP_FAILED', $e->errors()['lottery_no'][0]);
        }
    }

    public function test_verified_normal_publication_captures_baseline_only_when_enabled(): void
    {
        // Exercise the real publish integration, not a manually adopted preexisting WP post.
        $this->businessDatabase();
        Storage::fake('local');
        $this->sendManuscript(1, true)->assertOk();
        config(['ppb_line.long_number_swap_enabled' => true, 'ppb_line.mode' => 'production', 'ppb_line.provider_id' => '200', 'ppb_line.channel_id' => '201',
            'ppb_line.wp_publish_enabled' => true, 'ppb_line.wp_site' => 'https://csdatw.com', 'ppb_line.wp_user' => 'synthetic', 'ppb_line.wp_app_password' => bin2hex(random_bytes(16))]);
        $wp = new FakeLongNumberWp;
        $this->app->instance(LongNumberWp::class, $wp);
        Http::fake(function ($r) use ($wp) {
            self::assertSame(0, DB::transactionLevel());
            if ($r->method() === 'POST' && str_ends_with($r->url(), '/clone-from-template')) {
                $wp->p['title']['raw'] = $r['post_title'];
                $tree = json_decode($wp->p['meta']['_elementor_data'], true);
                $tree[1]['elements'][1]['settings']['editor'] = '<article>'.$r['replacements']['{{content}}'].'</article>';
                $wp->setTree($tree);

                return Http::response(['post_id' => 301]);
            }
            if ($r->method() === 'GET' && str_contains($r->url(), '/posts/301')) {
                return Http::response($wp->p);
            }
            self::fail('Unexpected external call');
        });
        app(LineManuscriptEffects::class)->run(1, 'long');
        self::assertSame('published', DB::table('ppb_line_manuscript_states')->where('assignment_id', 1)->value('wp_status'));
        Storage::disk('local')->assertExists('long-number-baselines/301.json');
        Http::assertSentCount(2);
    }

    public static function placeholderCounts(): array
    {
        return [['沒有佔位'], ['運彩編號8888｜ 比賽8888'], ['運彩編號9999｜ 比賽']];
    }

    #[DataProvider('placeholderCounts')]
    public function test_placeholder_must_appear_exactly_once_in_the_expected_header(string $editor): void
    {
        $this->prepare(false);
        $tree = json_decode($this->wp->p['meta']['_elementor_data'], true);
        $tree[1]['elements'][1]['settings']['editor'] = $editor;
        $this->wp->setTree($tree);
        $doc = app(LongNumberDocument::class);
        try {
            $doc->replace($doc->snapshot($this->wp->p), '8888', '12345');
            self::fail('Invalid placeholder accepted');
        } catch (LongNumberException $e) {
            self::assertSame('SWAP_PLACEHOLDER_COUNT', $e->reason);
        }self::assertSame(0, $this->wp->pushes);
    }

    public function test_backup_write_failure_precedes_database_claim_and_http_write(): void
    {
        $this->prepare();
        $disk = Storage::disk('local');
        $proxy = \Mockery::mock($disk);
        $proxy->shouldReceive('put')->withArgs(fn ($path) => str_starts_with($path, 'long-number-backups/'))->andReturn(false);
        Storage::shouldReceive('disk')->with('local')->andReturn($proxy);
        $before = DB::table('ppb_games')->get()->toJson();
        $this->rejected('12345', 'SWAP_BACKUP_FAILED');
        self::assertSame($before, DB::table('ppb_games')->get()->toJson());
        self::assertSame(0, $this->wp->pushes);
    }

    public function test_changed_claim_cannot_send_or_compensate_over_a_later_worker(): void
    {
        $this->prepare();
        $this->wp->onSecondPost = function () {
            DB::table('ppb_line_manuscript_states')->where('assignment_id', 1)->update(['wp_status' => 'uncertain', 'wp_request_id' => null]);
        };
        $this->rejected('12345', 'SWAP_RESTORE_UNCERTAIN');
        self::assertSame(0, $this->wp->pushes);
        self::assertSame('uncertain', DB::table('ppb_line_manuscript_states')->where('assignment_id', 1)->value('wp_status'));
    }

    public function test_http_contract_uses_only_owner_confirmed_endpoints_and_never_global_cache_or_gpt(): void
    {
        $this->prepare();
        config(['ppb_line.wp_site' => 'https://csdatw.com', 'ppb_line.wp_user' => 'synthetic', 'ppb_line.wp_app_password' => bin2hex(random_bytes(16))]);
        Http::fake(function ($r) {
            self::assertSame(0, DB::transactionLevel());
            self::assertNotSame('DELETE', $r->method());
            if ($r->method() === 'GET' && str_contains($r->url(), '/posts/301?context=edit')) {
                return Http::response($this->wp->p);
            }
            if ($r->method() === 'GET' && str_contains($r->url(), '/elementor_library/20855?context=edit')) {
                return Http::response($this->wp->t);
            }
            if ($r->method() === 'POST' && str_ends_with($r->url(), '/clone-from-template')) {
                self::assertSame(301, $r['target_post_id']);
                self::assertSame(20855, $r['template_id']);
                self::assertSame('publish', $r['post_status']);
                self::assertSame(17, $r['post_author']);
                self::assertSame('v2-line-1', $r['slug']);
                self::assertSame('A < B', $r['post_title']);
                self::assertSame(['{{content}}' => 'unchanged <b>bytes</b>'], $r['replacements']);

                return Http::response(['post_id' => 301]);
            }
            if ($r->method() === 'POST' && str_ends_with($r->url(), '/posts/301')) {
                self::assertSame(['date' => 'local', 'date_gmt' => 'gmt'], $r->data());

                return Http::response(['id' => 301]);
            }
            self::fail('Unexpected external request');
        });
        $api = app(HttpLongNumberWp::class);
        $post = app(LongNumberDocument::class)->snapshot($api->post(301));
        self::assertSame(20855, $api->template()['id']);
        self::assertSame(301, $api->push(301, $post, 'unchanged <b>bytes</b>', 'A < B'));
        $api->dates(301, 'local', 'gmt');
        Http::assertSentCount(4);
        Http::assertNotSent(fn ($r) => $r->method() === 'DELETE' || str_contains($r->url(), 'elementor/cache') || str_contains($r->url(), 'openai'));
    }

    public function test_http_adapter_refuses_different_returned_post_id(): void
    {
        $this->prepare();
        config(['ppb_line.wp_site' => 'https://csdatw.com', 'ppb_line.wp_user' => 'synthetic', 'ppb_line.wp_app_password' => bin2hex(random_bytes(16))]);
        Http::fake(['*' => Http::response(['post_id' => 999])]);
        try {
            app(HttpLongNumberWp::class)->push(301, app(LongNumberDocument::class)->snapshot($this->wp->p), 'bytes', 'title');
            self::fail('Wrong post ID accepted');
        } catch (LongNumberException $e) {
            self::assertSame('LINE_WP_ID_MISMATCH', $e->reason);
        }Http::assertSentCount(1);
    }

    public function test_flag_off_does_not_acquire_baseline_or_use_number_only_adapter(): void
    {
        $this->prepare(false);
        config(['ppb_line.long_number_swap_enabled' => false]);
        $this->rememberOff();
        $this->rejected('12345', 'SWAP_UNAVAILABLE');
        self::assertSame(0, $this->wp->pushes);
        self::assertSame(0, $this->wp->reads);
    }

    private function rememberOff(): void
    {
        app(LongNumberSwap::class)->remember(PpbGame::find(1), 1, $this->wp->p, FakeLongNumberWp::CONTENT, $this->wp->p['title']['raw']);
        Storage::disk('local')->assertMissing('long-number-baselines/301.json');
    }
}

final class FakeLongNumberWp implements LongNumberWp
{
    public const CONTENT = '<div class="ppb-long-start">運彩編號8888｜ A@H</div><div style="margin:20px 0">原文 A &lt; B</div><div class="ppb-long-end">署名</div>';

    public array $p;

    public array $t;

    public int $pushes = 0;

    public int $dateWrites = 0;

    public int $reads = 0;

    public int $postReads = 0;

    public $onSecondPost = null;

    public bool $moveDate = false;

    public bool $failDate = false;

    public bool $failFirstPush = false;

    public bool $failEveryPush = false;

    public bool $wrongId = false;

    public bool $wrongSlug = false;

    public function __construct()
    {
        $tree = [['id' => 'sibling', 'settings' => ['label' => 'keep / 空白 & < >'], 'elements' => []], ['id' => 'section', 'elements' => [['id' => 'other', 'settings' => []], ['id' => '2fbce247', 'elType' => 'widget', 'widgetType' => 'text-editor', 'settings' => ['editor' => '<article>{{content}}</article>']]]]];
        $this->t = ['id' => 20855, 'meta' => ['_elementor_data' => json_encode($tree, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), '_elementor_page_settings' => []]];
        $tree[1]['elements'][1]['settings']['editor'] = '<article>'.self::CONTENT.'</article>';
        $this->p = ['id' => 301, 'author' => 17, 'status' => 'publish', 'slug' => 'v2-line-1', 'link' => 'https://csdatw.com/v2-line-1/',
            'date' => '2026-12-10T10:00:00', 'date_gmt' => '2026-12-10T02:00:00', 'title' => ['raw' => '運彩編號8888｜ A < B & C'],
            'content' => ['raw' => '', 'rendered' => ''], 'meta' => ['_elementor_page_settings' => []]];
        $this->setTree($tree);
    }

    public function setTree(array $tree): void
    {
        $this->p['meta']['_elementor_data'] = json_encode($tree, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $this->p['content']['rendered'] = '<main>'.$tree[1]['elements'][1]['settings']['editor'].'</main>';
    }

    private function outside(): void
    {
        if (DB::transactionLevel() !== 0) {
            throw new \LogicException('External IO in transaction');
        }
    }

    public function post(int $id): array
    {
        $this->outside();
        $this->reads++;
        $this->postReads++;
        if ($this->postReads === 2 && $this->onSecondPost) {
            ($this->onSecondPost)();
        }

return $this->p;
    }

    public function template(): array
    {
        $this->outside();
        $this->reads++;

        return $this->t;
    }

    public function push(int $id, array $before, string $content, string $title): int
    {
        $this->outside();
        $this->pushes++;
        $tree = json_decode($before['elementor'], true);
        $tree[1]['elements'][1]['settings']['editor'] = '<article>'.$content.'</article>';
        $this->setTree($tree);
        $this->p['title']['raw'] = $title;
        $this->p['slug'] = $before['slug'];
        $this->p['link'] = $before['link'];
        if ($this->moveDate) {
            $this->p['date'] = '2026-12-10T10:00:06';
            $this->p['date_gmt'] = '2026-12-10T02:00:06';
        }
        if ($this->wrongSlug && $this->pushes === 1) {
            $this->p['slug'] = 'wrong';
        }
        if ($this->wrongId && $this->pushes === 1) {
            throw new LongNumberException('LINE_WP_ID_MISMATCH');
        }
        if ($this->failEveryPush || ($this->failFirstPush && $this->pushes === 1)) {
            throw new LongNumberException('SWAP_PUSH_FAILED');
        }

return $id;
    }

    public function dates(int $id,string $date,string $gmt): void
    {
        $this->outside();
        $this->dateWrites++;
        if ($this->failDate) {
            throw new LongNumberException('SWAP_DATE_RESTORE_FAILED');
        }$this->p['date'] = $date;
        $this->p['date_gmt'] = $gmt;
    }
}
