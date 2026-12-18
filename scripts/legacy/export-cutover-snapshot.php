<?php
/** 2026-12-12 05:10 owner-verified pay schema. Standalone SELECT-only exporter. */
declare(strict_types=1);

final class CutoverSnapshotExport
{
    public const START = '2026-07-01 00:00:00';
    public const DEFAULT_VIDEOS_FROM = '2026-07';
    public const DEFAULT_ACCEPT_MATCHUP_SPLIT = [459]; // Owner-confirmed doubles matchup.
    public const UNVERIFIED = [];

    public static function options(array $arguments): array
    {
        $directory = null; $accept = []; $from = self::DEFAULT_VIDEOS_FROM;
        foreach ($arguments as $argument) {
            if (str_starts_with($argument, '--accept-matchup-split=')) {
                $value = substr($argument, strlen('--accept-matchup-split='));
                if (!preg_match('/^[1-9][0-9]*(?:,[1-9][0-9]*)*$/D', $value)) throw new RuntimeException('EXPORT_ACCEPT_IDS_INVALID');
                $accept = array_map(fn ($id) => self::normalizeRows('options', [['id'=>$id]])[0]['id'], explode(',', $value));
            } elseif (str_starts_with($argument, '--videos-from=')) $from = substr($argument, strlen('--videos-from='));
            elseif (!str_starts_with($argument, '-') && $directory === null) $directory = $argument;
            else throw new RuntimeException('EXPORT_USAGE_OUTPUT_DIRECTORY');
        }
        if ($directory === null) throw new RuntimeException('EXPORT_USAGE_OUTPUT_DIRECTORY');
        self::validateMonth($from);
        return [$directory, array_values(array_unique([...self::DEFAULT_ACCEPT_MATCHUP_SPLIT, ...$accept])), $from];
    }

    public static function queries(?string $videosFrom = null): array
    {
        $videosFrom ??= self::DEFAULT_VIDEOS_FROM;
        self::validateMonth($videosFrom);
        return [
            // ADM:800-808 (EXISTS), 1722-1792 (physical deletion, no cancelled column).
            'attendance' => 'SELECT a.id, a.gid, a.uid, a.attendance_status FROM pay_attendance_record a INNER JOIN pay_schedule s ON s.id=a.gid WHERE s.recommended_time >= :start ORDER BY a.id',
            'analyst_public_ids' => 'SELECT id FROM pay_analyst_profiles ORDER BY id',
            'games' => 'SELECT s.id, s.expert_id, s.game_type, s.game_id AS game_number, s.recommended_time, s.lottery_no, s.matchup, s.play_type, s.play_value, s.market_type, s.reviewer AS reviewer_id, s.fixture_snapshot, EXISTS (SELECT 1 FROM pay_analyst_pick l WHERE l.gid = s.id AND l.is_long = 1) AS has_long FROM pay_schedule s WHERE s.recommended_time >= :start ORDER BY s.id',
            // ADM shift:252/287/313-314, shiftPublic:1159/1189/1214; owner-verified explicit id order.
            'picks' => "SELECT p.id, p.gid AS game_id, p.game_id AS pick_game_code, p.analyst_name AS analyst_id, p.is_substitute, p.is_win, p.is_bonus, p.is_long, p.recommend_pick, p.short_analysis, CASE WHEN p.is_long = 1 THEN 'long' WHEN p.is_bonus = 1 THEN 'bonus' ELSE 'short' END AS kind FROM pay_analyst_pick p INNER JOIN pay_schedule s ON s.id = p.gid WHERE s.recommended_time >= :start ORDER BY p.game_id, p.id",
            // ADM:37-41 + 53-57; union of normal and bonus analyst cohorts.
            'analysts' => 'SELECT id, analyst_name AS name FROM pay_analyst_profiles WHERE user_type IN (0,1,2) ORDER BY id',
            'fixtures' => 'SELECT id, game_time, sport, league, away, home FROM pay_sport_schedule ORDER BY id',
            // ADM:1813; videoschedule.tpl:417-418. Owner-selected July floor, explicitly overridable.
            'videos' => "SELECT id, DATE_FORMAT(schedule_date,'%Y-%m') AS month, schedule_date AS date, schedule_week AS week_label, TRIM(matchup) AS sport_tag, host_name AS host, guest_1_name AS guest1, guest_2_name AS guest2, guest_3_name AS guest3, editor_name AS editor FROM pay_video_schedule".($videosFrom === null ? '' : ' WHERE schedule_date >= :videos_start').' ORDER BY id',
            // ADM:3150-3152/3309-3311; AnalystRating:1152-1154; AnalystPerformance:58-61.
            'analyst_line_names' => 'SELECT id AS legacy_analyst_id, line_name FROM pay_analyst_profiles WHERE user_type IN (0,1) ORDER BY id',
        ];
    }

    /** Full cutover is explicitly selected because this bundle contains private LINE identifiers. */
    public static function fullQueries(): array
    {
        $queries = self::queries();
        $queries['attendance'] = 'SELECT id,gid,uid,attendance_status FROM pay_attendance_record ORDER BY id';
        $queries['games'] = str_replace(' WHERE s.recommended_time >= :start', '', $queries['games']);
        $queries['picks'] = str_replace(' INNER JOIN pay_schedule s ON s.id = p.gid WHERE s.recommended_time >= :start', '', $queries['picks']);
        $queries['videos'] = str_replace(' WHERE schedule_date >= :videos_start', '', $queries['videos']);
        $queries['analysts'] = 'SELECT id, analyst_name AS name FROM pay_analyst_profiles ORDER BY id';
        $queries['profiles'] = 'SELECT id,user_type,author_id,wp_photo,rating_level,analyst_level,background,color,sort_id,line_id,line_name FROM pay_analyst_profiles ORDER BY id';
        $queries['evaluations'] = 'SELECT id,analyst_id,eval_month,score_delivery_time,score_compliance,score_professionalism,score_interaction_w1,score_interaction_w2,score_interaction_w3,score_interaction_w4,score_interaction_w5,score_interaction_avg,score_interaction_feedback,score_initiative,score_winrate_bonus,score_extra_adjustment,updated_at FROM pay_analyst_monthly_evaluation ORDER BY id';
        $queries['monthly'] = 'SELECT analyst_id,rating_month,rating_level FROM pay_analyst_monthly_rating ORDER BY analyst_id,rating_month';
        $queries['scores'] = 'SELECT id,analyst_name AS analyst_id,recommended_time,score_delivery_time,score_word_count,score_format,score_typos,score_semantic_clarity,score_reference_accuracy,score_logic_consistency,score_language_appropriateness,score_professional_bonus FROM pay_analyst_pick ORDER BY id';
        return $queries;
    }

    public static function query(string $sql): void
    {
        $queries = self::queries();
        $allowed = array_values($queries);
        $allowed = array_merge($allowed, array_values(self::fullQueries()));
        if (!in_array($sql, $allowed, true)) throw new RuntimeException('EXPORT_SELECT_NOT_BUILT_IN');
    }

    private static function validateMonth(?string $month): void
    {
        if ($month !== null && !preg_match('/^[0-9]{4}-(?:0[1-9]|1[0-2])$/D', $month)) throw new RuntimeException('EXPORT_VIDEOS_FROM_INVALID');
    }

    public static function read(PDO $pdo, array $acceptMatchupSplit = [], ?string $videosFrom = null, bool $full = false): array
    {
        $videosFrom ??= self::DEFAULT_VIDEOS_FROM;
        $data = [];
        foreach (($full ? self::fullQueries() : self::queries($videosFrom)) as $name => $sql) {
            self::query($sql);
            $statement = $pdo->prepare($sql);
            $params = str_contains($sql, ':start') ? ['start' => self::START] : [];
            if (str_contains($sql, ':videos_start')) $params['videos_start'] = $videosFrom.'-01 00:00:00';
            $statement->execute($params);
            $rows = self::normalizeRows($name, $statement->fetchAll(PDO::FETCH_ASSOC));
            if ($name === 'monthly') {
                foreach ($rows as &$rating) {
                    if (!is_string($rating['rating_month'])) throw new RuntimeException('EXPORT_MONTH_INVALID');
                    self::validateMonth($rating['rating_month']);
                    $rating['id'] = $rating['analyst_id'] * 1000000 + (int)str_replace('-', '', $rating['rating_month']);
                }
                unset($rating);
            }
            $data[$name] = match ($name) {
                'games' => self::games($rows, $acceptMatchupSplit),
                'picks' => self::picks($rows),
                'analyst_line_names' => array_map(fn ($row) => array_replace($row, ['line_name' => trim((string) $row['line_name'])]), $rows),
                default => $rows,
            };
        }
        return $data;
    }

    public static function prediction(int $type, ?string $value): string
    {
        // shift.tpl:866-876: use the same PHP numeric / substring semantics, never a replacement regex.
        if (!in_array($type, [1,2,3,4,5], true)) throw new RuntimeException('EXPORT_PLAY_TYPE_INVALID');
        $value ??= '';
        if ($type === 1 && is_numeric($value) && $value > 0 && strpos($value, '+') === false) $value = '+'.$value;
        $text = match ($type) {
            4 => '推 '.$value, 5 => $value,
            default => '推 '.['','讓分','不讓分','大小分','特殊玩法'][$type].' '.$value,
        };
        return trim(preg_replace('/\s+/u', ' ', $text));
    }

    public static function games(array $rows, array $accept = []): array
    {
        $accept = array_values(array_unique([...self::DEFAULT_ACCEPT_MATCHUP_SPLIT, ...$accept]));
        $out = []; $ambiguous = [];
        foreach ($rows as $row) {
            $row['matchup'] = trim($row['matchup']);
            if (($row['reviewer_id'] ?? 0) === 0) throw new RuntimeException('EXPORT_UNVERIFIED_EMPTY_VALUE:reviewer');
            $row['prediction'] = self::prediction($row['play_type'] ?? 0, $row['play_value']);
            $row['cancelled'] = false; // ADM:1722-1792 deletes the row, no legacy cancellation state.
            $fixture = json_decode((string) $row['fixture_snapshot'], true);
            if (is_array($fixture) && !array_is_list($fixture) && !array_diff(['league','away','home'], array_keys($fixture))) {
                if (!is_string($fixture['league']) || !is_string($fixture['away']) || !is_string($fixture['home'])) { $ambiguous[] = $row['id']; continue; }
                $parts = array_intersect_key($fixture, array_flip(['league','away','home']));
            } else {
                // Owner-verified parse.py contract, not a legacy controller's inverse parser.
                $halves = explode('@', $row['matchup'], 2);
                $left = preg_split('/\s+/u', trim($halves[0]));
                if (count($halves) === 2 && count($left) === 2) {
                    $parts = ['league' => $left[0], 'away' => $left[1], 'home' => trim($halves[1])];
                } elseif (count($halves) === 2 && in_array($row['id'], $accept, true)
                    && count($left) >= 2) {
                    $split = preg_split('/\s+/u', trim($halves[0]), 2);
                    $parts = ['league' => $split[0], 'away' => $split[1], 'home' => trim($halves[1])];
                } else { $ambiguous[] = $row['id']; continue; }
                if ($parts['league'] === '' || $parts['away'] === '' || $parts['home'] === '') { $ambiguous[] = $row['id']; continue; }
            }
            unset($row['fixture_snapshot']);
            $out[] = $row + $parts;
        }
        if ($ambiguous) throw new RuntimeException('EXPORT_UNVERIFIED_MATCHUP_SPLIT:'.implode(',', $ambiguous));
        return $out;
    }

    public static function picks(array $rows): array
    {
        // ADM shift/shiftPublic keep the input order; owner confirms id ASC within each game/kind.
        usort($rows, fn ($a, $b) => [$a['game_id'], $a['id']] <=> [$b['game_id'], $b['id']]);
        $slots = [];
        foreach ($rows as &$row) {
            if (!in_array($row['is_long'], [0,1], true) || !in_array($row['is_bonus'], [0,1], true)) throw new RuntimeException('EXPORT_PICK_FLAGS_INVALID');
            $kind = $row['is_long'] === 1 ? 'long' : ($row['is_bonus'] === 1 ? 'bonus' : 'short');
            if (isset($row['kind']) && $row['kind'] !== $kind) throw new RuntimeException('EXPORT_PICK_KIND_INVALID');
            if (!in_array($row['is_win'], [null,0,1,2], true)) throw new RuntimeException('EXPORT_IS_WIN_INVALID');
            $row['kind'] = $kind;
            $key = $row['game_id'].':'.$kind;
            $row['slot'] = $slots[$key] = ($slots[$key] ?? 0) + 1;
            $text = static fn ($value) => $value === null || $value === '' ? null : (($clean = trim(str_replace(["\r\n","\r"], "\n", $value))) === '' ? null : $clean);
            $row['recommend'] = $kind === 'long' ? null : $text($row['recommend_pick']);
            $row['analysis'] = $kind === 'long' ? null : $text($row['short_analysis']);
            $url = $kind === 'long' && $row['recommend_pick'] !== null && $row['recommend_pick'] !== '' ? $row['recommend_pick'] : null;
            // ADM:326/1225/1546, shift.tpl:1034-1035. Match the complete trusted authority, not lookalike prefixes.
            if ($url !== null && (!is_string($url) || !preg_match('~^https://(?:www\.)?csdatw\.com(?:/|$|[?#])~D', $url))) throw new RuntimeException('EXPORT_LONG_URL_INVALID');
            $row['long_url'] = $url;
            unset($row['is_bonus'], $row['is_long'], $row['recommend_pick'], $row['short_analysis']);
        }
        unset($row);
        return $rows;
    }

    public static function export(PDO $pdo, string $directory, array $acceptMatchupSplit = [], ?string $videosFrom = null, bool $full = false): array
    {
        $data = self::read($pdo, $acceptMatchupSplit, $videosFrom, $full);
        $missing = [];
        foreach (self::UNVERIFIED as $name => $fields) {
            if ($data[$name]) foreach ($fields as $field) $missing[] = $name.'.'.$field;
        }
        if ($missing) throw new RuntimeException('EXPORT_UNVERIFIED_FIELDS:'.implode(',', $missing));
        return self::writeSnapshot($data, $directory);
    }

    private static function writeSnapshot(array $data, string $directory): array
    {
        // Defense in depth if another internal call path is added later.
        foreach (self::UNVERIFIED as $name => $fields) if ($data[$name] ?? []) {
            throw new RuntimeException('EXPORT_UNVERIFIED_FIELDS:'.$name.'.'.implode(','.$name.'.', $fields));
        }
        if (file_exists($directory) || !mkdir($directory, 0700, true)) throw new RuntimeException('EXPORT_REQUIRES_NEW_PRIVATE_DIRECTORY');
        $manifest = [];
        try {
            foreach ($data as $name => $rows) {
                $rows = self::normalizeRows($name, $rows);
                $ids = [];
                foreach ($rows as $row) {
                    $id = $row['id'] ?? $row['legacy_analyst_id'];
                    if (isset($ids[$id])) throw new RuntimeException('EXPORT_DUPLICATE_SOURCE_ID');
                    $ids[$id] = true;
                }
                $bytes = json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n";
                self::write($directory.'/'.$name.'.json', $bytes);
                $manifest[$name.'.json'] = ['rows' => count($rows), 'sha256' => hash('sha256', $bytes)];
            }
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
        $integers = ['user_type','author_id','wp_photo','rating_level','analyst_level','sort_id','gid','uid','attendance_status','id','legacy_analyst_id','game_id','game_type','game_number','play_type','market_type',
            'reviewer_id','expert_id','slot','analyst_id','is_substitute','is_win','is_bonus','is_long'];
        foreach ($rows as &$row) {
            foreach (['market_type','play_value','lottery_no','expert_id','author_id','wp_photo','rating_level','analyst_level','sort_id'] as $field) if (array_key_exists($field, $row) && $row[$field] === '') $row[$field] = null;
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
        $full = in_array('--full-history', $argv, true);
        [$directory, $accept, $from] = CutoverSnapshotExport::options(array_diff(array_slice($argv, 1), ['--full-history']));
        $dsn = getenv('PPB_LEGACY_EXPORT_DSN') ?: '';
        // The owner confirmed database pay. DSN stays in environment, never stdout/argv/log.
        if (!str_starts_with($dsn, 'mysql:') || !preg_match('/(?:^|;)dbname=pay(?:;|$)/', substr($dsn, 6))) throw new RuntimeException('EXPORT_DATABASE_NOT_VERIFIED');
        $pdo = new PDO($dsn, getenv('PPB_LEGACY_EXPORT_USER') ?: '', getenv('PPB_LEGACY_EXPORT_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        $pdo->beginTransaction();
        $counts = CutoverSnapshotExport::export($pdo, $directory, $accept, $from, $full);
        $pdo->rollBack();
        echo json_encode(['rows' => $counts], JSON_THROW_ON_ERROR).PHP_EOL;
    } catch (Throwable $error) {
        $message = $error->getMessage();
        fwrite(STDERR, (str_starts_with($message, 'EXPORT_UNVERIFIED_FIELDS:') || preg_match('/^EXPORT_UNVERIFIED_MATCHUP_SPLIT:[0-9,]+$/D', $message) || $message === 'EXPORT_UNVERIFIED_EMPTY_VALUE:reviewer') ? $message."\n" : "EXPORT_FAILED_VERIFY_READONLY_ACCESS\n");
        exit(1);
    }
}
