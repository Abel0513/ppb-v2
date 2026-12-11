<?php
/** 2026-12-12 05:10 owner-verified pay schema. Standalone SELECT-only exporter. */
declare(strict_types=1);

final class CutoverSnapshotExport
{
    public const START = '2026-07-01 00:00:00';
    /** Schema evidence is not evidence for deriving these normalized fields. Never invent defaults. */
    public const UNVERIFIED = [
        'games' => ['league','away','home','prediction','cancelled','has_long'],
        'picks' => ['kind','slot','recommend','analysis','long_url'],
        'videos' => ['month','sport_tag'],
        'analysts' => ['inclusion_scope'],
        'analyst_line_names' => ['inclusion_scope'],
    ];

    public static function queries(): array
    {
        // No upper bound: owner decision includes all already-scheduled future games.
        return [
            'games' => 'SELECT id, game_type, game_id AS game_number, recommended_time, lottery_no, matchup, play_type, play_value, market_type, reviewer AS reviewer_id FROM pay_schedule WHERE recommended_time >= :start ORDER BY id',
            'picks' => 'SELECT p.id, p.gid AS game_id, p.analyst_name AS analyst_id, p.is_substitute, p.is_win FROM pay_analyst_pick p INNER JOIN pay_schedule s ON s.id = p.gid WHERE s.recommended_time >= :start ORDER BY p.id',
            'analysts' => 'SELECT id, analyst_name AS name FROM pay_analyst_profiles ORDER BY id',
            'fixtures' => 'SELECT id, game_time, sport, league, away, home FROM pay_sport_schedule ORDER BY id',
            'videos' => 'SELECT id, schedule_date AS date, schedule_week AS week_label, host_name AS host, guest_1_name AS guest1, guest_2_name AS guest2, guest_3_name AS guest3, editor_name AS editor FROM pay_video_schedule ORDER BY id',
            'analyst_line_names' => 'SELECT id AS legacy_analyst_id, line_name FROM pay_analyst_profiles ORDER BY id',
        ];
    }

    public static function query(string $sql): void
    {
        // Only the built-in, source-reviewed SELECTs are executable; no caller SQL or contract file.
        if (!in_array($sql, self::queries(), true)) throw new RuntimeException('EXPORT_SELECT_NOT_BUILT_IN');
    }

    public static function read(PDO $pdo): array
    {
        $data = [];
        foreach (self::queries() as $name => $sql) {
            self::query($sql);
            $statement = $pdo->prepare($sql);
            $statement->execute(str_contains($sql, ':start') ? ['start' => self::START] : []);
            $data[$name] = self::normalizeRows($name, $statement->fetchAll(PDO::FETCH_ASSOC));
        }
        return $data;
    }

    public static function export(PDO $pdo, string $directory): array
    {
        $data = self::read($pdo);
        $missing = [];
        foreach (self::UNVERIFIED as $name => $fields) {
            if ($data[$name]) foreach ($fields as $field) $missing[] = $name.'.'.$field;
        }
        // Field identifiers only, never values, names, LINE IDs, query text or PDO exception details.
        if ($missing) throw new RuntimeException('EXPORT_UNVERIFIED_FIELDS:'.implode(',', $missing));
        return self::writeSnapshot($data, $directory);
    }

    /** Serialize already-projected rows; CLI always runs the unresolved-field/scope gate first. */
    public static function writeSnapshot(array $data, string $directory): array
    {
        if (file_exists($directory) || !mkdir($directory, 0700, true)) throw new RuntimeException('EXPORT_REQUIRES_NEW_PRIVATE_DIRECTORY');
        $manifest = [];
        try {
            foreach ($data as $name => &$rows) {
                $rows = self::normalizeRows($name, $rows);
                $ids = [];
                foreach ($rows as &$row) {
                    $id = $row['id'] ?? $row['legacy_analyst_id'];
                    if (isset($ids[$id])) throw new RuntimeException('EXPORT_DUPLICATE_SOURCE_ID');
                    $ids[$id] = true;
                }
                unset($row);
                $bytes = json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n";
                self::write($directory.'/'.$name.'.json', $bytes);
                $manifest[$name.'.json'] = ['rows' => count($rows), 'sha256' => hash('sha256', $bytes)];
            }
            unset($rows);
            self::write($directory.'/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
            return array_map(fn ($entry) => $entry['rows'], $manifest);
        } catch (Throwable $error) {
            if (is_file($directory.'/manifest.json')) unlink($directory.'/manifest.json');
            throw $error;
        }
    }

    /** Match the frozen 11/26 JSON types, independent of PDO numeric-string settings. */
    public static function normalizeRows(string $name, array $rows): array
    {
        $integers = ['id','legacy_analyst_id','game_id','game_type','game_number','play_type','market_type',
            'reviewer_id','slot','analyst_id','is_substitute','is_win','is_bonus','is_long'];
        foreach ($rows as &$row) {
            foreach ($integers as $field) {
                if (!array_key_exists($field, $row) || $row[$field] === null) continue;
                $value = $row[$field];
                if ((!is_int($value) && !is_string($value)) || !preg_match('/^[0-9]+$/D', (string) $value)) {
                    throw new RuntimeException('EXPORT_INTEGER_INVALID');
                }
                // Prevent saturation/rounding while allowing zero-padded source numbers.
                $digits = ltrim((string) $value, '0');
                $digits = $digits === '' ? '0' : $digits;
                if ((string) (int) $digits !== $digits) throw new RuntimeException('EXPORT_INTEGER_INVALID');
                $row[$field] = (int) $digits;
            }
            foreach (['cancelled','has_long'] as $field) {
                if (!array_key_exists($field, $row)) continue;
                if (!in_array($row[$field], [false,true,0,1,'0','1'], true)) throw new RuntimeException('EXPORT_BOOLEAN_INVALID');
                $row[$field] = (bool) $row[$field];
            }
            // lottery_no/play_value and manuscript strings deliberately remain strings (e.g. 0123).
            if ($name === 'videos' && array_key_exists('date', $row)) {
                $value = $row['date'];
                if (!is_string($value)) throw new RuntimeException('EXPORT_VIDEO_DATE_INVALID');
                $format = strlen($value) === 10 ? 'Y-m-d' : 'Y-m-d H:i:s';
                $date = DateTimeImmutable::createFromFormat('!'.$format, $value, new DateTimeZone('Asia/Taipei'));
                if (!$date || $date->format($format) !== $value) throw new RuntimeException('EXPORT_VIDEO_DATE_INVALID');
                $row['date'] = $date->format('Y-m-d');
            }
        }
        unset($row);
        return $rows;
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
        if ($argc !== 2) throw new RuntimeException('EXPORT_USAGE_OUTPUT_DIRECTORY');
        $dsn = getenv('PPB_LEGACY_EXPORT_DSN') ?: '';
        // The owner confirmed database pay. DSN stays in environment, never stdout/argv/log.
        if (!str_starts_with($dsn, 'mysql:') || !preg_match('/(?:^|;)dbname=pay(?:;|$)/', substr($dsn, 6))) throw new RuntimeException('EXPORT_DATABASE_NOT_VERIFIED');
        $pdo = new PDO($dsn, getenv('PPB_LEGACY_EXPORT_USER') ?: '', getenv('PPB_LEGACY_EXPORT_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
        echo json_encode(['rows' => CutoverSnapshotExport::export($pdo, $argv[1])], JSON_THROW_ON_ERROR).PHP_EOL;
    } catch (Throwable $error) {
        $message = $error->getMessage();
        fwrite(STDERR, str_starts_with($message, 'EXPORT_UNVERIFIED_FIELDS:') ? $message."\n" : "EXPORT_FAILED_VERIFY_READONLY_ACCESS\n");
        exit(1);
    }
}
