<?php
/** Standalone operator tool; no Laravel boot, no credentials in argv/output, no SQL writes. */
declare(strict_types=1);

final class CutoverSnapshotExport
{
    public const FIELDS = [
        'games' => ['id','game_type','game_number','recommended_time','lottery_no','matchup','league','away','home','prediction','play_type','play_value','market_type','reviewer_id','cancelled','has_long'],
        'picks' => ['id','game_id','kind','slot','analyst_id','is_substitute','is_win','recommend','analysis','long_url'],
        'analysts' => ['id','name'],
        'fixtures' => ['id','game_time','sport','league','away','home'],
        'videos' => ['id','month','date','week_label','sport_tag','host','guest1','guest2','guest3','editor'],
        'analyst_line_names' => ['legacy_analyst_id','line_name'],
    ];
    private const INTS = ['id','game_id','game_type','game_number','play_type','market_type','reviewer_id','slot','analyst_id','is_substitute','is_win','legacy_analyst_id'];

    public static function query(string $sql): void
    {
        // A reviewed SELECT contract, not arbitrary SQL. Disallow statement separators/comments, output files,
        // locking, subcommands and functions with server/file side effects. Only this function's SQL reaches PDO.
        if (!preg_match('/^SELECT\s/i', $sql) || preg_match('/;|--|\/\*|#|\\x00|\b(?:INSERT|UPDATE|DELETE|REPLACE|CREATE|ALTER|DROP|TRUNCATE|SET|CALL|EXECUTE|GRANT|REVOKE|INTO|OUTFILE|DUMPFILE|LOCK|FOR|SLEEP|BENCHMARK|LOAD_FILE|GET_LOCK|RELEASE_LOCK|SYS_EXEC)\b/i', $sql)) {
            throw new RuntimeException('EXPORT_SELECT_ONLY');
        }
        preg_match_all('/\b([A-Za-z_][A-Za-z0-9_]*)\s*\(/', $sql, $functions);
        foreach ($functions[1] as $function) {
            if (!in_array(strtoupper($function), ['TRIM','COALESCE','IFNULL','DATE','DATE_FORMAT','CONCAT','CAST','COUNT','MIN','MAX','IN'], true)) throw new RuntimeException('EXPORT_FUNCTION_NOT_REVIEWED');
        }
    }

    public static function export(PDO $pdo, array $contract, string $directory, string $end): array
    {
        // Owner authorizes July floor. Exact legacy table/field/slot projections must be supplied with source evidence,
        // because 000015 contains normalized JSON, not the original ThinkPHP exporter or schema contract.
        if (($contract['reviewed'] ?? false) !== true || ($contract['start'] ?? null) !== '2026-07-01 00:00:00'
            || empty($contract['evidence']['getAnalystList']) || empty($contract['evidence']['shiftPublic'])
            || empty($contract['evidence']['getAvailableMonths'])) throw new RuntimeException('EXPORT_VERIFIED_SOURCE_CONTRACT_REQUIRED');
        foreach (['games','picks','analysts','fixtures','videos'] as $name) {
            if (!isset($contract['queries'][$name])) throw new RuntimeException('EXPORT_QUERY_MISSING');
        }
        foreach ($contract['queries'] as $name => $sql) {
            if (!isset(self::FIELDS[$name]) || !is_string($sql)) throw new RuntimeException('EXPORT_QUERY_NOT_ALLOWED');
            self::query($sql);
        }
        if (file_exists($directory) || !mkdir($directory, 0700, true)) throw new RuntimeException('EXPORT_REQUIRES_NEW_PRIVATE_DIRECTORY');
        $manifest = [];
        try {
            foreach ($contract['queries'] as $name => $sql) {
                $statement = $pdo->prepare($sql);
                $params = [];
                foreach (['start' => $contract['start'], 'end' => $end] as $key => $value) {
                    if (preg_match('/:'.$key.'\b/', $sql)) $params[$key] = $value;
                }
                // Every source DB statement is a SELECT; no SET, BEGIN, session changes, DDL or temporary tables.
                $statement->execute($params);
                $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
                $ids = [];
                foreach ($rows as &$row) {
                    if (array_diff(array_keys($row), self::FIELDS[$name]) || array_diff(self::FIELDS[$name], array_keys($row))) throw new RuntimeException('EXPORT_COLUMN_CONTRACT_MISMATCH');
                    foreach ($row as $key => &$value) {
                        if (in_array($key, self::INTS, true) && $value !== null) {
                            if (!preg_match('/^[0-9]+$/D', (string) $value)) throw new RuntimeException('EXPORT_INTEGER_INVALID');
                            $value = (int) $value;
                        }
                        if (in_array($key, ['cancelled','has_long'], true)) {
                            if (!in_array($value, [0,1,'0','1',false,true], true)) throw new RuntimeException('EXPORT_BOOLEAN_INVALID');
                            $value = (bool) $value;
                        }
                    }
                    unset($value);
                    $id = $row[$name === 'analyst_line_names' ? 'legacy_analyst_id' : 'id'];
                    if (isset($ids[$id])) throw new RuntimeException('EXPORT_DUPLICATE_SOURCE_ID');
                    $ids[$id] = true;
                    if ($name === 'games' && ($row['recommended_time'] < $contract['start'] || $row['recommended_time'] > $end)) throw new RuntimeException('EXPORT_DATE_OUTSIDE_SCOPE');
                }
                unset($row);
                $bytes = json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n";
                self::write($directory.'/'.$name.'.json', $bytes);
                $manifest[$name.'.json'] = ['rows' => count($rows), 'sha256' => hash('sha256', $bytes)];
            }
            self::write($directory.'/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
            self::write($directory.'/source-evidence.json', json_encode(['start' => $contract['start'], 'end' => $end, 'timezone' => 'Asia/Taipei',
                'contract_sha256' => hash('sha256', json_encode($contract, JSON_THROW_ON_ERROR)), 'evidence' => $contract['evidence'],
                'consistency' => 'SELECT-only; operator must freeze source writes during export'], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
            return array_map(fn ($entry) => $entry['rows'], $manifest);
        } catch (Throwable $error) {
            // Never leave a usable manifest for a partial export. Directory remains private for operator cleanup.
            if (is_file($directory.'/manifest.json')) unlink($directory.'/manifest.json');
            throw $error;
        }
    }

    private static function write(string $path, string $bytes): void
    {
        $handle = fopen($path, 'x');
        if (!$handle) throw new RuntimeException('EXPORT_PRIVATE_WRITE_FAILED');
        chmod($path, 0600);
        try { if (fwrite($handle, $bytes) !== strlen($bytes)) throw new RuntimeException('EXPORT_PRIVATE_WRITE_FAILED'); }
        finally { fclose($handle); }
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    umask(0077);
    try {
        if ($argc !== 3) throw new RuntimeException('EXPORT_USAGE_CONTRACT_JSON_OUTPUT_DIRECTORY');
        $contract = json_decode(file_get_contents($argv[1]), true, 512, JSON_THROW_ON_ERROR);
        // Read-only, SELECT-only DB user must be provisioned separately; this tool never changes grants.
        $dsn = getenv('PPB_LEGACY_EXPORT_DSN') ?: '';
        if (!str_starts_with($dsn, 'mysql:')) throw new RuntimeException('EXPORT_MYSQL_DSN_REQUIRED');
        $pdo = new PDO($dsn, getenv('PPB_LEGACY_EXPORT_USER') ?: '', getenv('PPB_LEGACY_EXPORT_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
        $end = (new DateTimeImmutable('now', new DateTimeZone('Asia/Taipei')))->format('Y-m-d H:i:s');
        echo json_encode(['rows' => CutoverSnapshotExport::export($pdo, $contract, $argv[2], $end)], JSON_THROW_ON_ERROR).PHP_EOL;
    } catch (Throwable $error) {
        // SQL exceptions may include connection credentials, private SQL or manuscript text.
        fwrite(STDERR, "EXPORT_FAILED_VERIFY_PRIVATE_CONTRACT_AND_READONLY_ACCESS\n");
        exit(1);
    }
}
