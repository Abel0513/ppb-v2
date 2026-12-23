<?php
namespace Tests\Feature;

use App\Models\{PpbAssignment,PpbGame,PpbAnalyst};
use App\Services\Ppb\Line\{LineManuscriptEffects,LongTextFormatter};
use Illuminate\Support\Facades\{DB,Schema,Http};
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LineBusinessFixture;
use Tests\TestCase;

class LineMatchPublicationParityTest extends TestCase
{
    use LineBusinessFixture;
    private function fixtures(): void
    {
        $this->businessDatabase();Schema::table('ppb_games',fn(Blueprint $t)=>$t->unsignedBigInteger('fixture_id')->nullable());
        DB::statement('CREATE TABLE ppb_sport_fixtures (id INTEGER PRIMARY KEY,starts_at DATETIME,away_team TEXT,home_team TEXT)');
        DB::table('ppb_sport_fixtures')->insert([
            ['id'=>1,'starts_at'=>'2026-12-31 18:00:00','away_team'=>'StoredAway','home_team'=>'StoredHome'],
            ['id'=>2,'starts_at'=>'2027-01-02 02:00:00','away_team'=>'BoundAway','home_team'=>'BoundHome'],
        ]);
        DB::table('ppb_games')->where('id',1)->update(['matchup_text'=>'StoredAway @ StoredHome','fixture_id'=>2,'starts_at'=>null]);
    }
    private function payload(string $text): array
    {
        return (new \ReflectionMethod(LineManuscriptEffects::class,'payload'))->invoke(app(LineManuscriptEffects::class),[
            'slug'=>'reserved-uuid',
            'game'=>PpbGame::findOrFail(1),'analyst'=>PpbAnalyst::findOrFail(7),'a'=>PpbAssignment::findOrFail(1),
            'render_text'=>(new \ReflectionMethod(LineManuscriptEffects::class,'renderInput'))->invoke(app(LineManuscriptEffects::class),$text),
            's'=>(object)['analysis_text'=>$text],'state'=>(object)['wp_post_id'=>null],
        ]);
    }
    public function test_publishing_blank_game_time_uses_bound_fixture_time_and_teams_without_backfill_or_guess(): void
    {
        $this->fixtures();$before=[DB::table('ppb_games')->get()->toJson(),DB::table('ppb_sport_fixtures')->get()->toJson()];
        $p=$this->payload('本人分析文');$content=$p['replacements']['{{content}}'];
        self::assertStringContainsString('賽事時間：1月2日 10:00',$content);self::assertStringContainsString('BoundAway&thinsp;@&thinsp;BoundHome',$content);self::assertStringNotContainsString('StoredAway',$content);
        self::assertSame($before,[DB::table('ppb_games')->get()->toJson(),DB::table('ppb_sport_fixtures')->get()->toJson()]);Http::assertNothingSent();
    }
    public function test_first_publication_prefers_full_matchup_then_earliest_later_pair_across_dates(): void
    {
        $this->fixtures();
        DB::statement('ALTER TABLE ppb_sport_fixtures ADD COLUMN league TEXT');
        DB::table('ppb_games')->update(['fixture_id'=>null, 'recommended_at'=>'2026-12-23 08:00:00',
            'away_team'=>'金州勇士', 'home_team'=>'洛杉磯快艇', 'matchup_text'=>'美國職籃 金州勇士@洛杉磯快艇']);
        foreach (['2026-12-23 08:00:00', '2026-12-23 09:00:00', '2026-12-25 03:30:00', '2026-12-24 03:30:00'] as $i=>$time) {
            DB::table('ppb_sport_fixtures')->insert(['starts_at'=>$time, 'away_team'=>'金州勇士', 'home_team'=>'洛杉磯快艇',
                'league'=>$i === 1 ? '其他' : '美國職籃']);
        }
        self::assertStringContainsString('賽事時間：12月24日 11:30', $this->payload('原稿')['replacements']['{{content}}']);
        DB::table('ppb_sport_fixtures')->where('league','美國職籃')->delete();
        self::assertStringContainsString('賽事時間：12月23日 17:00', $this->payload('原稿')['replacements']['{{content}}']);
        DB::table('ppb_sport_fixtures')->delete();
        self::assertStringContainsString('賽事時間：12月23日 16:00', $this->payload('原稿')['replacements']['{{content}}']);
    }

    public static function fallbacks(): array
    {
        return [
            ['2027-01-04 04:00:00',2,false,'1月4日 12:00'],
            [null,999,false,'1月1日 00:00'],[null,null,false,'1月1日 00:00'],
            [null,2,true,'1月1日 00:00'],['2027-01-04 04:00:00',999,false,'1月4日 12:00'],
        ];
    }
    #[DataProvider('fallbacks')]
    public function test_explicit_game_time_then_bound_fixture_then_recommendation(?string $start,?int $fixture,bool $missingFixtureTime,string $expected): void
    {
        $this->fixtures();DB::table('ppb_games')->where('id',1)->update(['starts_at'=>$start,'fixture_id'=>$fixture]);
        if($missingFixtureTime)DB::table('ppb_sport_fixtures')->where('id',2)->update(['starts_at'=>null]);
        $p=$this->payload('本人分析文');self::assertStringContainsString('賽事時間：'.$expected,$p['replacements']['{{content}}']);Http::assertNothingSent();
    }
    public function test_gpt_cannot_replace_recognized_original_title_but_adjusted_body_is_used(): void
    {
        $this->fixtures();$original="運彩分析解盤》12/31 A&B @ H By作者\n".str_repeat('原文分析內容。',20);
        $adjusted="運彩分析解盤》12/31 GPT @ H By作者\n".str_repeat('校正後內容。',20);
        config(['ppb_line.gpt_adjustment_enabled'=>true,'ppb_line.gpt_api_key'=>'synthetic','ppb_line.gpt_adjustment_model'=>'synthetic']);
        Http::swap((new Factory)->preventStrayRequests()->fake(['*'=>Http::response(['choices'=>[['message'=>['content'=>$adjusted]]]])]));
        $p=$this->payload($original);self::assertSame('運彩分析解盤》12/31 A&B @ H By作者',$p['post_title']);self::assertStringContainsString('校正後內容',$p['replacements']['{{content}}']);self::assertStringNotContainsString('GPT 新標題',$p['replacements']['{{content}}']);Http::assertSentCount(1);
    }
    public function test_no_recognized_original_title_retains_existing_adjusted_title_behavior(): void
    {
        $this->fixtures();$original=str_repeat('原文分析內容。',10)."\n".str_repeat('原文分析內容。',10);$adjusted="運彩分析解盤》GPT 標題\n".str_repeat('校正後內容。',20);
        config(['ppb_line.gpt_adjustment_enabled'=>true,'ppb_line.gpt_api_key'=>'synthetic','ppb_line.gpt_adjustment_model'=>'synthetic']);
        Http::swap((new Factory)->preventStrayRequests()->fake(['*'=>Http::response(['choices'=>[['message'=>['content'=>$adjusted]]]])]));
        self::assertSame('運彩分析解盤》GPT 標題',$this->payload($original)['post_title']);Http::assertSentCount(1);
    }
    public function test_original_title_is_preserved_with_adjustment_off_or_gpt_omitting_its_title(): void
    {
        $this->fixtures();$formatter=app(LongTextFormatter::class);$original="運彩分析解盤》12/31 A @ H By作者\n原文段落";
        self::assertSame('運彩分析解盤》12/31 A @ H By作者',$this->payload($original)['post_title']);Http::assertNothingSent();
        $protected=$formatter->protectTitle($original,"第一段校正正文\n第二段校正正文");$formatted=$formatter->format($protected,'作者','對戰','時間');
        self::assertSame('運彩分析解盤》12/31 A @ H By作者',$formatted['title']);self::assertStringContainsString('原文段落',$formatted['content']);self::assertStringNotContainsString('校正正文',$formatted['content']);
        self::assertNull($formatter->originalTitle("這是正文\n運彩分析解盤》後段標記"));
    }
    public static function comparisonTitles(): array
    {
        return [['運彩分析解盤》A<B vs C'],['運彩分析解盤》小分<2.5 & 大分>1.5'],['運彩分析解盤》A < B > C'],['運彩分析解盤》尾端比較符號 <']];
    }
    #[DataProvider('comparisonTitles')]
    public function test_publication_title_preserves_literal_less_than_without_truncation(string $title): void
    {
        $this->fixtures();self::assertSame($title,$this->payload($title."\n正文")['post_title']);Http::assertNothingSent();
    }
    public function test_s15_payload_uses_bound_fixture_id_among_same_teams_with_different_times():void
    {
        $this->fixtures();DB::table('ppb_sport_fixtures')->update(['away_team'=>'SameAway','home_team'=>'SameHome']);DB::table('ppb_sport_fixtures')->insert(['id'=>3,'starts_at'=>'2027-01-02 07:00:00','away_team'=>'SameAway','home_team'=>'SameHome']);
        DB::table('ppb_games')->where('id',1)->update(['matchup_text'=>'SameAway @ SameHome','fixture_id'=>2,'starts_at'=>null]);$before=DB::table('ppb_sport_fixtures')->get()->toJson();
        $content=$this->payload('本人原稿')['replacements']['{{content}}'];self::assertStringContainsString('賽事時間：1月2日 10:00',$content);self::assertStringNotContainsString('賽事時間：1月2日 15:00',$content);self::assertStringContainsString('SameAway&thinsp;@&thinsp;SameHome',$content);self::assertSame($before,DB::table('ppb_sport_fixtures')->get()->toJson());Http::assertNothingSent();
    }

}
