<?php
namespace App\Console\Commands;
use App\Services\Ppb\Schedule\OfficialScheduleSync;
use Illuminate\Console\Command;
class PpbSyncOfficialSchedule extends Command
{
    protected $signature='ppb:sync-official-schedule {--preview : 只預覽，不寫入} {--approve= : 已審核的 plan sha256}';
    protected $description='Preview or apply the guarded V2 official schedule snapshot';
    public function handle(OfficialScheduleSync $sync):int
    {
        $r=$sync->run((bool)$this->option('preview'),$this->option('approve'));$fields=['result'=>$r['result'],'udt'=>$r['udt'],'digest'=>$r['digest']]+$r['counts'];$this->line(json_encode($fields,JSON_THROW_ON_ERROR));return $r['exit'];
    }
}
