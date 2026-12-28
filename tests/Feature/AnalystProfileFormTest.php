<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Support\LineAdminFixture;
use Tests\TestCase;

class AnalystProfileFormTest extends TestCase
{
    use LineAdminFixture;

    private const INDEX = 'https://v2.csdatw.xyz/admin/analysts';

    protected function setUp(): void
    {
        parent::setUp();
        $this->database();
        $this->staff();
        DB::statement('ALTER TABLE ppb_analysts ADD COLUMN internal_notes TEXT');
    }

    public function test_schedule_display_and_multiple_tags_are_independent_of_account_status(): void
    {
        (require database_path('migrations/2026_12_28_000040_add_analyst_schedule_tags.php'))->up();
        $url = self::INDEX.'/7';
        $input = ['name'=>'洛老師', 'status'=>'active', 'user_type'=>0];
        DB::table('ppb_analysts')->where('id', 7)->update($input);
        $tags = DB::table('ppb_analyst_tags');
        self::assertSame(['籃球','棒球','足球'], $tags->orderBy('id')->pluck('name')->all());
        $this->assertDatabaseCount('ppb_analyst_tag_links', 0);
        $this->assertDatabaseHas('ppb_analysts', ['id'=>7, 'schedule_visible'=>1]);
        $this->put($url, $input + ['modal'=>1, 'schedule_visible'=>'0', 'schedule_tags'=>['1','3'], 'new_schedule_tag'=>'網球'])
            ->assertOk();
        $this->assertDatabaseHas('ppb_analysts', ['id'=>7, 'schedule_visible'=>0, 'status'=>'active']);
        foreach (['','?modal=1'] as $suffix) {
            $html = $this->get($url.'/edit'.$suffix)->assertOk()->assertSeeText('賽事排班顯示')->assertSeeText('網球')->getContent();
            $dom = new \DOMDocument;
            @$dom->loadHTML($html);
            $xpath = new \DOMXPath($dom);
            self::assertCount(0, $xpath->query('//input[@name="schedule_visible" and @checked]'));
            self::assertSame(['1','3','4'], array_map(fn ($node) => $node->getAttribute('value'),
                iterator_to_array($xpath->query('//input[@name="schedule_tags[]" and @checked]'))));
        }
        $this->put($url, $input)->assertRedirect(self::INDEX);
        $this->assertDatabaseCount('ppb_analyst_tag_links', 3);
        $this->put($url, $input + ['schedule_visible'=>1, 'schedule_tags'=>[999]])->assertSessionHasErrors('schedule_tags.0');
        $this->assertDatabaseCount('ppb_analyst_tag_links', 3);
        $this->put($url, $input + ['schedule_visible'=>1])->assertRedirect(self::INDEX);
        $this->assertDatabaseCount('ppb_analyst_tag_links', 0);
        $this->assertDatabaseHas('ppb_analysts', ['id'=>7, 'schedule_visible'=>1]);
    }

    public function test_create_and_edit_show_named_levels_and_only_editable_fields(): void
    {
        DB::table('ppb_analysts')->where('id', 7)->update(['user_type' => 3, 'rating_level' => 0, 'analyst_level' => 0]);
        foreach (['/create', '/7/edit'] as $path) {
            $response = $this->get(self::INDEX.$path)->assertOk()
                ->assertSeeText('初始級別（選填）')->assertSeeText('資歷（選填）')
                ->assertSeeText('隨機產生')->assertSeeText('排班預覽')
                ->assertDontSeeText('LINE 身分來源關聯')->assertDontSeeText('目前 LINE ID');
            $dom = new \DOMDocument();
            $dom->loadHTML($response->getContent(), LIBXML_NOERROR);
            $xpath = new \DOMXPath($dom);
            foreach (['user_type' => '身分類型', 'color' => '排班文字色（選填）', 'background' => '排班背景色（選填）'] as $field => $label) {
                self::assertSame($label, $xpath->evaluate("string(//label[@for='$field'])"));
            }
            $note = $xpath->evaluate('string(//select[@id="user_type"]/following-sibling::p[1])');
            self::assertStringContainsString('短文／BONUS／長文可指派給「分析師」或「核稿＋分析師」', $note);
            self::assertStringContainsString('核稿可指派給「核稿＋分析師」或「核稿」', $note);
            self::assertStringContainsString('主持人不參與分析稿或核稿指派', $note);
            self::assertDoesNotMatchRegularExpression('/[0-9]/', $note);
            foreach (['display_name', 'account_id', 'line_id', 'line_name'] as $field) {
                self::assertSame(0, $xpath->query("//*[@name='$field']")->length);
            }
            $expectedSelection = $path === '/create'
                ? ['user_type' => '0']
                : ['user_type' => '3', 'rating_level' => '0', 'analyst_level' => '0'];
            foreach ([
                'user_type' => [0 => '分析師', 1 => '核稿＋分析師', 2 => '核稿', 3 => '主持人'],
                'rating_level' => ['' => '未提供', 3 => 'S級', 2 => 'A級', 1 => 'B級', 0 => 'C級'],
                'analyst_level' => ['' => '未提供', 0 => '新銳分析師', 1 => '資深分析師'],
            ] as $field => $expected) {
                $options = [];
                $selected = null;
                foreach ($xpath->query("//select[@name='$field']/option") as $option) {
                    $options[$option->getAttribute('value')] = $option->textContent;
                    if ($option->hasAttribute('selected')) $selected = $option->getAttribute('value');
                }
                self::assertSame($expected, $options);
                self::assertSame($expectedSelection[$field] ?? null, $selected);
            }
            self::assertSame(1, $xpath->query('//button[@id="random-colors" and @type="button"]')->length);
            self::assertSame(1, $xpath->query('//output[@for="color background"]')->length);
        }
    }

    public function test_omitted_associations_default_to_null_and_survive_profile_edits(): void
    {
        $input = ['name' => 'New profile', 'status' => 'active', 'user_type' => 0, 'internal_notes' => 'Note'];
        $saved = ['display_name' => 'Alias', 'account_id' => 42, 'line_id' => 'U'.str_repeat('a', 32), 'line_name' => 'Private'];
        $this->post(self::INDEX, $input)->assertRedirect(self::INDEX);
        $this->assertDatabaseHas('ppb_analysts', $input + array_fill_keys(array_keys($saved), null));

        DB::table('ppb_analysts')->where('id', 7)->update($saved);
        $input['name'] = 'Updated profile';
        $input += ['rating_level' => 3, 'analyst_level' => 1, 'color' => '#FFFFFF', 'background' => '#3730A3'];
        $this->put(self::INDEX.'/7', $input)->assertRedirect(self::INDEX);
        $this->assertDatabaseHas('ppb_analysts', ['id' => 7] + $input + $saved);
    }

    public function test_every_random_schedule_color_pair_meets_wcag_normal_text_contrast(): void
    {
        $html = $this->get(self::INDEX.'/create')->assertOk()->getContent();
        self::assertSame(1, preg_match('/const palette = (.+);/', $html, $matches));
        $pairs = json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR);
        self::assertGreaterThanOrEqual(6, count($pairs));
        self::assertCount(count($pairs), array_unique(array_column($pairs, 1)));
        foreach ($pairs as [$color, $background]) {
            $a = $this->luminance($color);
            $b = $this->luminance($background);
            self::assertGreaterThanOrEqual(4.5, (max($a, $b) + 0.05) / (min($a, $b) + 0.05), "$color / $background");
        }
    }

    private function luminance(string $hex): float
    {
        self::assertMatchesRegularExpression('/^#[0-9A-F]{6}$/', $hex);
        [$r, $g, $b] = array_map(function ($channel) {
            $v = hexdec($channel) / 255;
            return $v <= 0.04045 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        }, str_split(substr($hex, 1), 2));

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }
}
