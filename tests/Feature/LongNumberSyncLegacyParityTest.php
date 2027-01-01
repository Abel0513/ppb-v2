<?php

namespace Tests\Feature;

use App\Models\PpbAccount;
use App\Models\PpbGame;
use App\Services\Ppb\PublicPages\AnalystRotation;
use App\Services\Ppb\ScheduleVersion;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

class LongNumberSyncLegacyParityTest extends TestCase
{
    use LineBusinessFixture;

    private array $post;

    private array $template;

    private int $pushes = 0;

    private int $postReads = 0;

    private string $failure = '';

    private function prepare(bool $legacy = false, bool $published = true, ?string $old = '335'): void
    {
        $this->businessDatabase();
        Storage::fake('local');
        DB::table('ppb_analysts')->update(['name' => '', 'display_name' => '']);
        foreach (['has_long_article' => 'INTEGER DEFAULT 1', 'matchup_mode' => 'TEXT', 'fixture_id' => 'INT', 'sport' => 'TEXT', 'league' => 'TEXT', 'reviewer_analyst_id' => 'INT'] as $c => $type) {
            DB::statement('ALTER TABLE ppb_games ADD COLUMN '.$c.' '.$type);
        }
        // Old edit modal requires analyst_name1-5, analyst_nameb and reviewer (edit 95-343).
        foreach ([11, 12, 13, 14] as $id) { DB::table('ppb_analysts')->insert(['id' => $id, 'name' => 'Fixture analyst '.$id, 'status' => 'active', 'user_type' => 0]); }
        DB::table('ppb_analysts')->insert(['id' => 21, 'name' => 'Fixture reviewer', 'status' => 'active', 'user_type' => 1]);
        DB::statement('CREATE TABLE ppb_sport_fixtures (id INT, starts_at DATETIME, league TEXT, away_team TEXT, home_team TEXT)');
        DB::statement('CREATE TABLE ppb_legacy_analyst_links (legacy_analyst_id INT,analyst_id INT)');
        DB::table('ppb_legacy_analyst_links')->insert(['legacy_analyst_id' => 107, 'analyst_id' => 7]);
        DB::statement('CREATE TABLE ppb_evaluation_ratings (id INTEGER PRIMARY KEY,source_type TEXT,source_id INT,result_state INT)');
        DB::table('ppb_assignments')->where('id', 2)->delete();
        DB::table('ppb_submissions')->where('id', 2)->delete();
        DB::table('ppb_games')->where('id', 1)->update(['notes' => json_encode(['lottery_no' => $old]), 'matchup_mode' => 'manual', 'month_key' => '2026-12', 'has_long_article' => 1, 'play_type' => 1, 'play_value' => '2.5', 'recommended_at' => '2026-12-31 08:00:00']);
        if ($legacy) {
            DB::table('ppb_assignments')->where('kind', 'long')->delete();
            DB::table('ppb_submissions')->where('id', 1)->update(['assignment_id' => null, 'status' => 'legacy_imported', 'legacy_source_pick_id' => 101]);
            DB::table('ppb_legacy_pick_contents')->insert(['source_pick_id' => 101, 'game_id' => 1, 'legacy_analyst_id' => 107, 'kind' => 'long', 'recommend_pick' => 'https://csdatw.com/synthetic-long/', 'short_analysis' => 'retained']);
        } else {
            if ($published) {
                DB::table('ppb_submissions')->where('id', 1)->update(['recommend_pick' => 'https://csdatw.com/synthetic-long/']);
            }DB::table('ppb_line_manuscript_states')->insert(['assignment_id' => 1, 'wp_status' => $published ? 'published' : 'pending', 'wp_post_id' => $published ? 301 : null, 'wp_site' => 'https://csdatw.com']);
            if ($published) {
                DB::table('ppb_games')->where('id', 1)->update(['wp_locked_at' => now()]);
                DB::table('ppb_publications')->insert(['game_id' => 1, 'wp_site' => 'https://csdatw.com', 'wp_post_id' => '301', 'status' => 'published', 'verified_at' => now()]);
            }
        }
        config(['ppb_line.mode' => 'production', 'ppb_line.enabled' => false, 'ppb_line.wp_publish_enabled' => false, 'ppb_line.long_number_swap_enabled' => false, 'ppb_line.wp_site' => 'https://csdatw.com', 'ppb_line.wp_user' => 'synthetic', 'ppb_line.wp_app_password' => 'synthetic']);
        $u = \Mockery::mock(PpbAccount::class)->makePartial();
        $u->forceFill(['id' => 71, 'name' => 'Operator', 'is_active' => true]);
        $u->shouldReceive('hasPpbPermission')->andReturn(true);
        $roles = \Mockery::mock(BelongsToMany::class);
        $roles->shouldReceive('where')->andReturnSelf();
        $roles->shouldReceive('exists')->andReturn(true);
        $u->shouldReceive('roles')->andReturn($roles);
        $this->actingAs($u, 'ppb');
        $tree = [['id' => 'a', 'elType' => 'section', 'settings' => [], 'elements' => []], ['id' => 'b', 'elType' => 'section', 'settings' => [], 'elements' => [['id' => 'c', 'elType' => 'widget', 'settings' => []], ['id' => '2fbce247', 'elType' => 'widget', 'widgetType' => 'text-editor', 'settings' => ['editor' => '<div>{{content}}</div>']]]]];
        $this->template = ['id' => 20855, 'meta' => ['_elementor_data' => json_encode($tree)]];
        $editor = '<div><p>運彩編號'.($old === null ? '8888' : $old).'｜ A@B</p><p>Body &lt; safe</p></div>';
        $tree[1]['elements'][1]['settings']['editor'] = $editor;
        $this->post = ['id' => 301, 'author' => 17, 'status' => 'publish', 'slug' => 'synthetic-long', 'link' => 'https://csdatw.com/synthetic-long/', 'date' => '2026-12-01T11:00:00', 'date_gmt' => '2026-12-01T03:00:00', 'title' => ['raw' => '運彩編號335｜ unchanged title'], 'content' => ['raw' => '', 'rendered' => $editor], 'meta' => ['_elementor_data' => json_encode($tree)], 'categories' => [117], 'tags' => [9]];
        Http::fake(function ($r) {
            self::assertSame(0, DB::transactionLevel(), 'No remote requests inside SQL transaction');
            if ($r->method() === 'GET' && str_contains($r->url(), '/posts?')) {
                if ($this->failure === 'zero') {
                    return Http::response([]);
                }if ($this->failure === 'multiple') {
                    return Http::response([$this->post, $this->post]);
                }$p = $this->post;
                if ($this->failure === 'link') {
                    $p['link'] = 'https://csdatw.com/wrong/';
                }

return Http::response([$p]);
            }
            if ($r->method() === 'GET' && str_contains($r->url(), 'elementor_library')) {
                return Http::response($this->template);
            }
            if ($r->method() === 'GET' && str_contains($r->url(), '/posts/301')) {
                $this->postReads++;
                if ($this->postReads === 1 && $this->failure === 'autosave') {
                    DB::table('ppb_games')->where('id', 1)->update(['play_value'=>'8.5']);
                    DB::table('ppb_submissions')->where('id', 3)->update(['analysis_text'=>'等待 WP 期間的新稿', 'updated_at'=>now()]);
                }
                if ($this->postReads === 2 && $this->failure === 'prewrite') {
                    $this->post['title']['raw'] = 'concurrent edit';
                }
                if ($this->postReads === 2 && $this->failure === 'author_changed') {
                    DB::table('ppb_analysts')->where('id', 7)->update(['author_id' => 18]);
                }

                return Http::response($this->post);
            }
            if ($r->method() === 'POST' && str_ends_with($r->url(), '/posts/301')) {
                if (array_key_exists('content', $r->data())) {
                    self::assertSame(['content'], array_keys($r->data()));
                    if ($this->failure === 'raw_failed') return Http::response([], 500);
                    if ($this->failure === 'raw_ignored') return Http::response($this->post);
                    $this->post['content']['raw'] = $r['content'];
                    if ($this->failure === 'raw_timeout') {
                        $this->failure = '';
                        throw new ConnectionException('simulated timeout after write');
                    }
                    return Http::response($this->post);
                }
                if ($this->failure === 'date_failed') {
                    return Http::response([], 500);
                }
                $this->post['date'] = $r['date'];
                $this->post['date_gmt'] = $r['date_gmt'];

                return Http::response($this->post);
            }
            if ($r->method() === 'POST' && str_ends_with($r->url(), 'clone-from-template')) {
                $this->pushes++;
                if ($this->failure === 'push') {
                    return Http::response([], 500);
                }if ($this->failure === 'timeout') {
                    throw new ConnectionException('synthetic timeout');
                }
                self::assertSame(301, $r['target_post_id']);
                self::assertSame($this->post['title']['raw'], $r['post_title']);
                self::assertSame([117], $r['categories']);
                self::assertSame([9], $r['tags']);
                $content = '<div>'.$r['replacements']['{{content}}'].'</div>';
                $tree = json_decode($this->post['meta']['_elementor_data'], true);
                $tree[1]['elements'][1]['settings']['editor'] = $content;
                $this->post['meta']['_elementor_data'] = json_encode($tree);
                $this->post['content']['rendered'] = $content;
                if ($this->failure === 'clone_mirrors') $this->post['content']['raw'] = $content;
                if ($this->failure === 'concurrent_raw') $this->post['content']['raw'] .= '<p>人工修改</p>';
                if (in_array($this->failure, ['date_changed', 'date_failed'])) {
                    $this->post['date'] = '2026-12-01T11:00:06';
                    $this->post['date_gmt'] = '2026-12-01T03:00:06';
                }
                if ($this->failure === 'claim_changed') {
                    DB::table('ppb_line_manuscript_states')->where('assignment_id', 1)->update(['wp_request_id' => 'different-worker']);
                }

                return Http::response(['post_id' => 301]);
            }
            if ($r->method() === 'PUT' && str_contains($r->url(), '/expert/')) {
                return Http::response(['id' => 501]);
            }
            if ($r->method() === 'POST' && str_contains($r->url(), '/acf/v3/expert/')) {
                return Http::response([]);
            }
            self::fail('Unexpected remote endpoint');
        });
    }

    private function save(?string $n = '336', array $extra = [])
    {
        return $this->putJson('https://v2.csdatw.xyz/admin/games/1', $extra + ['revision_token' => ScheduleVersion::game(PpbGame::findOrFail(1)), 'lottery_no' => $n, 'play_type' => 1, 'play_value' => '2.5', 'market_type' => 1]);
    }

    public function test_field_baseline_rebases_before_number_sync_without_remote_http_in_transaction(): void
    {
        $this->prepare();
        $game = PpbGame::findOrFail(1);
        $version = ScheduleVersion::game($game);
        $baseline = app(\App\Services\Ppb\GameEditRevision::class)->token($game, $version);
        $this->failure = 'autosave';
        $this->travel(2)->seconds();
        DB::table('ppb_submissions')->where('id', 3)->update(['updated_at'=>now()]);
        $this->save('336', ['revision_token'=>$version, 'edit_baseline'=>$baseline])->assertSessionHasNoErrors()->assertRedirect();
        self::assertSame('336', $game->fresh()->lotteryNumber());
        self::assertSame('8.5', $game->fresh()->play_value);
        $this->assertDatabaseHas('ppb_submissions', ['id'=>3,'analysis_text'=>'等待 WP 期間的新稿']);
        $this->save('337', ['revision_token'=>$version, 'edit_baseline'=>$baseline])->assertConflict();
        self::assertSame(1, $this->pushes);
    }

    public static function timeCases(): array
    {
        return [
            ['多倫多暴龍', '曼斐斯灰熊', '364', '01:00', '09:00', false, null],
            ['金州勇士', '洛杉磯快艇', '367', '03:30', '11:30', false, null],
            ['金州勇士', '洛杉磯快艇', '367', '03:30', '11:30', true, null],
            ['金州勇士', '洛杉磯快艇', '367', '03:30', '12:15', true, '2026-12-24 04:15:00'],
        ];
    }

    #[DataProvider('timeCases')]
    public function test_manual_change_syncs_number_and_time_preserving_body_and_post_date($away, $home, $number, $utc, $local, $bound, $explicit): void
    {
        $this->prepare(old: null);
        DB::table('ppb_games')->update(['league'=>'美國職籃', 'away_team'=>$away, 'home_team'=>$home,
            'recommended_at'=>'2026-12-23 08:00:00', 'matchup_text'=>"美國職籃 $away@$home",
            'fixture_id'=>$bound ? 926 : null, 'matchup_mode'=>$bound ? 'fixture' : 'manual', 'starts_at'=>$explicit]);
        DB::table('ppb_sport_fixtures')->insert(['id'=>926,'league'=>'美國職籃','away_team'=>$away,'home_team'=>$home,'starts_at'=>"2026-12-24 $utc:00"]);
        $oldTime = $bound && !$explicit ? '12月24日 11:30' : '12月23日 16:00';
        $body = '<p>原稿中的賽事時間：12月23日 16:00</p>';
        $editor = "<div><p>運彩編號8888｜ $away@$home</p><p>賽事時間：$oldTime</p>$body</div>";
        $tree = json_decode($this->post['meta']['_elementor_data'], true);
        $tree[1]['elements'][1]['settings']['editor'] = $editor;
        $this->post['meta']['_elementor_data'] = json_encode($tree);
        $this->post['content']['rendered'] = $editor;
        if ($explicit) $this->post['content']['raw'] = substr($editor, 5, -6);
        $date = $this->post['date'];
        $this->save($number)->assertRedirect(route('ppb.games.index').'#ppb-game-1')->assertSessionHasNoErrors()
            ->assertSessionHas('status', '賽事編號已更新並核對，原文章與發布日期保留。');
        self::assertSame("<div><p>運彩編號{$number}｜ $away@$home</p><p>賽事時間：12月24日 $local</p>$body</div>", $this->post['content']['rendered']);
        if ($explicit) self::assertSame(str_replace('編號8888', '編號'.$number, substr($editor, 5, -6)), $this->post['content']['raw']);
        self::assertSame($date, $this->post['date']);
        self::assertSame($number, PpbGame::find(1)->lotteryNumber());
    }

    public static function sources(): array
    {
        return [[false, '335'], [true, '335'], [false, null], [true, '8888']];
    }

    #[DataProvider('sources')]
    public function test_t1_t2_t3_t4_t11_v2_and_legacy_sync_without_flags_or_baseline_only_change_body_number(bool $legacy, ?string $old): void
    {
        $this->prepare($legacy, old: $old);
        $before = $this->post;
        $this->save()->assertRedirect();
        self::assertSame(1, $this->pushes);
        self::assertSame('336', PpbGame::find(1)->lotteryNumber());
        foreach (['title', 'slug', 'link', 'date', 'date_gmt', 'author', 'status', 'categories', 'tags'] as $key) {
            self::assertSame($before[$key], $this->post[$key]);
        }self::assertStringContainsString('運彩編號336｜', $this->post['content']['rendered']);
        if (! $legacy) {
            self::assertSame('published', DB::table('ppb_line_manuscript_states')->where('assignment_id', 1)->value('wp_status'));
        } else {
            self::assertSame(0, DB::table('ppb_line_manuscript_states')->count());
        }
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'delete-post') || str_contains($r->url(), 'openai'));
        Storage::disk('local')->assertMissing('long-number-baselines/301.json');
    }

    public static function rejects(): array
    {
        return [['zero'], ['multiple'], ['link'], ['number'], ['push'], ['timeout'], ['prewrite'], ['author_changed']];
    }

    #[DataProvider('rejects')]
    public function test_t7_t8_t9_failed_checks_or_writes_never_save_local_fields(string $failure): void
    {
        $this->prepare(true);
        $this->failure = $failure;
        if ($failure === 'number') {
            $this->post['meta']['_elementor_data'] = str_replace('335', '999', $this->post['meta']['_elementor_data']);
            $this->post['content']['rendered'] = str_replace('335', '999', $this->post['content']['rendered']);
        }
        $before = DB::table('ppb_games')->get()->toJson();
        $r = $this->save(extra: ['play_value' => 'changed'])->assertUnprocessable();
        self::assertSame($before, DB::table('ppb_games')->get()->toJson());
        if (! in_array($failure, ['push', 'timeout'])) {
            self::assertSame(0, $this->pushes);
        }
        if (in_array($failure, ['push', 'timeout'])) {
            self::assertStringContainsString('遠端可能已寫入，請勿盲目重試', $r->json('errors.lottery_no.0'));
        }
    }

    public function test_t5_t6_legacy_author_or_matchup_change_is_rejected_before_writes(): void
    {
        $this->prepare(true);
        foreach ([['long_id' => 8], ['manual_matchup' => 'changed']] as $extra) {
            $this->save(extra: $extra)->assertUnprocessable()->assertJsonPath('errors.lottery_no.0', '長文已發布：請分開處理賽事／作者變更與編號同步');
        }self::assertSame(0, $this->pushes);
        self::assertSame('335', PpbGame::find(1)->lotteryNumber());
        Http::assertNothingSent();
    }

    private function legacyEditForm(array $overrides = []): array
    {
        return array_replace([
            'has_long_article_present' => 1, 'has_long_article' => 1, 'long_id' => '',
            'game_type' => 1, 'match_date' => '2026-12-31', 'match_time' => '16:00',
            'matchup_mode' => 'manual', 'manual_league' => '', 'manual_matchup' => 'A @ H',
            'short' => [1 => 11, 2 => 12, 3 => 7, 4 => 13, 5 => 14], 'bonus_id' => 8, 'reviewer_analyst_id' => 21,
        ], $overrides);
    }

    public static function g82Cases(): array
    {
        return [[' @ ', '', false], ['　@　', 'clone_mirrors', false], [' @ ', '', true]];
    }

    #[DataProvider('g82Cases')]
    public function test_g82_form_syncs_both_copies_despite_spacing(string $separator, string $mode, bool $inner): void
    {
        $this->prepare(old: null);
        $this->failure = $mode;
        DB::statement('ALTER TABLE ppb_sport_fixtures ADD COLUMN sport TEXT');
        foreach ([1=>11, 2=>12, 4=>13, 5=>14, 'bonus'=>8] as $slot => $analyst) {
            DB::table('ppb_assignments')->insert(['game_id'=>1, 'status'=>'active',
                'kind'=>$slot === 'bonus' ? 'bonus' : 'pick', 'slot_no'=>$slot === 'bonus' ? 1 : $slot,
                'current_analyst_id'=>$analyst, 'original_analyst_id'=>$analyst]);
        }
        $profiles = json_decode(file_get_contents(database_path('data/legacy-import-20261126/analysts.json')), true);
        foreach ($profiles as $profile) DB::table('ppb_analysts')->where('id', $profile['id'])->update(['name'=>$profile['name']]);
        DB::table('ppb_games')->update(['league'=>'NFL', 'away_team'=>'紐約巨人', 'home_team'=>'底特律獅',
            'matchup_text'=>"NFL 紐約巨人{$separator}底特律獅", 'sport'=>'other', 'reviewer_analyst_id'=>21]);
        $body = '<p>運彩編號8888｜紐約巨人@底特律獅</p><p>正文 8888 不變</p>';
        $editor = '<div>'.$body.'</div>';
        $tree = json_decode($this->post['meta']['_elementor_data'], true);
        $tree[1]['elements'][1]['settings']['editor'] = $editor;
        $this->post['meta']['_elementor_data'] = json_encode($tree);
        $this->post['content']['rendered'] = $editor;
        $this->post['content']['raw'] = str_replace('編號8888', '編號335', $inner ? $body : $editor);
        $before = $this->post;

        $html = $this->get('https://v2.csdatw.xyz/admin/games/1/edit?modal=1')->assertOk()->getContent();
        $dom = new \DOMDocument;
        @$dom->loadHTML('<?xml encoding="UTF-8">'.$html);
        $x = new \DOMXPath($dom);
        $field = fn ($name) => $x->evaluate('string(//form[@id="ppbScheduleForm"]//input[@name="'.$name.'"]/@value)');
        self::assertSame('紐約巨人@底特律獅', $field('manual_matchup'));
        self::assertNotEmpty($field('edit_baseline'));
        $pairs = [];
        foreach ($x->query('//form[@id="ppbScheduleForm"]//*[@name and not(@disabled)]') as $input) {
            if ($input->getAttribute('type') === 'checkbox' && !$input->hasAttribute('checked')) continue;
            $value = match ($input->tagName) {
                'select' => ($x->query('./option[@selected]', $input)->item(0) ?? $input->getElementsByTagName('option')->item(0))->getAttribute('value'),
                'textarea' => preg_replace('/^\r?\n/', '', $input->textContent),
                default => $input->getAttribute('value'),
            };
            $pairs[] = urlencode($input->getAttribute('name')).'='.urlencode($value);
        }
        parse_str(implode('&', $pairs), $data);
        $data['lottery_no'] = '802';
        $this->put($x->evaluate('string(//form[@id="ppbScheduleForm"]/@action)'), $data)
            ->assertSessionHasNoErrors()->assertRedirect();
        self::assertSame('802', PpbGame::find(1)->lotteryNumber());
        self::assertSame("NFL 紐約巨人{$separator}底特律獅", PpbGame::find(1)->matchup_text);
        self::assertSame(1, $this->pushes);
        $expected = str_replace('編號8888', '編號802', $editor);
        self::assertSame($expected, json_decode($this->post['meta']['_elementor_data'], true)[1]['elements'][1]['settings']['editor']);
        self::assertSame($expected, $this->post['content']['rendered']);
        self::assertSame(str_replace('編號335', '編號802', $before['content']['raw']), $this->post['content']['raw']);
        foreach (['title', 'date', 'date_gmt', 'link', 'slug', 'author'] as $key) self::assertSame($before[$key], $this->post[$key]);
        self::assertCount($mode === 'clone_mirrors' ? 0 : 1, Http::recorded(fn ($r) => $r->method() === 'POST' && isset($r['content'])));
    }

    public static function g82RawCases(): array
    {
        return [
            '31018 complete footer' => ['', '', true, true],
            '31018 body edit' => ['獅隊', '巨人隊', false, true],
            '31018 body time edit' => ['08:00', '09:00', false, true],
            '31018 extra before footer' => ['FaceBook', '人工補充FaceBook', false, true],
            '31018 extra inside card' => ['11小時', '人工補充11小時', false, true],
            '31018 extra after footer' => ['</article>', '</article>人工補充', false, true],
            'plain header and cards' => ['', '', true],
            'captioned links' => ['Facebook', '加入 Facebook 粉絲團', true],
            'site card' => ['<aside>', '<aside class="yl-post-card">更多資訊', true],
            'changed body' => ['獅隊', '巨人隊'],
            'changed time inside body' => ['08:00', '09:00'],
            'extra text before cards' => ['<aside>', '人工補充<aside>'],
            'unrelated footer' => ['Facebook', '其他連結'],
        ];
    }

    #[DataProvider('g82RawCases')]
    public function test_g82_preserves_raw_time_cards_and_style_and_checks_all_body_text(string $from, string $to, bool $allowed = false, bool $fullFooter = false): void
    {
        $this->prepare(old: '802');
        DB::table('ppb_games')->update(['league'=>'NFL', 'away_team'=>'紐約巨人', 'home_team'=>'底特律獅',
            'matchup_text'=>'NFL 紐約巨人 @ 底特律獅', 'recommended_at'=>'2026-12-28 03:00:00', 'starts_at'=>'2026-12-29 01:15:00']);
        $editor = '<div><div style="color:purple">運彩編號802｜&thinsp;紐約巨人@底特律獅</div>'
            .'<div style="font-weight:600">賽事時間：12月29日 09:15</div>'
            .'<div>文／羽羽</div><p><strong>獅隊</strong> &amp; 802</p><p>賽事時間：12月28日 08:00</p></div>';
        $raw = "運彩編號802｜ 紐約巨人 @ 底特律獅\n賽事時間：12月28日 11:00\n文／羽羽\n獅隊 & 802\n賽事時間：12月28日 08:00\n"
            .($fullFooter ? file_get_contents(base_path('tests/Fixtures/longpost/31018-footer.html'))
                : '<aside><a>Facebook</a><a>LINE 討論群</a><a>CSDA 證照班招生</a></aside>'
                .'<style>.yl-post-card {width:802px}</style>');
        $tree = json_decode($this->post['meta']['_elementor_data'], true);
        $tree[1]['elements'][1]['settings']['editor'] = $editor;
        $this->post['meta']['_elementor_data'] = json_encode($tree);
        $raw = str_replace($from, $to, $raw);
        $this->post['content'] = ['rendered'=>$editor, 'raw'=>$raw];
        $before = $this->post;
        $response = $this->save('803');
        if (! $allowed) {
            $message = $response->assertUnprocessable()->json('errors.lottery_no.0');
            self::assertStringContainsString('SWAP_RAW_CONTENT', $message);
            self::assertStringContainsString('請人工核對', $message);
            self::assertSame('802', PpbGame::find(1)->lotteryNumber());
            self::assertSame($before, $this->post);
            Http::assertNotSent(fn ($r) => $r->method() !== 'GET');
            return;
        }

        $response->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame('803', PpbGame::find(1)->lotteryNumber());
        $before['content']['raw'] = str_replace('編號802', '編號803', $raw);
        $before['content']['rendered'] = str_replace('編號802', '編號803', $editor);
        $tree[1]['elements'][1]['settings']['editor'] = $before['content']['rendered'];
        $before['meta']['_elementor_data'] = json_encode($tree);
        self::assertSame($before, $this->post);
    }

    public function test_manual_raw_edit_blocks_number_sync_before_writes(): void
    {
        $this->prepare();
        $this->post['content']['raw'] = str_replace(['335', 'Body'], ['8888', '人工修改'], $this->post['content']['rendered']);
        $before = $this->post;
        $response = $this->save()->assertUnprocessable();
        self::assertStringContainsString('請人工核對', $response->json('errors.lottery_no.0'));
        self::assertStringContainsString('SWAP_RAW_CONTENT', $response->json('errors.lottery_no.0'));
        self::assertSame('335', PpbGame::find(1)->lotteryNumber());
        self::assertSame($before, $this->post);
        Http::assertNotSent(fn ($r) => $r->method() !== 'GET');
    }

    public function test_raw_only_repair_does_not_reclone_editor_already_at_target(): void
    {
        $this->prepare();
        $this->post['content']['raw'] = $this->post['content']['rendered'];
        $this->post['meta']['_elementor_data'] = str_replace('335', '336', $this->post['meta']['_elementor_data']);
        $this->post['content']['rendered'] = str_replace('335', '336', $this->post['content']['rendered']);
        $this->save()->assertRedirect();
        self::assertSame(0, $this->pushes);
        self::assertSame($this->post['content']['rendered'], $this->post['content']['raw']);
        self::assertSame('336', PpbGame::find(1)->lotteryNumber());
    }

    public static function rawFailures(): array
    {
        return [['raw_failed'], ['raw_timeout'], ['raw_ignored'], ['concurrent_raw']];
    }

    #[DataProvider('rawFailures')]
    public function test_raw_failure_restores_both_copies_without_overwriting_concurrent_edits(string $failure): void
    {
        $this->prepare();
        $this->post['content']['raw'] = $this->post['content']['rendered'];
        $before = $this->post;
        $this->failure = $failure;
        $this->save()->assertUnprocessable();
        self::assertSame('335', PpbGame::find(1)->lotteryNumber());
        if ($failure === 'concurrent_raw') {
            self::assertSame(1, $this->pushes);
            self::assertSame($before['content']['raw'].'<p>人工修改</p>', $this->post['content']['raw']);
            self::assertSame('uncertain', DB::table('ppb_line_manuscript_states')->value('wp_status'));
        } else {
            self::assertSame(2, $this->pushes);
            self::assertSame($before, $this->post);
            self::assertSame('published', DB::table('ppb_line_manuscript_states')->value('wp_status'));
        }
    }

    public static function emptyLegacyAuthors(): array
    {
        return [[''], [null]];
    }

    #[DataProvider('emptyLegacyAuthors')]
    public function test_review_a_legacy_full_form_empty_author_only_changes_number_successfully(?string $author): void
    {
        $this->prepare(true);
        $beforePost = $this->post;
        $beforeLegacy = DB::table('ppb_legacy_pick_contents')->get()->toJson();
        $this->save(extra: $this->legacyEditForm(['long_id' => $author]))->assertRedirect()->assertSessionHasNoErrors();
        self::assertSame(1, $this->pushes);
        self::assertSame('336', PpbGame::find(1)->lotteryNumber());
        self::assertTrue(PpbGame::find(1)->has_long_article);
        self::assertSame(0, DB::table('ppb_assignments')->where('kind', 'long')->count());
        self::assertSame($beforeLegacy, DB::table('ppb_legacy_pick_contents')->get()->toJson());
        foreach (['title', 'slug', 'link', 'date', 'date_gmt'] as $key) {
            self::assertSame($beforePost[$key], $this->post[$key]);
        }
        self::assertStringContainsString('運彩編號336｜', $this->post['content']['rendered']);
        Http::assertSent(fn ($r) => $r->method() === 'GET' && str_contains($r->url(), '/posts?') && str_contains($r->url(), 'slug=synthetic-long'));
        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/clone-from-template') && $r['target_post_id'] === 301);
    }

    public function test_review_b_legacy_full_form_different_author_is_rejected_without_wp_writes(): void
    {
        $this->prepare(true);
        $before = DB::table('ppb_games')->get()->toJson();
        $this->save(extra: $this->legacyEditForm(['long_id' => 8]))->assertUnprocessable()
            ->assertJsonPath('errors.lottery_no.0', '長文已發布：請分開處理賽事／作者變更與編號同步');
        self::assertSame($before, DB::table('ppb_games')->get()->toJson());
        self::assertSame(0, $this->pushes);
        Http::assertNothingSent();
    }

    public function test_review_c_legacy_full_form_changed_matchup_is_rejected_without_wp_writes(): void
    {
        $this->prepare(true);
        $before = DB::table('ppb_games')->get()->toJson();
        $this->save(extra: $this->legacyEditForm(['manual_matchup' => 'B @ C']))->assertUnprocessable()
            ->assertJsonPath('errors.lottery_no.0', '長文已發布：請分開處理賽事／作者變更與編號同步');
        self::assertSame($before, DB::table('ppb_games')->get()->toJson());
        self::assertSame(0, $this->pushes);
        Http::assertNothingSent();
    }

    public static function hiddenSources(): array
    {
        return [[false, true], [false, false], [true, true]];
    }

    #[DataProvider('hiddenSources')]
    public function test_t12_t13_t14_t15_t16_hide_preserves_all_long_data_and_show_restores_same_rows(bool $legacy, bool $published): void
    {
        $this->prepare($legacy, $published);
        $snapshot = fn () => [DB::table('ppb_assignments')->get()->toJson(), DB::table('ppb_submissions')->get()->toJson(), DB::table('ppb_legacy_pick_contents')->get()->toJson(), DB::table('ppb_manuscript_drafts')->get()->toJson()];
        $before = $snapshot();
        $state = DB::table('ppb_line_manuscript_states')->get()->toJson();
        if (! $legacy) {
            DB::table('ppb_manuscript_drafts')->insert(['assignment_id' => 1, 'analyst_id' => 7, 'recommend_pick' => 'draft', 'body' => 'retained draft', 'base_revision' => str_repeat('a', 64), 'draft_seq' => 1]);
        }
        // Old edit modal requires all five short slots, BONUS and reviewer (edit 95-343): give the game those slots first.
        foreach ([[11, 11, 1], [12, 12, 2], [14, 13, 4], [15, 14, 5]] as [$id, $analyst, $slot]) {
            DB::table('ppb_assignments')->insert(['id' => $id, 'game_id' => 1, 'current_analyst_id' => $analyst, 'original_analyst_id' => $analyst, 'kind' => 'pick', 'status' => 'active', 'slot_no' => $slot]);
        }
        DB::table('ppb_assignments')->insert(['id' => 16, 'game_id' => 1, 'current_analyst_id' => 8, 'original_analyst_id' => 8, 'kind' => 'bonus', 'status' => 'active', 'slot_no' => 1]);
        DB::table('ppb_games')->where('id', 1)->update(['reviewer_analyst_id' => 21]);
        $before = $snapshot();
        $extra = ['has_long_article_present' => 1, 'long_id' => null, 'short' => [1 => 11, 2 => 12, 3 => 7, 4 => 13, 5 => 14], 'bonus_id' => 8, 'reviewer_analyst_id' => 21];
        if (! $published || $legacy) {
            $extra += ['game_type' => 1, 'match_date' => '2026-12-31', 'match_time' => '16:00', 'matchup_mode' => 'manual', 'manual_matchup' => 'A @ H'];
            $extra['match_time'] = '16:00';
        }
        $this->save('335', $extra)->assertRedirect();
        self::assertSame($state, DB::table('ppb_line_manuscript_states')->get()->toJson());
        self::assertFalse(PpbGame::find(1)->has_long_article);
        self::assertSame($before, $snapshot());
        self::assertSame(0, $this->pushes);
        $this->save('336', $extra)->assertRedirect();
        self::assertSame($before, $snapshot());
        self::assertFalse(PpbGame::find(1)->has_long_article);
        $this->save('336', array_replace($extra, ['has_long_article' => 1,'long_id'=>7]))->assertRedirect();
        self::assertTrue(PpbGame::find(1)->has_long_article);
        self::assertSame($before, $snapshot());
        Http::assertNotSent(fn ($r) => str_contains($r->url(), 'delete-post'));
    }

    public function test_t10_successful_sync_republishes_existing_expert_after_commit(): void
    {
        $this->prepare();
        config(['ppb_line.enabled' => true, 'ppb_line.wp_publish_enabled' => true, 'ppb_line.wp_expert_rest_base' => 'expert',
            'ppb_line.provider_id' => '200', 'ppb_line.production_provider_id' => '200', 'ppb_line.channel_id' => '201', 'ppb_line.production_channel_id' => '201', 'ppb_line.channel_secret' => 'synthetic']);
        DB::table('ppb_game_expert_publications')->insert(['game_id' => 1, 'wp_site' => 'https://csdatw.com', 'wp_expert_id' => 501, 'status' => 'published']);
        $this->save()->assertRedirect();
        self::assertSame(1, $this->pushes);
        Http::assertSent(fn ($r) => $r->method() === 'PUT' && str_ends_with($r->url(), '/wp/v2/expert/501') && $r['title'] === '20261231_336');
        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/acf/v3/expert/501') && $r['fields']['賽事編號'] === '336');
        self::assertSame('published', DB::table('ppb_game_expert_publications')->value('status'));
    }

    public function test_t17_disabled_checkbox_omission_preserves_visibility_and_never_deletes(): void
    {
        $this->prepare();
        DB::table('ppb_publications')->insert(['game_id' => 1, 'wp_site' => 'https://csdatw.com', 'wp_post_id' => 'line-unknown', 'status' => 'uploading']);
        $html = view('ppb.games-form', ['game' => PpbGame::find(1), 'analysts' => collect(), 'reviewers' => collect(), 'fixtures' => collect(), 'selected' => [], 'slotContent' => [], 'absences' => [], 'errors' => new ViewErrorBag])->render();
        self::assertMatchesRegularExpression('/name="has_long_article"[^>]*disabled/', $html);
        self::assertStringNotContainsString('name="has_long_article_present"', $html);
        // Disabled controls are omitted by browsers. A blocked save must keep the old value.
        $this->save('335')->assertUnprocessable();
        self::assertTrue(PpbGame::find(1)->has_long_article);
        self::assertSame(1, DB::table('ppb_assignments')->where('kind', 'long')->count());
        Http::assertNothingSent();
        // Also lock down omission when the control becomes enabled again (no explicit toggle).
        DB::table('ppb_publications')->where('wp_post_id', 'line-unknown')->delete();
        $this->save('335')->assertRedirect();
        self::assertTrue(PpbGame::find(1)->has_long_article);
    }

    public function test_native_visibility_controls_rotation_without_removing_its_manuscript(): void
    {
        $this->prepare();
        DB::table('ppb_analysts')->where('id', 7)->update(['name' => 'Synthetic', 'display_name' => 'Synthetic']);
        $cards = fn () => app(AnalystRotation::class)->page([])['cards'][0]['ordered'];
        self::assertCount(7, $cards());
        $this->save('335', ['has_long_article_present' => 1])->assertRedirect();
        self::assertCount(6, $cards());
        $this->save('335', ['has_long_article' => 1])->assertRedirect();
        self::assertCount(7, $cards());
        self::assertSame('https://csdatw.com/synthetic-long/', DB::table('ppb_submissions')->where('id', 1)->value('recommend_pick'));
        Http::assertNothingSent();
    }

    public function test_manual_sync_restores_clone_date_and_verifies_it_without_touching_other_metadata(): void
    {
        $this->prepare();
        $this->failure = 'date_changed';
        $before = $this->post;
        $this->save()->assertRedirect();
        self::assertSame($before['date'], $this->post['date']);
        self::assertSame($before['date_gmt'], $this->post['date_gmt']);
        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/posts/301') && array_keys($r->data()) === ['date', 'date_gmt']);
        self::assertSame(1, $this->pushes);
        self::assertCount(1, Storage::disk('local')->files('long-number-backups'));
    }

    public function test_unverifiable_restore_is_uncertain_and_cannot_be_retried(): void
    {
        $this->prepare();
        $this->failure = 'date_failed';
        $this->save()->assertUnprocessable();
        $count = count(Http::recorded());
        self::assertSame('335', PpbGame::find(1)->lotteryNumber());
        self::assertSame('uncertain', DB::table('ppb_line_manuscript_states')->value('wp_status'));
        self::assertNotNull(DB::table('ppb_line_manuscript_states')->value('wp_request_id'));
        $this->save()->assertUnprocessable();
        self::assertCount($count, Http::recorded());
    }

    public function test_stolen_claim_is_not_compensated_over_a_new_worker(): void
    {
        $this->prepare();
        $this->failure = 'claim_changed';
        $this->save()->assertUnprocessable();
        self::assertSame(1, $this->pushes);
        self::assertSame('different-worker', DB::table('ppb_line_manuscript_states')->value('wp_request_id'));
        self::assertSame('335', PpbGame::find(1)->lotteryNumber());
    }

    public function test_legacy_multiple_urls_or_ambiguous_author_are_refused_without_http(): void
    {
        $this->prepare(true);
        DB::table('ppb_legacy_pick_contents')->insert(['source_pick_id' => 102, 'game_id' => 1, 'legacy_analyst_id' => 107, 'kind' => 'long', 'recommend_pick' => 'https://csdatw.com/other/']);
        $this->save()->assertUnprocessable();
        DB::table('ppb_legacy_pick_contents')->where('source_pick_id', 102)->update(['recommend_pick' => 'https://csdatw.com/synthetic-long/', 'legacy_analyst_id' => 108]);
        $this->save()->assertUnprocessable();
        Http::assertNothingSent();
        self::assertSame('335', PpbGame::find(1)->lotteryNumber());
    }

    public function test_nonproduction_manual_sync_is_refused_without_any_request(): void
    {
        $this->prepare();
        config(['ppb_line.mode' => 'test']);
        $this->save()->assertUnprocessable();
        Http::assertNothingSent();
        self::assertSame('335', PpbGame::find(1)->lotteryNumber());
    }

    public function test_unchanged_published_game_returns_to_schedule_without_republishing(): void
    {
        $this->prepare();
        config(['ppb_line.long_number_swap_enabled' => true]);
        DB::table('ppb_games')->where('id', 1)->update(['market_type' => 1]);
        $this->save('335')->assertRedirect(route('ppb.games.index').'#ppb-game-1')
            ->assertSessionHas('status', '編號與賽事資料未變更，未重新發布。');
        Http::assertNothingSent();
    }

    public function test_hide_still_saves_when_optional_swap_flag_is_enabled_and_number_unchanged(): void
    {
        $this->prepare();
        config(['ppb_line.long_number_swap_enabled' => true]);
        $this->save('335',['has_long_article_present' => 1])->assertRedirect();
        self::assertFalse(PpbGame::find(1)->has_long_article);
        self::assertSame(1,DB::table('ppb_assignments')->where('kind','long')->count());
        Http::assertNothingSent();
    }
    public function test_remote_already_new_number_is_read_only_noop_and_saves_verified_local_number():void
    {
        $this->prepare(true);
        $this->post['meta']['_elementor_data']=str_replace('335','336',$this->post['meta']['_elementor_data']);
        $this->post['content']['rendered']=str_replace('335','336',$this->post['content']['rendered']);
        $this->save()->assertRedirect();self::assertSame('336',PpbGame::find(1)->lotteryNumber());self::assertSame(0,$this->pushes);
        self::assertCount(0,Storage::disk('local')->files('long-number-backups'));Http::assertNotSent(fn($r)=>$r->method()!=='GET');
    }

    public function test_backup_pruning_never_removes_current_backup_when_timestamps_tie():void
    {
        $this->prepare();$publisher=app(\App\Services\Ppb\Line\LongNumberPublisher::class);
        for($i=0;$i<35;$i++){$path=$publisher->backup(['before'=>['synthetic'=>$i],'base'=>[]]);Storage::disk('local')->assertExists($path);}
        self::assertCount(30,Storage::disk('local')->files('long-number-backups'));
    }

}
