<?php

namespace Tests\Feature;

use App\Models\PpbAccount;
use App\Models\PpbAssignment;
use App\Models\PpbGame;
use App\Services\Ppb\Line\HttpLongNumberWp;
use App\Services\Ppb\Line\LineManuscriptEffects;
use App\Services\Ppb\Line\LineOperations;
use App\Services\Ppb\Line\LongNumberDocument;
use App\Services\Ppb\Line\LongNumberException;
use App\Services\Ppb\Line\LongNumberSwap;
use App\Services\Ppb\Line\LongNumberWp;
use App\Services\Ppb\ScheduleVersion;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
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
        Schema::table('ppb_games',fn(Blueprint $t)=>$t->boolean('has_long_article')->default(true));
        // Only one active long publication is eligible; historical other assignments stay untouched.
        DB::table('ppb_assignments')->where('id', 2)->update(['status' => 'cancelled']);
        DB::table('ppb_line_manuscript_states')->insert(['assignment_id' => 1, 'wp_status' => 'published', 'wp_post_id' => 301, 'wp_site' => 'https://csdatw.com', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('ppb_publications')->insert(['game_id' => 1, 'wp_site' => 'https://csdatw.com', 'wp_post_id' => '301', 'status' => 'published', 'verified_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('ppb_games')->where('id', 1)->update(['wp_locked_at' => now()]);
        DB::table('ppb_schedule_events')->insert(['game_id' => 1, 'event' => 'line.publish_verified', 'detail_json' => json_encode(['assignment_id' => 1, 'post_id' => 301, 'placeholder_number' => true]), 'created_at' => now()]);
        config(['ppb_line.long_number_swap_enabled' => true, 'ppb_line.mode' => 'production', 'ppb_line.provider_id' => '200', 'ppb_line.channel_id' => '201', 'ppb_line.wp_publish_enabled' => true]);
        $this->wp = new FakeLongNumberWp;
        DB::table('ppb_submissions')->where('assignment_id',1)->update(['recommend_pick'=>$this->wp->p['link']]);
        $this->app->instance(LongNumberWp::class, $this->wp);
        $this->originalMeta = $this->wp->p['meta']['_elementor_data'];
        if ($baseline) {
            $this->remember();
        }
    }

    public function test_scheduled_fill_after_recommendation_uses_tomorrow_and_corrects_published_header(): void
    {
        $this->prepare(false);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-23 10:00:00', 'UTC'));
        DB::statement('CREATE TABLE ppb_sport_fixtures (id INT, starts_at DATETIME, league TEXT, away_team TEXT, home_team TEXT)');
        foreach (['fixture_id INT','matchup_mode TEXT','league TEXT','sport TEXT'] as $column) {
            DB::statement('ALTER TABLE ppb_games ADD COLUMN '.$column);
        }
        DB::table('ppb_games')->update(['league'=>'美國職籃', 'matchup_mode'=>'manual', 'away_team'=>'多倫多暴龍',
            'home_team'=>'曼斐斯灰熊', 'recommended_at'=>'2026-12-23 08:00:00', 'matchup_text'=>'美國職籃 多倫多暴龍@曼斐斯灰熊']);
        DB::table('ppb_sport_fixtures')->insert(['id'=>926, 'league'=>'美國職籃', 'away_team'=>'多倫多暴龍',
            'home_team'=>'曼斐斯灰熊', 'starts_at'=>'2026-12-24 01:00:00']);
        $content = str_replace('A@H</div>', '多倫多暴龍@曼斐斯灰熊</div><div>賽事時間：12月23日 16:00</div>', FakeLongNumberWp::CONTENT);
        $tree = json_decode($this->wp->p['meta']['_elementor_data'], true);
        $tree[1]['elements'][1]['settings']['editor'] = '<article>'.$content.'</article>';
        $this->wp->setTree($tree);
        app(LongNumberSwap::class)->remember(PpbGame::find(1), 1, $this->wp->p, $content, $this->wp->p['title']['raw']);
        config(['ppb_schedule.jbot_enabled'=>true, 'ppb_schedule.jbot_token'=>'synthetic-only']);
        Http::fake(fn () => Http::response(['data'=>[['id'=>364, 'away'=>'多倫多暴龍', 'home'=>'曼斐斯灰熊', 'time'=>'2026-12-24 09:00:00']]]));
        \Illuminate\Support\Sleep::fake();
        $this->artisan('ppb:backfill-lottery-numbers')->expectsOutput('掃描 1 場，補號 1 場，略過／未開盤 0 場。')->assertSuccessful();
        Http::assertSent(fn ($r) => $r['date'] === '2026-12-24' && $r['sport'] === 'NBA');
        self::assertSame('364', PpbGame::find(1)->lotteryNumber());
        self::assertNull(PpbGame::find(1)->fixture_id);
        self::assertStringContainsString('運彩編號364｜', $this->wp->p['content']['rendered']);
        self::assertStringContainsString('賽事時間：12月24日 09:00', $this->wp->p['content']['rendered']);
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
            if ($code === 'SWAP_NUMBER_INVALID') {
                self::assertSame('編號格式錯誤：只能填 1–10 位數字，留空或填 0 代表清空（8888）', $e->errors()['lottery_no'][0]);
                self::assertSame(['code' => $code], json_decode(DB::table('ppb_schedule_events')->where('event', 'line.number_swap_blocked')->orderByDesc('id')->value('detail_json'), true));
            } else {
                self::assertStringContainsString($code, $e->errors()['lottery_no'][0]);
            }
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
        return [['12A'], ['12345678901'], ['1.5'], ['-1'], ['<b>123</b>'], ['123 45']];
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

    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function test_verified_normal_and_reconciled_publications_capture_baseline_when_enabled(bool $lost): void
    {
        // Exercise the real publish integration, not a manually adopted preexisting WP post.
        $this->businessDatabase();
        Storage::fake('local');
        $this->sendManuscript(1, true)->assertOk();
        config(['ppb_line.long_number_swap_enabled' => true, 'ppb_line.mode' => 'production', 'ppb_line.provider_id' => '200', 'ppb_line.channel_id' => '201',
            'ppb_line.wp_publish_enabled' => true, 'ppb_line.wp_site' => 'https://csdatw.com', 'ppb_line.wp_user' => 'synthetic', 'ppb_line.wp_app_password' => bin2hex(random_bytes(16))]);
        $wp = new FakeLongNumberWp;
        $this->app->instance(LongNumberWp::class, $wp);
        Http::fake(function ($r) use ($wp, $lost) {
            self::assertSame(0, DB::transactionLevel());
            if ($r->method() === 'POST' && str_ends_with($r->url(), '/clone-from-template')) {
                $wp->p['slug'] = $r['slug'];
                $wp->p['date_gmt'] = now('UTC')->format('Y-m-d\TH:i:s');
                $wp->p['title']['raw'] = $r['post_title'];
                $tree = json_decode($wp->p['meta']['_elementor_data'], true);
                $tree[1]['elements'][1]['settings']['editor'] = '<article>'.$r['replacements']['{{content}}'].'</article>';
                $wp->setTree($tree);

                return $lost ? Http::response([], 504) : Http::response(['post_id' => 301]);
            }
            if ($lost && $r->method() === 'GET' && (int)$r['author'] === 17) {
                return Http::response([$wp->p]);
            }
            if ($r->method() === 'GET' && str_contains($r->url(), '/posts/301')) {
                return Http::response($wp->p);
            }
            self::fail('Unexpected external call');
        });
        app(LineManuscriptEffects::class)->run(1, 'long');
        if ($lost) {
            $a = PpbAssignment::findOrFail(1);
            $ops = app(LineOperations::class);
            $ops->reconcile($a, $ops::publicationVersion($a, DB::table('ppb_line_manuscript_states')->where('assignment_id',$a->id)->first()), 71);
        }
        self::assertSame('published', DB::table('ppb_line_manuscript_states')->where('assignment_id', 1)->value('wp_status'));
        Storage::disk('local')->assertExists('long-number-baselines/301.json');
        Http::assertSentCount(2);
    }

    public static function placeholderCounts(): array
    {
        return [['沒有佔位'], ['運彩編號8888｜ 運彩編號8888｜'], ['運彩編號9999｜ 比賽']];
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
            self::assertSame(str_contains($editor, '9999') ? 'SWAP_NUMBER_MISMATCH' : 'SWAP_PLACEHOLDER_COUNT', $e->reason);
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

    private function staff(): void
    {
        $a = \Mockery::mock(PpbAccount::class)->makePartial();
        $a->forceFill(['id' => 71, 'name' => 'Synthetic staff', 'is_active' => true]);
        $a->shouldReceive('hasPpbPermission')->andReturn(true);
        $roles = \Mockery::mock(BelongsToMany::class);
        $roles->shouldReceive('where')->andReturnSelf();
        $roles->shouldReceive('exists')->andReturn(false);
        $a->shouldReceive('roles')->andReturn($roles);
        $this->actingAs($a, 'ppb');
    }

    private function form(?string $n, array $extra = [])
    {
        $this->staff();

        return $this->post('https://v2.csdatw.xyz/admin/games/1', $extra + ['_method' => 'PUT', 'revision_token' => ScheduleVersion::game(PpbGame::find(1)), 'lottery_no' => $n, 'play_type' => 1, 'play_value' => '2.5', 'market_type' => 1]);
    }

    public function test_l12_owned_full_sequence_and_l20_exactly_three_private_backups(): void
    {
        $this->prepare();
        $original = $this->wp->p;
        $this->change('335');
        $hash = hash('sha256', json_encode($this->wp->p));
        $tables = [DB::table('ppb_games')->get()->toJson(), DB::table('ppb_line_manuscript_states')->get()->toJson(), DB::table('ppb_publications')->get()->toJson(), DB::table('ppb_schedule_events')->get()->toJson()];
        $commits = 0;
        Event::listen(TransactionCommitted::class, function () use (&$commits) {
            $commits++;
        });
        self::assertSame(['status' => 'unchanged'], $this->change('335'));
        self::assertSame(0, $commits);
        self::assertSame(1, $this->wp->pushes);
        self::assertSame($hash, hash('sha256', json_encode($this->wp->p)));
        self::assertSame($tables, [DB::table('ppb_games')->get()->toJson(), DB::table('ppb_line_manuscript_states')->get()->toJson(), DB::table('ppb_publications')->get()->toJson(), DB::table('ppb_schedule_events')->get()->toJson()]);
        $this->change('336');
        self::assertSame('336', PpbGame::find(1)->lotteryNumber());
        $this->change(null);
        self::assertSame($original, $this->wp->p);
        self::assertNull(PpbGame::find(1)->lotteryNumber());
        self::assertSame(3, $this->wp->pushes);
        self::assertSame(0, $this->wp->dateWrites);
        $files = Storage::disk('local')->files('long-number-backups');
        self::assertCount(3, $files);
        foreach ($files as $f) {
            self::assertSame(0600, fileperms(Storage::disk('local')->path($f)) & 0777);
            self::assertStringNotContainsString('password', Storage::disk('local')->get($f));
            self::assertStringNotContainsString('Authorization', Storage::disk('local')->get($f));
        }Http::assertNothingSent();
    }

    public function test_l13_l14_number_changes_preserve_structural_numeric_and_all_article_regions(): void
    {
        $this->prepare(false);
        $tree = json_decode($this->wp->p['meta']['_elementor_data'], true);
        $tree[0]['settings']['numeric'] = 8888;
        $template = json_decode($this->wp->t['meta']['_elementor_data'], true);
        $template[0]['settings']['numeric'] = 8888;
        $this->wp->t['meta']['_elementor_data'] = json_encode($template, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        $body = '<h4>heading</h4><p>paragraph 1</p><p>paragraph 2</p><p>paragraph 3</p><div>recommendation</div>';
        $tree[1]['elements'][1]['settings']['editor'] = str_replace('<div class="ppb-long-end">', $body.'<div class="ppb-long-end">', $tree[1]['elements'][1]['settings']['editor']);
        $this->wp->setTree($tree);
        app(LongNumberSwap::class)->remember(PpbGame::find(1), 1, $this->wp->p, app(LongNumberDocument::class)->content(app(LongNumberDocument::class)->snapshot($this->wp->p), $template), $this->wp->p['title']['raw']);
        $before = $this->wp->p;
        $raw = $before['meta']['_elementor_data'];
        foreach (['335', '336', null] as $n) {
            $this->change($n);
            $post = $this->wp->p;
            $after = json_decode($post['meta']['_elementor_data'], true);
            self::assertSame(8888, $after[0]['settings']['numeric']);
            $maskedBefore = $tree;
            $maskedAfter = $after;
            $maskedBefore[1]['elements'][1]['settings']['editor'] = 'MASK';
            $maskedAfter[1]['elements'][1]['settings']['editor'] = 'MASK';
            self::assertSame($maskedBefore, $maskedAfter);
            $oldEditor = $tree[1]['elements'][1]['settings']['editor'];
            $nextEditor = str_replace('運彩編號8888｜', '運彩編號'.($n ?? '8888').'｜', $oldEditor);
            self::assertSame($nextEditor, $after[1]['elements'][1]['settings']['editor']);
            foreach (['heading', 'paragraph 1', 'paragraph 2', 'paragraph 3', 'recommendation', '署名'] as $part) {
                self::assertSame(1, substr_count($post['content']['rendered'], $part));
            }foreach (['id', 'slug', 'link'] as $k) {
                self::assertSame($before[$k], $post[$k]);
            }
        }
        self::assertSame($raw, $this->wp->p['meta']['_elementor_data']);
    }

    public function test_l15_wrong_rendered_number_compensates_without_changing_elementor_or_local_number(): void
    {
        $this->prepare();
        $before = $this->wp->p;
        $this->wp->wrongRendered = true;
        $this->rejected('335', 'SWAP_RENDERED_MISMATCH');
        self::assertSame($before, $this->wp->p);
        self::assertNull(PpbGame::find(1)->lotteryNumber());
        self::assertSame(2, $this->wp->pushes);
    }

    public function test_l17_another_game_may_keep_the_same_lottery_number_under_existing_rules(): void
    {
        $this->prepare();
        DB::table('ppb_games')->insert(['id' => 2, 'status' => 'scheduled', 'month_key' => '2026-12', 'game_type' => 1, 'notes' => '{"lottery_no":"335"}']);
        $this->change('335');
        self::assertSame('335', PpbGame::find(1)->lotteryNumber());
        self::assertSame('335', PpbGame::find(2)->lotteryNumber());
        self::assertSame(1, $this->wp->pushes);
    }

    public function test_l18_short_bonus_analysts_states_and_expert_publications_are_untouched(): void
    {
        $this->prepare();
        foreach ([[4, 'pick', 1], [5, 'pick', 2], [6, 'pick', 4], [7, 'pick', 5], [8, 'bonus', 1]] as [$id,$kind,$slot]) {
            DB::table('ppb_assignments')->insert(['id' => $id, 'game_id' => 1, 'current_analyst_id' => 7, 'original_analyst_id' => 7, 'kind' => $kind, 'slot_no' => $slot, 'status' => 'active']);
            DB::table('ppb_line_manuscript_states')->insert(['assignment_id' => $id, 'wp_status' => 'pending']);
            DB::table('ppb_expert_publications')->insert(['id' => $id, 'assignment_id' => $id, 'wp_expert_id' => 1000 + $id, 'status' => 'published', 'wp_site' => 'https://csdatw.com', 'payload_sha256' => str_repeat('a', 64)]);
        }
        $snapshot = [DB::table('ppb_assignments')->orderBy('id')->get()->toJson(), DB::table('ppb_line_manuscript_states')->where('assignment_id', '!=', 1)->orderBy('assignment_id')->get()->toJson(), DB::table('ppb_expert_publications')->get()->toJson()];
        $this->change('335');
        self::assertSame($snapshot, [DB::table('ppb_assignments')->orderBy('id')->get()->toJson(), DB::table('ppb_line_manuscript_states')->where('assignment_id', '!=', 1)->orderBy('assignment_id')->get()->toJson(), DB::table('ppb_expert_publications')->get()->toJson()]);
        Http::assertNothingSent();
    }

    public function test_l19_compensation_restores_raw_notes_states_and_original_publication_without_retry(): void
    {
        $this->prepare();
        $game = DB::table('ppb_games')->where('id', 1)->first();
        $state = DB::table('ppb_line_manuscript_states')->get()->toJson();
        $pub = DB::table('ppb_publications')->where('wp_post_id', '301')->get()->toJson();
        $this->wp->failFirstPush = true;
        try {
            app(LongNumberSwap::class)->change(PpbGame::find(1), '335', ['play_type' => 3, 'play_value' => '17', 'market_type' => 2], [], ScheduleVersion::game(PpbGame::find(1)));
            self::fail('Expected failure');
        } catch (ValidationException $e) {
            self::assertStringContainsString('SWAP_PUSH_FAILED', $e->errors()['lottery_no'][0]);
        }
        self::assertEquals($game, DB::table('ppb_games')->where('id', 1)->first());
        self::assertSame($state, DB::table('ppb_line_manuscript_states')->get()->toJson());
        self::assertSame($pub, DB::table('ppb_publications')->where('wp_post_id', '301')->get()->toJson());
        self::assertSame(['failed'], DB::table('ppb_publications')->where('wp_post_id', 'like', 'line-%')->pluck('status')->all());
        self::assertSame(2, $this->wp->pushes);
    }

    public function test_l19_uncertain_receipt_is_failed_and_manual_reconcile_allows_a_later_retry(): void
    {
        $this->prepare();
        $this->wp->failEveryPush = true;
        $this->rejected('335', 'SWAP_RESTORE_UNCERTAIN');
        self::assertSame(['failed'], DB::table('ppb_publications')->where('wp_post_id', 'like', 'line-%')->pluck('status')->all());
        self::assertFalse(PpbGame::find(1)->hasUnresolvedWp());
        $this->wp->failEveryPush = false;
        config(['ppb_line.wp_site' => 'https://csdatw.com', 'ppb_line.wp_user' => 'synthetic', 'ppb_line.wp_app_password' => bin2hex(random_bytes(16))]);
        Http::fake(['*' => Http::response($this->wp->p)]);
        $a = PpbAssignment::find(1);
        $ops = app(LineOperations::class);
        $ops->reconcile($a, $ops::publicationVersion($a, DB::table('ppb_line_manuscript_states')->where('assignment_id',$a->id)->first()), 71);
        self::assertSame('published', DB::table('ppb_line_manuscript_states')->where('assignment_id', 1)->value('wp_status'));
        $this->change('335');
        self::assertTrue(app(LongNumberSwap::class)->canClear(PpbGame::find(1)));
        self::assertSame('335', PpbGame::find(1)->lotteryNumber());
    }

    public function test_l11_template_shape_and_expanded_widget_placeholder_are_checked(): void
    {
        $this->prepare(false);
        $doc = app(LongNumberDocument::class);
        $tree = $doc->template($this->wp->t);
        $post = $doc->snapshot($this->wp->p);
        $doc->content($post, $tree);
        self::assertSame(1, substr_count($doc->editor($post), '8888'));
        $originalTemplate = $this->wp->t;
        $this->remember();
        foreach (['id', 'widget', 'marker', 'duplicate_number'] as $case) {
            $t = $originalTemplate;
            $raw = json_decode($t['meta']['_elementor_data'], true);
            $expected = match ($case) {
                'id' => 'SWAP_TEMPLATE_ID','widget' => 'SWAP_WIDGET_STRUCTURE','marker' => 'SWAP_TEMPLATE_MARKER','duplicate_number' => 'SWAP_TEMPLATE_NUMBER'
            };
            if ($case === 'id') {
                $t['id'] = 99;
            }if ($case === 'widget') {
                $raw[1]['elements'][1]['id'] = 'wrong';
            }if ($case === 'marker') {
                $raw[1]['elements'][1]['settings']['editor'] = 'no content marker';
            }if ($case === 'duplicate_number') {
                $raw[1]['elements'][1]['settings']['editor'] = '運彩編號8888｜ 運彩編號8888｜{{content}}';
            }$t['meta']['_elementor_data'] = json_encode($raw);
            try {
                $doc->template($t);
                self::fail('Bad template accepted');
            } catch (LongNumberException $e) {
                self::assertSame($expected, $e->reason);
            }
            $this->wp->t = $t;
            $this->rejected('335', $expected);
            self::assertSame(0, $this->wp->pushes);
        }
        $this->wp->t = $originalTemplate;
    }

    public function test_l03_admin_form_without_baseline_uses_current_verified_document(): void
    {
        $this->prepare(false);$this->form('335')->assertRedirect();
        self::assertSame(1,$this->wp->pushes);self::assertSame('335',PpbGame::find(1)->lotteryNumber());
        Storage::disk('local')->assertMissing('long-number-baselines/301.json');Http::assertNothingSent();
    }

    public function test_l12_admin_form_post_uses_guarded_swap_owned_change_noop_and_clear(): void
    {
        $this->prepare();
        $this->form('335', ['starts_at' => '2030-01-01', 'notes' => 'erase'])->assertRedirect();
        self::assertSame('A @ H', PpbGame::find(1)->matchup_text);
        $this->form('336')->assertRedirect();
        $events = DB::table('ppb_schedule_events')->count();
        $this->form('336')->assertRedirect();
        self::assertSame($events, DB::table('ppb_schedule_events')->count());
        $this->form(null)->assertRedirect();
        self::assertNull(PpbGame::find(1)->lotteryNumber());
        self::assertSame(3, $this->wp->pushes);
        Http::assertNothingSent();
    }

    public function test_l19_remember_reads_lottery_number_under_lock_and_rejects_racing_number(): void
    {
        $this->prepare(false);
        $game = PpbGame::find(1);
        $this->wp->onTemplate = function () {
            DB::table('ppb_games')->where('id', 1)->update(['notes' => '{"lottery_no":"9999"}']);
        };
        app(LongNumberSwap::class)->remember($game, 1, $this->wp->p, FakeLongNumberWp::CONTENT, $this->wp->p['title']['raw']);
        Storage::disk('local')->assertMissing('long-number-baselines/301.json');
        self::assertSame('9999', PpbGame::find(1)->lotteryNumber());
        self::assertSame(['code' => 'SWAP_NUMBER_MISMATCH'], json_decode(DB::table('ppb_schedule_events')->where('event', 'line.number_baseline_blocked')->value('detail_json'), true));
    }

    public static function legacyNumbers(): array
    {
        return [['0', '8888'], ['', '8888'], ['  ', '8888'], [' 0 ', '8888'], ['0123', '0123'], ['8888', '8888'], ['188889', '188889'], ['1234567890', '1234567890'], [' 0123 ', '0123']];
    }

    #[DataProvider('legacyNumbers')]
    public function test_l09_legacy_numbers_normalize_and_replace_without_touching_other_digits(string $input, string $expected): void
    {
        $this->prepare();
        $this->change('335');
        $before = $this->wp->p;
        $this->change($input);
        $post = $this->wp->p;
        self::assertSame(str_replace('運彩編號335｜', '運彩編號'.$expected.'｜', $before['content']['rendered']), $post['content']['rendered']);
        self::assertSame($expected === '8888' ? null : $expected, PpbGame::find(1)->lotteryNumber());
        self::assertSame(2, $this->wp->pushes);
        Http::assertNothingSent();
    }

    public function test_l09_old_nonnumeric_number_fails_closed_before_any_remote_read_or_write(): void
    {
        $this->prepare();
        DB::table('ppb_games')->where('id', 1)->update(['notes' => '{"lottery_no":"12A"}']);
        $reads = $this->wp->reads;
        $this->rejected('335', 'SWAP_NUMBER_INVALID');
        self::assertSame($reads, $this->wp->reads);
        self::assertSame(0, $this->wp->pushes);
        self::assertSame('12A', PpbGame::find(1)->lotteryNumber());
    }

    public function test_l09_number_scalar_contract_matches_legacy_for_both_arguments(): void
    {
        $doc = app(LongNumberDocument::class);
        self::assertSame('123', $doc->number(123));
        self::assertSame('12', $doc->number(12.0));
        self::assertSame('8888', $doc->number(0));
        foreach ([null, true, [], new \stdClass, 1.5, -1, '12345678901'] as $value) {
            try {
                $doc->number($value);
                self::fail('Bad scalar accepted');
            } catch (LongNumberException $e) {
                self::assertSame('SWAP_NUMBER_INVALID', $e->reason);
            }
        }
    }

    public function test_l07_legacy_header_regex_preserves_whitespace_pipes_body_numbers_and_json_escapes(): void
    {
        $this->prepare(false);
        $doc = app(LongNumberDocument::class);
        $tree = json_decode($this->wp->p['meta']['_elementor_data'], true);
        $editor = '<article>😀<div>運彩編號  8888 | A@H</div><p>球員 8888 與 188889，😀</p></article>';
        $tree[1]['elements'][1]['settings']['editor'] = $editor;
        $this->wp->setTree($tree);
        foreach ([JSON_UNESCAPED_UNICODE, 0] as $options) {
            $p = $this->wp->p;
            $p['meta']['_elementor_data'] = json_encode($tree, $options);
            $p['title']['raw'] = '運彩編號 8888 | A < B';
            $before = $doc->snapshot($p);
            $next = $doc->replace($before, ' 0 ', '0123');
            self::assertSame(str_replace('運彩編號  8888 |', '運彩編號  0123 |', $editor), $doc->editor($next));
            self::assertSame('運彩編號 0123 | A < B', $next['title']);
            self::assertSame(1, substr_count($doc->editor($next), '球員 8888 與 188889'));
            self::assertSame($next, $doc->replace($next, '8888', '0123'));
            $doc->verifyNumber($next, '0123');
        }
    }

    public function test_l07_header_digits_at_500_bytes_are_allowed_and_501_are_blocked(): void
    {
        $this->prepare(false);
        $doc = app(LongNumberDocument::class);
        $tree = json_decode($this->wp->p['meta']['_elementor_data'], true);
        foreach ([500, 501] as $offset) {
            $tree[1]['elements'][1]['settings']['editor'] = str_repeat('x', $offset - strlen('運彩編號')).'運彩編號8888｜';
            $this->wp->setTree($tree);
            $post = $doc->snapshot($this->wp->p);
            try {
                $next = $doc->replace($post, '8888', '335');
                self::assertSame(500, $offset);
                self::assertStringContainsString('運彩編號335｜', $doc->editor($next));
            } catch (LongNumberException $e) {
                self::assertSame(501, $offset);
                self::assertSame('SWAP_HEADER_POSITION', $e->reason);
            }
        }
    }

    public function test_l02_remote_already_target_is_noop_with_zero_remote_writes_and_no_backup(): void
    {
        $this->prepare();
        $doc = app(LongNumberDocument::class);
        $before = $doc->snapshot($this->wp->p);
        $next = $doc->replace($before, '8888', '335');
        $this->wp->p['meta']['_elementor_data'] = $next['elementor'];
        $this->wp->p['content']['rendered'] = $next['rendered'];
        $this->wp->p['title']['raw'] = $next['title'];
        self::assertSame(['status' => 'unchanged'], $this->change('335'));
        self::assertSame(0, $this->wp->pushes);
        self::assertCount(0, Storage::disk('local')->files('long-number-backups'));
        self::assertSame('335', PpbGame::find(1)->lotteryNumber());
    }

    public function test_l15_rendered_must_have_exactly_one_header_not_just_contain_the_new_number(): void
    {
        $this->prepare(false);
        $doc = app(LongNumberDocument::class);
        $post = $doc->snapshot($this->wp->p);
        foreach (['運彩編號335｜ 運彩編號335｜', '運彩編號336｜', '運彩編號335｜ 運彩編號8888｜'] as $rendered) {
            $post['rendered'] = $rendered;
            try {
                $doc->verifyNumber($post, '335');
                self::fail('Bad rendered headers accepted');
            } catch (LongNumberException $e) {
                self::assertSame('SWAP_RENDERED_MISMATCH', $e->reason);
            }
        }
    }

    public static function combinedChanges(): array
    {
        return [['long_id', 8], ['manual_matchup', 'Different@Match'], ['fixture_id', 99]];
    }

    #[DataProvider('combinedChanges')]
    public function test_l09_published_number_and_author_or_matchup_change_are_rejected_together(string $field, mixed $value): void
    {
        $this->prepare();
        $before = [DB::table('ppb_games')->get()->toJson(), DB::table('ppb_assignments')->get()->toJson()];
        $this->form('335', [$field => $value])->assertSessionHasErrors(['lottery_no' => '長文已發布：請分開處理賽事／作者變更與編號同步']);
        self::assertSame(0, $this->wp->pushes);
        self::assertSame($before, [DB::table('ppb_games')->get()->toJson(), DB::table('ppb_assignments')->get()->toJson()]);
        Http::assertNothingSent();
    }

    public function test_l09_http_format_error_uses_owner_confirmed_chinese_message(): void
    {
        $this->prepare();
        $this->form('12345678901')->assertSessionHasErrors(['lottery_no' => '長文編號同步：編號格式錯誤：只能填 1–10 位數字，留空或填 0 代表清空（8888） [SWAP_NUMBER_INVALID]']);
        self::assertSame(0, $this->wp->pushes);
        Http::assertNothingSent();
    }

    public function test_l09_old_zero_alias_is_normalized_before_placeholder_authorization(): void
    {
        $this->prepare(false);
        DB::table('ppb_games')->where('id', 1)->update(['notes' => '{"lottery_no":"0"}']);
        $this->remember();
        $this->change('0123');
        self::assertSame('0123', PpbGame::find(1)->lotteryNumber());
        self::assertSame(1, $this->wp->pushes);
    }

    private function publishedMatchupFixture(string $mode = 'fixture'): void
    {
        $this->prepare(false);
        Schema::table('ppb_games', function (Blueprint $t) {
            $t->string('league')->nullable();
            $t->string('matchup_mode')->nullable();
            $t->unsignedBigInteger('fixture_id')->nullable();
        });
        DB::statement('CREATE TABLE ppb_sport_fixtures (id INTEGER PRIMARY KEY,league TEXT,matchup_text TEXT)');
        DB::table('ppb_sport_fixtures')->insert([['id' => 1, 'league' => 'League', 'matchup_text' => 'A @ H'], ['id' => 2, 'league' => 'Other', 'matchup_text' => 'B @ C'], ['id' => 3, 'league' => 'League', 'matchup_text' => 'A @ H']]);
        DB::table('ppb_games')->where('id', 1)->update(['league' => 'League', 'matchup_mode' => $mode, 'fixture_id' => $mode === 'fixture' ? 1 : null, 'matchup_text' => 'League A @ H', 'play_value' => '2.5']);
        $this->remember();
    }

    public static function unchangedMatchupModes(): array
    {
        return [['fixture'], ['manual']];
    }

    #[DataProvider('unchangedMatchupModes')]
    public function test_published_long_number_sync_accepts_unchanged_composed_matchup_and_long_analyst(string $mode): void
    {
        $this->publishedMatchupFixture($mode);
        $game = DB::table('ppb_games')->where('id', 1)->first();
        $assignments = DB::table('ppb_assignments')->get()->toJson();
        $post = $this->wp->p;
        $this->form('335', ['long_id' => 7, 'matchup_mode' => $mode, 'fixture_id' => $mode === 'fixture' ? 1 : null, 'manual_league' => 'League', 'manual_matchup' => 'A @ H'])->assertRedirect()->assertSessionHasNoErrors();
        $after = DB::table('ppb_games')->where('id', 1)->first();
        foreach ((array) $game as $key => $value) {
            if (! in_array($key, ['notes', 'updated_at'], true)) {
                self::assertSame($value, $after->$key);
            }
        }
        self::assertSame($assignments, DB::table('ppb_assignments')->get()->toJson());
        self::assertSame('335', PpbGame::find(1)->lotteryNumber());
        self::assertSame(1, $this->wp->pushes);
        $expected=json_decode(str_replace('8888','335',json_encode($post)),true);$expected['title']=$post['title'];
        self::assertSame(json_encode($expected),json_encode($this->wp->p));
        Http::assertNothingSent();
    }

    public static function changedComposedMatchups(): array
    {
        return [['manual_league', 'Other'], ['manual_matchup', 'B @ C'], ['fixture_id', 2]];
    }

    #[DataProvider('changedComposedMatchups')]
    public function test_published_long_number_sync_rejects_each_changed_matchup_component_without_remote_writes(string $field, mixed $value): void
    {
        $this->publishedMatchupFixture();
        $before = [DB::table('ppb_games')->get()->toJson(), DB::table('ppb_assignments')->get()->toJson()];
        $this->form('335', [$field => $value, 'long_id' => 7])->assertSessionHasErrors(['lottery_no' => '長文已發布：請分開處理賽事／作者變更與編號同步']);
        self::assertSame(0, $this->wp->pushes);
        self::assertSame($before, [DB::table('ppb_games')->get()->toJson(), DB::table('ppb_assignments')->get()->toJson()]);
        Http::assertNothingSent();
    }

    public function test_published_long_number_sync_compares_composed_text_not_fixture_id_identity(): void
    {
        $this->publishedMatchupFixture();
        $this->form('335', ['fixture_id' => 3, 'long_id' => 7])->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame(1, PpbGame::find(1)->fixture_id);
        self::assertSame(1, $this->wp->pushes);
        Http::assertNothingSent();
    }

    public function test_published_long_number_sync_ignores_unrelated_raw_matchup_attributes(): void
    {
        $this->publishedMatchupFixture();
        $this->form('335', ['long_id' => 7, 'sport' => 'ignored', 'matchup_mode' => 'manual', 'away_team' => 'ignored', 'home_team' => 'ignored', 'matchup_text' => 'ignored', 'league' => 'ignored'])->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame('League A @ H', PpbGame::find(1)->matchup_text);
        self::assertSame('League', PpbGame::find(1)->league);
        self::assertSame('fixture', PpbGame::find(1)->matchup_mode);
        self::assertSame(1, $this->wp->pushes);
        Http::assertNothingSent();
    }

    private function expertAfterSwap(): void
    {
        Schema::table('ppb_sport_fixtures',function(Blueprint $t){$t->dateTime('starts_at')->nullable();$t->string('away_team')->nullable();$t->string('home_team')->nullable();});
        config(['ppb_line.wp_expert_rest_base'=>'expert',
            'ppb_line.wp_site'=>'https://csdatw.com','ppb_line.wp_user'=>'synthetic','ppb_line.wp_app_password'=>'synthetic']);
        DB::table('ppb_game_expert_publications')->insert(['game_id'=>1,'wp_site'=>'https://csdatw.com','wp_expert_id'=>321,'status'=>'published']);
        Http::fake(function($r){
            self::assertSame(0,DB::transactionLevel(),'Expert requests must follow committed number sync');
            self::assertSame('335',PpbGame::find(1)->lotteryNumber());
            self::assertSame('published',DB::table('ppb_line_manuscript_states')->where('assignment_id',1)->value('wp_status'));
            return Http::response([],200);
        });
    }

    public function test_adm_1446_then_1482_successful_swap_updates_existing_expert_with_fresh_number(): void
    {
        $this->publishedMatchupFixture();$this->expertAfterSwap();
        $this->form('335')->assertRedirect()->assertSessionHasNoErrors()
            ->assertSessionHas('status','賽事編號已更新並核對，原文章與發布日期保留。');
        self::assertSame(1,$this->wp->pushes);
        Http::assertSent(fn($r)=>$r->method()==='PUT'&&str_ends_with($r->url(),'/wp/v2/expert/321')&&$r['title']==='20261231_335');
        Http::assertSent(fn($r)=>$r->method()==='POST'&&str_ends_with($r->url(),'/acf/v3/expert/321')&&$r['fields']['賽事編號']==='335');
        Http::assertSentCount(2);self::assertSame(321,DB::table('ppb_game_expert_publications')->sole()->wp_expert_id);
    }

    public function test_successful_swap_without_existing_expert_does_not_create_one(): void
    {
        $this->publishedMatchupFixture();$this->expertAfterSwap();DB::table('ppb_game_expert_publications')->delete();
        $this->form('335')->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame(1,$this->wp->pushes);self::assertSame('335',PpbGame::find(1)->lotteryNumber());
        self::assertSame(0,DB::table('ppb_game_expert_publications')->count());Http::assertNothingSent();
    }

    public static function expertSwapBlocks(): array
    {
        return [['format'],['layout'],['uncertain']];
    }
    #[DataProvider('expertSwapBlocks')]
    public function test_blocked_swap_never_republishes_existing_expert(string $case): void
    {
        $this->publishedMatchupFixture();$this->expertAfterSwap();
        if($case==='layout')$this->wp->p['content']['raw']='manual raw content';
        if($case==='uncertain')DB::table('ppb_line_manuscript_states')->where('assignment_id',1)->update(['wp_status'=>'uncertain']);
        $this->form($case==='format'?'12A':'335')->assertSessionHasErrors('lottery_no');
        self::assertSame(0,$this->wp->pushes);Http::assertNothingSent();
        self::assertSame('published',DB::table('ppb_game_expert_publications')->sole()->status);
    }

    public function test_unchanged_number_and_game_branch_still_skips_existing_expert(): void
    {
        $this->publishedMatchupFixture();$this->form('335')->assertSessionHasNoErrors();
        $this->expertAfterSwap();
        $this->form('335')->assertRedirect()->assertSessionHasNoErrors()
            ->assertSessionHas('status','編號與賽事資料未變更，未重新發布。');
        self::assertSame(1,$this->wp->pushes);Http::assertNothingSent();
    }

    public function test_swap_success_with_invalid_expert_base_has_zero_expert_http(): void
    {
        $this->publishedMatchupFixture();$this->expertAfterSwap();config(['ppb_line.wp_expert_rest_base'=>'posts']);
        $this->form('335')->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame(1,$this->wp->pushes);Http::assertNothingSent();
        self::assertSame('published',DB::table('ppb_game_expert_publications')->sole()->status);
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

    public bool $wrongRendered = false;

    public $onTemplate = null;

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

        if ($this->onTemplate) {
            ($this->onTemplate)();
        }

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
        if ($this->wrongRendered && $this->pushes === 1) {
            $this->p['content']['rendered'] = str_replace('335', '999', $this->p['content']['rendered']);
        }
        if ($this->wrongId && $this->pushes === 1) {
            throw new LongNumberException('LINE_WP_ID_MISMATCH');
        }
        if ($this->failEveryPush || ($this->failFirstPush && $this->pushes === 1)) {
            throw new LongNumberException('SWAP_PUSH_FAILED');
        }

        return $id;
    }

    public function rawContent(int $id, string $html): void
    {
        $this->outside();
        $this->p['content']['raw'] = $html;
    }

    public function dates(int $id, string $date, string $gmt): void
    {
        $this->outside();
        $this->dateWrites++;
        if ($this->failDate) {
            throw new LongNumberException('SWAP_DATE_RESTORE_FAILED');
        }$this->p['date'] = $date;
        $this->p['date_gmt'] = $gmt;
    }
}
