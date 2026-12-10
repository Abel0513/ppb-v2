<?php
namespace Tests\Feature;
use App\Services\Ppb\Schedule\{OfficialSchedulePlanner,FixtureIdentity};
use Tests\Support\ScheduleSyncFixture;
use Tests\TestCase;
class OfficialSchedulePlannerTest extends TestCase
{
    use ScheduleSyncFixture;
    private function plan(array $official,array $existing,?array $previous=null):array{return (new OfficialSchedulePlanner)->plan($official,$existing,'2026-12-10 10:00:00',$previous);}
    public static function offsets():array{return [[5],[6],[8]];}
    #[\PHPUnit\Framework\Attributes\DataProvider('offsets')]
    public function test_first_only_unique_offset_candidate_updates_without_replacing_id(int $hours):void
    {
        $official=$this->row('2026-12-10 16:00:00');$old=$this->row('2026-12-10 '.sprintf('%02d',16-$hours).':00:00')+['id'=>9];$p=$this->plan([$official],[$old]);self::assertSame([['id'=>9,'row'=>$official]],$p['update']);self::assertSame([],$p['delete']);self::assertSame([],$p['insert']);
    }
    public function test_exact_beats_offset_and_smallest_id_wins_regardless_of_input_order():void
    {
        $r=$this->row('2026-12-10 16:00:00');$p=$this->plan([$r],[$r+['id'=>7],$this->row('2026-12-10 10:00:00')+['id'=>1],$r+['id'=>4]]);self::assertSame([],$p['update']);self::assertSame([1,7],array_column($p['delete'],'id'));self::assertSame(['matched_variant','matched_variant'],array_column($p['delete'],'reason'));
    }
    public function test_multiple_offset_targets_are_unmatched_and_unrelated_rows_are_retained():void
    {
        $r=$this->row('2026-12-10 16:00:00');$old=$this->row('2026-12-10 10:00:00')+['id'=>1];$p=$this->plan([$r,$this->row('2026-12-10 18:00:00')],[$old,$this->row('2026-12-10 11:00:00',['away'=>'Other'])+['id'=>2]]);self::assertSame([1,2],$p['unmatched']);self::assertCount(2,$p['insert']);self::assertSame([],$p['delete']);
    }
    public function test_previous_verified_future_is_removed_started_is_retained_and_past_expires():void
    {
        $started=$this->row('2026-12-10 09:00:00');$future=$this->row('2026-12-10 11:00:00');$expired=$this->row('2026-12-09 12:00:00');
        $p=$this->plan([$this->row('2026-12-11 12:00:00')],[$future+['id'=>1],$started+['id'=>2],$started+['id'=>3],$expired+['id'=>4]],[FixtureIdentity::key($started),FixtureIdentity::key($future)]);
        self::assertSame([2],array_column($p['retained'],'id'));self::assertSame(['previously_verified_no_longer_listed','matched_variant','expired'],array_column($p['delete'],'reason'));self::assertSame(1,(new OfficialSchedulePlanner)->counts($p)['previous_removed']);self::assertContains(FixtureIdentity::key($started),$p['verified_keys']);
    }
    public function test_protected_rows_are_never_modified_or_removed_even_when_expired_or_offset():void
    {
        $o=$this->row('2026-12-10 16:00:00');$p=$this->plan([$o],[$this->row('2026-12-09 10:00:00')+['id'=>1,'protected'=>true],$this->row('2026-12-10 10:00:00')+['id'=>2,'protected'=>true],$o+['id'=>3]]);self::assertSame([1,2],$p['protected_kept']);self::assertSame([],$p['update']);self::assertCount(1,$p['insert']);self::assertSame([3],array_column($p['delete'],'id'));
        $p=$this->plan([$o],[$o+['id'=>1,'protected'=>true],$o+['id'=>2,'protected'=>true]]);self::assertSame([1,2],$p['protected_kept']);self::assertSame([],$p['insert']);self::assertSame([],$p['delete']);
    }
    public function test_null_time_and_invalid_text_are_unmatched_not_deleted():void
    {
        $p=$this->plan([$this->row()],[$this->row('2026-12-10 12:00:00',['game_time'=>null])+['id'=>1],$this->row('2026-12-10 12:00:00',['league'=>''])+['id'=>2]]);self::assertSame([1,2],$p['unmatched']);self::assertSame([],$p['delete']);
    }
}
