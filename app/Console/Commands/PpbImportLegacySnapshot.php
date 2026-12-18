<?php
namespace App\Console\Commands;

use App\Services\Ppb\LegacySnapshot\{SnapshotRefresh,ExpertIdentityConflict};
use Illuminate\Console\Command;
use Throwable;

class PpbImportLegacySnapshot extends Command
{
    protected $signature = 'ppb:import-legacy-snapshot {dir} {--full-history} {--apply} {--backup-receipt=} {--confirm-v2-backup} {--update-changed-videos} {--import-expert-ids : 預覽／匯入舊 schedule Expert ID（預設不執行此步驟）} {--import-attendance} {--confirm-attendance} {--confirm-expert-ids : 明確確認寫入 Expert ID；仍須 --apply 與既有備份閘門}';
    protected $description = 'Preview legacy snapshot refresh; --apply requires a verified private V2 backup receipt';

    public function handle(SnapshotRefresh $refresh): int
    {
        try {
            $result = $refresh->run($this->argument('dir'), (bool) $this->option('apply'), $this->option('backup-receipt'), (bool) $this->option('confirm-v2-backup'), (bool) $this->option('update-changed-videos'), (bool) $this->option('import-expert-ids'), (bool) $this->option('confirm-expert-ids'), (bool)$this->option('import-attendance'), (bool)$this->option('confirm-attendance'), (bool)$this->option('full-history'));
            $this->line(json_encode(['mode' => $this->option('apply') ? 'apply' : 'dry-run'] + $result, JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        } catch (\App\Services\Ppb\LegacySnapshot\SnapshotAttendanceConflict $error) {
            $this->line(json_encode(['mode'=>$this->option('apply')?'apply':'dry-run','status'=>'blocked','code'=>'V2_ATTENDANCE_DUPLICATES','counts'=>$error->counts]));return self::FAILURE;
        } catch (ExpertIdentityConflict $error) {
            $this->line(json_encode(['mode'=>$this->option('apply')?'apply':'dry-run','status'=>'blocked','planned_writes'=>0,'code'=>'V2_EXPERT_ID_IMPORT_CONFLICT','expert_identity_conflicts'=>$error->conflicts],JSON_THROW_ON_ERROR));
            return self::FAILURE;
        } catch (Throwable $error) {
            // SQL/path/parser errors can contain manuscript text or private names: never print/log the exception.
            $code = preg_match('/^V2_[A-Z_]+$/D', $error->getMessage()) ? $error->getMessage() : 'V2_SNAPSHOT_VALIDATION_OR_IMPORT_FAILED';
            $this->error($code);
            return self::FAILURE;
        }
    }
}
