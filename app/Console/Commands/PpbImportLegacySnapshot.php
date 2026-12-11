<?php
namespace App\Console\Commands;

use App\Services\Ppb\LegacySnapshot\SnapshotRefresh;
use Illuminate\Console\Command;
use Throwable;

class PpbImportLegacySnapshot extends Command
{
    protected $signature = 'ppb:import-legacy-snapshot {dir} {--apply} {--backup-receipt=} {--confirm-v2-backup} {--update-changed-videos}';
    protected $description = 'Preview legacy snapshot refresh; --apply requires a verified private V2 backup receipt';

    public function handle(SnapshotRefresh $refresh): int
    {
        try {
            $result = $refresh->run($this->argument('dir'), (bool) $this->option('apply'), $this->option('backup-receipt'), (bool) $this->option('confirm-v2-backup'), (bool) $this->option('update-changed-videos'));
            $this->line(json_encode(['mode' => $this->option('apply') ? 'apply' : 'dry-run'] + $result, JSON_THROW_ON_ERROR));
            return self::SUCCESS;
        } catch (Throwable $error) {
            // SQL/path/parser errors can contain manuscript text or private names: never print/log the exception.
            $code = preg_match('/^V2_[A-Z_]+$/D', $error->getMessage()) ? $error->getMessage() : 'V2_SNAPSHOT_VALIDATION_OR_IMPORT_FAILED';
            $this->error($code);
            return self::FAILURE;
        }
    }
}
