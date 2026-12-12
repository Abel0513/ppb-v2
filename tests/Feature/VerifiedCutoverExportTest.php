<?php
namespace Tests\Feature;

use RuntimeException;
use Tests\Support\CutoverSourceFixture;
use Tests\TestCase;

class VerifiedCutoverExportTest extends TestCase
{
    use CutoverSourceFixture;
    private string $directory;
    protected function setUp(): void { parent::setUp(); $this->directory=sys_get_temp_dir().'/ppb-verified-export-'.bin2hex(random_bytes(8)); }
    protected function tearDown(): void { \Illuminate\Support\Facades\File::deleteDirectory($this->directory); parent::tearDown(); }
    private function golden(string $name): array { return json_decode(file_get_contents(database_path('data/legacy-import-20261126/'.$name.'.json')),true,512,JSON_THROW_ON_ERROR); }
    private function fails(callable $call, string $code): void
    {
        try { $call(); self::fail('Unverified source accepted'); } catch(RuntimeException $e) { self::assertSame($code,$e->getMessage()); }
    }

    public function test_golden_prediction_133_and_matchup_138_and_exists_has_long_138(): void
    {
        $pdo=$this->sourcePDO(); $games=$this->golden('games'); $picks=$this->golden('picks'); $predictions=0;$matchups=0;
        foreach($games as $g){
            $row=$this->sourceGame(['id'=>$g['id'],'game_type'=>$g['game_type'],'game_id'=>$g['game_number'],'recommended_time'=>$g['recommended_time'],
                'lottery_no'=>$g['lottery_no'],'matchup'=>$g['matchup'],'play_type'=>$g['play_type'],'play_value'=>$g['play_value'],'market_type'=>$g['market_type'],'reviewer'=>$g['reviewer_id']]);
            $this->sourceInsert($pdo,'pay_schedule',$row);
            if(in_array($g['play_type'],[1,2,3],true)){
                self::assertSame($g['prediction'],\CutoverSnapshotExport::prediction($g['play_type'],$g['play_value']));++$predictions;
            }
            // Matchup parsing is independently checked for all138, including5 historically unparsed play types.
            $projected=\CutoverSnapshotExport::normalizeRows('games',[['id'=>$g['id'],'reviewer_id'=>1,'play_type'=>4,'play_value'=>'Synthetic','matchup'=>$g['matchup'],'fixture_snapshot'=>null]]);
            $out=\CutoverSnapshotExport::games($projected)[0];
            self::assertSame([$g['league'],$g['away'],$g['home']],[$out['league'],$out['away'],$out['home']]);++$matchups;
        }
        foreach($picks as $p)$this->sourceInsert($pdo,'pay_analyst_pick',$this->sourcePick(['id'=>$p['id'],'gid'=>$p['game_id'],'is_long'=>$p['kind']==='long'?1:0]));
        $statement=$pdo->prepare(\CutoverSnapshotExport::queries()['games']);$statement->execute(['start'=>\CutoverSnapshotExport::START]);
        $rows=\CutoverSnapshotExport::normalizeRows('games',$statement->fetchAll(\PDO::FETCH_ASSOC));
        $expected=array_column($games,'has_long','id');foreach($rows as $row)self::assertSame($expected[$row['id']],$row['has_long']);
        self::assertSame(133,$predictions);self::assertSame(138,$matchups);self::assertCount(138,$rows);
    }

    public function test_golden_24_video_months_and_sport_tags_remain_available_with_explicit_june_override(): void
    {
        $pdo=$this->sourcePDO();$expected=[];
        foreach($this->golden('videos') as $v){
            $this->sourceInsert($pdo,'pay_video_schedule',['id'=>$v['id'],'schedule_date'=>$v['date'].' 00:00:00','schedule_week'=>$v['week_label'],'matchup'=>$v['sport_tag'].'   ']);
            $expected[$v['id']]=[$v['month'],$v['sport_tag'],$v['date']];
        }
        $rows=\CutoverSnapshotExport::read($pdo,[],'2026-06')['videos'];self::assertCount(24,$rows);
        foreach($rows as $v)self::assertSame($expected[$v['id']],[$v['month'],$v['sport_tag'],$v['date']]);
        self::assertSame([],\CutoverSnapshotExport::UNVERIFIED);
        self::assertSame(24,\CutoverSnapshotExport::export($pdo,$this->directory,[],'2026-06')['videos.json']);
    }

    public function test_golden_892_pick_slots_are_independent_of_input_order(): void
    {
        $this->sourcePDO();$expected=$this->golden('picks');$rows=[];$slots=[];
        foreach($expected as $p){
            $rows[]=['id'=>$p['id'],'game_id'=>$p['game_id'],'analyst_id'=>$p['analyst_id'],'is_substitute'=>$p['is_substitute'],'is_win'=>$p['is_win'],
                'is_bonus'=>$p['kind']==='bonus'?1:0,'is_long'=>$p['kind']==='long'?1:0,'recommend_pick'=>$p['kind']==='long'?$p['long_url']:'Synthetic','short_analysis'=>'Synthetic'];
            $slots[$p['id']]=$p['slot'];
        }
        shuffle($rows);$out=\CutoverSnapshotExport::picks($rows);self::assertCount(892,$out);
        foreach($out as $p)self::assertSame($slots[$p['id']],$p['slot']);
    }

    public function test_confirmed_profile_cohorts_match_35_and_33_golden_ids_and_trim_line_names(): void
    {
        $pdo=$this->sourcePDO();
        $cohorts=[0=>[...range(2,21),...range(24,29),40,52,53,54,55],1=>[22,49],2=>[35,36],3=>[31,32,33,34]];
        foreach($cohorts as $type=>$ids)foreach($ids as $id)$this->sourceInsert($pdo,'pay_analyst_profiles',['id'=>$id,'user_type'=>$type,'analyst_name'=>'Synthetic '.$id,'line_name'=>($id===53?' ':'').'Synthetic '.$id,'line_id'=>'PRIVATE_SYNTHETIC']);
        $out=\CutoverSnapshotExport::read($pdo);
        self::assertSame(array_column($this->golden('analysts'),'id'),array_column($out['analysts'],'id'));
        $line=json_decode(file_get_contents(database_path('data/legacy-import-20261126b/analyst_line_names.json')),true);
        $ids=array_column($line,'legacy_analyst_id');sort($ids);
        self::assertSame($ids,array_column($out['analyst_line_names'],'legacy_analyst_id'));
        self::assertCount(35,$out['analysts']);self::assertCount(33,$out['analyst_line_names']);
        self::assertSame('Synthetic 53',array_column($out['analyst_line_names'],'line_name','legacy_analyst_id')[53]);
        self::assertSame(35,\CutoverSnapshotExport::export($pdo,$this->directory)['analysts.json']);
        self::assertStringNotContainsString('PRIVATE_SYNTHETIC',file_get_contents($this->directory.'/analysts.json'));
    }

    public function test_sqlite_projection_kind_text_nulls_urls_special_play_and_original_results(): void
    {
        $pdo=$this->sourcePDO();
        $this->sourceInsert($pdo,'pay_schedule',$this->sourceGame(['play_type'=>4,'play_value'=>'','market_type'=>'','lottery_no'=>'']));
        $this->sourceInsert($pdo,'pay_analyst_pick',$this->sourcePick(['id'=>1,'recommend_pick'=>"  推薦  兩格\r\n次行  ",'short_analysis'=>"  首段\r\n\r\n次段\r末段  ",'is_win'=>0]));
        $this->sourceInsert($pdo,'pay_analyst_pick',$this->sourcePick(['id'=>2,'is_bonus'=>1,'recommend_pick'=>'','short_analysis'=>null,'is_win'=>2]));
        $this->sourceInsert($pdo,'pay_analyst_pick',$this->sourcePick(['id'=>3,'is_long'=>1,'recommend_pick'=>'https://www.csdatw.com/123/','short_analysis'=>'98765','is_win'=>null]));
        $this->sourceInsert($pdo,'pay_analyst_pick',$this->sourcePick(['id'=>4,'is_long'=>1,'is_bonus'=>1,'recommend_pick'=>null,'short_analysis'=>'98765']));
        $out=\CutoverSnapshotExport::read($pdo);$p=$out['picks'];$g=$out['games'][0];
        self::assertSame(['short','bonus','long','long'],array_column($p,'kind'));
        self::assertSame("推薦  兩格\n次行",$p[0]['recommend']);self::assertSame("首段\n\n次段\n末段",$p[0]['analysis']);
        self::assertNull($p[1]['recommend']);self::assertNull($p[1]['analysis']);
        self::assertNull($p[2]['recommend']);self::assertNull($p[2]['analysis']);self::assertSame('https://www.csdatw.com/123/',$p[2]['long_url']);
        self::assertNull($p[0]['long_url']);self::assertNull($p[3]['long_url']);self::assertSame([0,2,null,1],array_column($p,'is_win'));
        self::assertNull($g['market_type']);self::assertNull($g['play_value']);self::assertNull($g['lottery_no']);self::assertTrue($g['has_long']);self::assertFalse($g['cancelled']);
        self::assertSame('推',$g['prediction']);
    }

    public function test_prediction_php_semantics_and_invalid_type_or_reviewer_fail_closed(): void
    {
        $this->sourcePDO();
        foreach([[1,'2','推 讓分 +2'],[1,'1e2','推 讓分 +1e2'],[1,'+2','推 讓分 +2'],[1,'-2','推 讓分 -2'],[4,'  特殊   玩法 ','推 特殊 玩法'],[5,' only  value ','only value']] as [$type,$value,$expected])self::assertSame($expected,\CutoverSnapshotExport::prediction($type,$value));
        foreach([0,6] as $type)$this->fails(fn()=>\CutoverSnapshotExport::prediction($type,''),'EXPORT_PLAY_TYPE_INVALID');
        foreach([0,null] as $reviewer){$pdo=$this->sourcePDO();$this->sourceInsert($pdo,'pay_schedule',$this->sourceGame(['reviewer'=>$reviewer]));$this->fails(fn()=>\CutoverSnapshotExport::export($pdo,$this->directory),'EXPORT_UNVERIFIED_EMPTY_VALUE:reviewer');}
    }

    public function test_fixture_snapshot_priority_and_strict_ambiguous_split_and_explicit_acceptance(): void
    {
        $pdo=$this->sourcePDO();
        $fixture=['league'=>'世界盃資格賽 美洲區','away'=>'Away With Spaces','home'=>'Home'];
        $this->sourceInsert($pdo,'pay_schedule',$this->sourceGame(['fixture_snapshot'=>json_encode($fixture),'matchup'=>'do not split this']));
        $g=\CutoverSnapshotExport::read($pdo)['games'][0];self::assertSame($fixture,array_intersect_key($g,$fixture));
        $pdo->exec('DELETE FROM pay_schedule');
        $this->sourceInsert($pdo,'pay_schedule',$this->sourceGame(['id'=>460,'matchup'=>'League Away With Spaces @ Home']));
        $this->fails(fn()=>\CutoverSnapshotExport::export($pdo,$this->directory),'EXPORT_UNVERIFIED_MATCHUP_SPLIT:460');
        $g=\CutoverSnapshotExport::read($pdo,[460])['games'][0];self::assertSame(['League','Away With Spaces','Home'],[$g['league'],$g['away'],$g['home']]);
        self::assertSame(1,\CutoverSnapshotExport::export($pdo,$this->directory,[460])['games.json']);
        $pdo->exec("UPDATE pay_schedule SET matchup='no separator'");
        $this->fails(fn()=>\CutoverSnapshotExport::read($pdo,[460]),'EXPORT_UNVERIFIED_MATCHUP_SPLIT:460');
    }

    public function test_invalid_flags_results_and_long_urls_are_rejected_without_rewriting(): void
    {
        $this->sourcePDO();
        foreach(['https://csdatw.com.evil.test/x','http://csdatw.com/x','https://evil.test/x'] as $url){
            $row=['id'=>1,'game_id'=>1,'analyst_id'=>1,'is_substitute'=>0,'is_win'=>1,'is_bonus'=>0,'is_long'=>1,'recommend_pick'=>$url,'short_analysis'=>'987'];
            $this->fails(fn()=>\CutoverSnapshotExport::picks([$row]),'EXPORT_LONG_URL_INVALID');
        }
        $row['recommend_pick']='https://csdatw.com/x';$row['is_long']=2;
        $this->fails(fn()=>\CutoverSnapshotExport::picks([$row]),'EXPORT_PICK_FLAGS_INVALID');
        $row['is_long']=1;$row['is_win']=3;
        $this->fails(fn()=>\CutoverSnapshotExport::picks([$row]),'EXPORT_IS_WIN_INVALID');
    }

    public function test_video_filter_defaults_to_july_and_is_overridable_while_writer_stays_private(): void
    {
        $pdo=$this->sourcePDO();
        foreach([1=>'2026-06-30 23:59:59',2=>'2026-07-01 00:00:00'] as $id=>$at)$this->sourceInsert($pdo,'pay_video_schedule',['id'=>$id,'schedule_date'=>$at,'matchup'=>'NBA']);
        self::assertSame([2],array_column(\CutoverSnapshotExport::read($pdo)['videos'],'id'));
        self::assertCount(2,\CutoverSnapshotExport::read($pdo,[],'2026-06')['videos']);
        self::assertSame([2],array_column(\CutoverSnapshotExport::read($pdo,[],'2026-07')['videos'],'id'));
        $this->fails(fn()=>\CutoverSnapshotExport::queries('2026-13'),'EXPORT_VIDEOS_FROM_INVALID');
        $method=new \ReflectionMethod(\CutoverSnapshotExport::class,'writeSnapshot');self::assertTrue($method->isPrivate());
        try{\CutoverSnapshotExport::writeSnapshot(['videos'=>[]],$this->directory);self::fail('Private writer externally callable');}catch(\Error $e){self::assertStringContainsString('private',$e->getMessage());}
        self::assertSame(1,\CutoverSnapshotExport::export($pdo,$this->directory)['videos.json']);
    }
    public function test_cli_options_keep_owner_defaults_and_extend_ids_or_override_month(): void
    {
        $pdo=$this->sourcePDO();
        self::assertSame([$this->directory,[459],'2026-07'],\CutoverSnapshotExport::options([$this->directory]));
        [$directory,$accept,$from]=\CutoverSnapshotExport::options(['--videos-from=2026-06',$this->directory,'--accept-matchup-split=460']);
        self::assertSame([$this->directory,[459,460],'2026-06'],[$directory,$accept,$from]);
        $this->sourceInsert($pdo,'pay_schedule',$this->sourceGame(['id'=>459,'matchup'=>'League Away With Spaces @ Home']));
        self::assertSame(1,\CutoverSnapshotExport::export($pdo,$directory,$accept,$from)['games.json']);
        foreach(['--accept-matchup-split=0','--accept-matchup-split=459,x','--accept-matchup-split=99999999999999999999999','--videos-from=2026-13'] as $option){
            try{\CutoverSnapshotExport::options([$this->directory,$option]);self::fail('Invalid CLI option accepted');}catch(RuntimeException $e){self::assertStringStartsWith('EXPORT_',$e->getMessage());}
        }
    }

    public function test_owner_confirmed_459_defaults_and_matchup_trim_preserve_internal_spacing(): void
    {
        $pdo=$this->sourcePDO();
        $text='WTA美國網球公開賽雙打 詹皓晴 / M.瓊特@謝淑薇 / 奧斯塔佩科';
        $this->sourceInsert($pdo,'pay_schedule',$this->sourceGame(['id'=>459,'matchup'=>" \t".$text."\r\n"]));
        $game=\CutoverSnapshotExport::read($pdo)['games'][0];
        self::assertSame([$text,'WTA美國網球公開賽雙打','詹皓晴 / M.瓊特','謝淑薇 / 奧斯塔佩科'],[$game['matchup'],$game['league'],$game['away'],$game['home']]);
        self::assertSame(1,\CutoverSnapshotExport::export($pdo,$this->directory)['games.json']);
        $pdo->exec('DELETE FROM pay_schedule');
        $this->sourceInsert($pdo,'pay_schedule',$this->sourceGame(['id'=>460,'matchup'=>$text]));
        $this->fails(fn()=>\CutoverSnapshotExport::read($pdo),'EXPORT_UNVERIFIED_MATCHUP_SPLIT:460');
        self::assertSame('詹皓晴 / M.瓊特',\CutoverSnapshotExport::read($pdo,[460])['games'][0]['away']);
        $pdo->exec('DELETE FROM pay_schedule');
        $this->sourceInsert($pdo,'pay_schedule',$this->sourceGame(['matchup'=>"  League  Away @ Home  "]));
        self::assertSame('League  Away @ Home',\CutoverSnapshotExport::read($pdo)['games'][0]['matchup']);
    }

    public function test_pick_stored_code_exports_verbatim_separately_from_schedule_foreign_key():void
    {
        $pdo=$this->sourcePDO();$this->sourceInsert($pdo,'pay_schedule',$this->sourceGame());
        $this->sourceInsert($pdo,'pay_analyst_pick',$this->sourcePick(['game_id'=>'G001']));
        $out=\CutoverSnapshotExport::read($pdo);self::assertSame('G001',$out['picks'][0]['pick_game_code']);self::assertSame(8100,$out['picks'][0]['game_id']);self::assertSame(17,$out['games'][0]['game_number']);
    }

}
