<?php
namespace App\Services\Ppb\LegacySnapshot;

use Illuminate\Database\{ConnectionInterface, SQLiteConnection};
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;

/** CLI-only. Dry runs never issue writes (including rollback writes) to the V2 connection. */
final class SnapshotRefresh
{
    private const TABLES = ['ppb_schedule_scopes','ppb_games','ppb_assignments','ppb_submissions',
        'ppb_legacy_pick_contents','ppb_evaluation_videos','ppb_sport_fixtures','ppb_analysts','ppb_legacy_analyst_profiles','ppb_schedule_events'];

    public function run(string $directory, bool $apply = false, ?string $receipt = null, bool $confirmed = false, bool $updateChangedVideos = false, bool $importExpertIds = false, bool $confirmExpertIds = false, bool $importAttendance = false, bool $confirmAttendance = false, bool $full = false): array
    {
        if ($full && (!$importExpertIds || !$importAttendance)) throw new RuntimeException('V2_FULL_OPTIONS_REQUIRED');
        if($apply&&$importAttendance&&!$confirmAttendance)throw new RuntimeException('V2_ATTENDANCE_CONFIRM_REQUIRED');
        if($confirmExpertIds&&!$importExpertIds)throw new RuntimeException('V2_EXPERT_ID_OPTION_REQUIRED');
        if($apply&&$importExpertIds&&!$confirmExpertIds)throw new RuntimeException('V2_EXPERT_ID_CONFIRMATION_REQUIRED');
        $source = DB::connection();
        if($importExpertIds&&!$source->getSchemaBuilder()->hasTable('ppb_game_expert_publications'))throw new RuntimeException('V2_EXPERT_ID_SCHEMA_REQUIRED');
        if ($apply) {
            if (!$confirmed || !$receipt) throw new RuntimeException('V2_BACKUP_CONFIRMATION_REQUIRED');
            $this->verifyBackup($source, $receipt);
            return (new SnapshotImporter($source, $updateChangedVideos, $importExpertIds, $importAttendance, $full))->importSnapshot($directory);
        }
        // Explicit ephemeral connection: never change Laravel's default connection, never create a disk DB.
        $memory = new SQLiteConnection(new PDO('sqlite::memory:'));
        foreach ([...self::TABLES,...($full?['ppb_legacy_analyst_links','ppb_evaluations','ppb_evaluation_ratings']:[]),...($importExpertIds?['ppb_game_expert_publications']:[]),...($importAttendance?['ppb_evaluation_attendance','ppb_attendance_deletions']:[])] as $table) {
            $columns = $source->getSchemaBuilder()->getColumns($table);
            if (!$columns && $table === 'ppb_legacy_analyst_profiles') continue;
            if (!$columns) throw new RuntimeException('V2_SNAPSHOT_SCHEMA_MISSING');
            // Only full cutover needs profile LINE metadata. No credentials or formal bindings.
            if ($table === 'ppb_analysts') {
                $columns = array_values(array_filter($columns, fn ($c) => in_array($c['name'], ['id','name','display_name','line_name','user_type','updated_at','created_at',...($full?SnapshotHistory::FIELDS:[])], true)));
            }
            $names = array_column($columns, 'name');
            $definitions = [];
            foreach ($columns as $column) {
                $name = $column['name'];
                $type = preg_match('/int|bool/i', $column['type_name']) ? 'INTEGER' : 'TEXT';
                $definition = '"'.$name.'" '.($name === 'id' ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : $type);
                if ($name !== 'id' && $column['default'] !== null) {
                    $default = $column['default'];
                    // Only literal defaults; do not execute dialect-specific SQL in the preview.
                    if (is_numeric($default)) $definition .= ' DEFAULT '.$default;
                    elseif (preg_match("/^'(.*)'$/s", $default, $match)) $definition .= ' DEFAULT '.$memory->getPdo()->quote(str_replace("''", "'", $match[1]));
                }
                $definitions[] = $definition;
            }
            $memory->statement('CREATE TABLE "'.$table.'" ('.implode(',', $definitions).')');
            // Preserve every applicable primary/unique key, not just the schedule scope key.
            foreach ($source->getSchemaBuilder()->getIndexes($table) as $i => $index) {
                if (!$index['unique']) continue;
                if (array_diff($index['columns'], $names)) {
                    // Excluded analyst credentials are never written by this importer.
                    if ($table === 'ppb_analysts' && !in_array('line_name', $index['columns'], true)) continue;
                    throw new RuntimeException('V2_SNAPSHOT_UNIQUE_INDEX_UNSUPPORTED');
                }
                if (!$index['columns']) throw new RuntimeException('V2_SNAPSHOT_UNIQUE_INDEX_UNSUPPORTED');
                $quote = fn ($name) => '"'.str_replace('"', '""', $name).'"';
                $memory->statement('CREATE UNIQUE INDEX '.$quote($table.'_preview_'.$i).' ON '.$quote($table)
                    .' ('.implode(',', array_map($quote, $index['columns'])).')');
            }
            $batch = [];
            $query = $source->table($table)->select($names);
            if ($table === 'ppb_schedule_events') $query->whereIn('event', ['manuscript.legacy_removed','snapshot.video_link','attendance_deleted']);
            foreach ($query->cursor() as $row) {
                $batch[] = (array) $row;
                if (count($batch) >= 100) { $memory->table($table)->insert($batch); $batch = []; }
            }
            if ($batch) $memory->table($table)->insert($batch);
        }

        return (new SnapshotImporter($memory, $updateChangedVideos, $importExpertIds, $importAttendance, $full))->importSnapshot($directory);
    }

    private function verifyBackup(ConnectionInterface $db, string $path): void
    {
        // Same private receipt fields and one-hour freshness boundary as ops/deploy/isolation/lifecycle.py:165-172.
        if (!is_file($path) || is_link($path) || (fileperms($path) & 0077)) throw new RuntimeException('V2_BACKUP_RECEIPT_INVALID');
        $deployed = (string) ($_SERVER['PPB_V2_RELEASE_COMMIT'] ?? $_ENV['PPB_V2_RELEASE_COMMIT'] ?? getenv('PPB_V2_RELEASE_COMMIT'));
        if (!preg_match('/^[a-f0-9]{40}$/D', $deployed)) throw new RuntimeException('V2_DEPLOYED_COMMIT_REQUIRED');
        $receipt = json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $file = $receipt['file'] ?? '';
        if (!is_string($file) || $file === '' || basename($file) !== $file) throw new RuntimeException('V2_BACKUP_RECEIPT_INVALID');
        $backup = dirname($path).'/'.$file;
        if (!is_file($backup) || is_link($backup) || filesize($backup) === 0 || (fileperms($backup) & 0077)
            || ($receipt['database'] ?? null) !== $db->getDatabaseName()
            || ($receipt['commit'] ?? null) !== $deployed
            || !is_numeric($receipt['created_at'] ?? null)
            || time() - $receipt['created_at'] < 0 || time() - $receipt['created_at'] > 3600
            || !hash_equals((string) ($receipt['sha256'] ?? ''), hash_file('sha256', $backup))) {
            throw new RuntimeException('V2_BACKUP_RECEIPT_INVALID');
        }
    }
}
