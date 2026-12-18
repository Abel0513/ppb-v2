<?php

namespace App\Services\Ppb\LegacySnapshot;

use App\Services\Ppb\Evaluation\EvaluationSubjects;
use Carbon\CarbonImmutable;

use Illuminate\Database\ConnectionInterface;
use RuntimeException;

/** Extracted from frozen migration 000015; no schema or external-service operations. */
final class SnapshotImporter
{
    public function __construct(private ConnectionInterface $db, private bool $updateChangedVideos = false, private bool $importExpertIds = false, private bool $importAttendance = false, private bool $full = false) {}
    private const TABLES = [
        'ppb_games', 'ppb_assignments', 'ppb_submissions', 'ppb_legacy_pick_contents',
        'ppb_evaluation_videos', 'ppb_sport_fixtures', 'ppb_legacy_analyst_profiles', 'ppb_analysts', 'ppb_schedule_events',
    ];

    private const SKIP = 409;
    /** @var array<string, list<string>> */
    private array $conflicts = [];
    private array $removed = [];
    private int $eventInserts = 0;
    private array $videoDifferences = [];
    private array $expertReport = [];

    public function importSnapshot(string $directory): array
    {
        $manifest = $this->readJson($directory.'/manifest.json');
        if (isset($manifest['profiles.json']) !== $this->full || ($this->full && (!$this->importAttendance || !$this->importExpertIds))) {
            throw new RuntimeException('V2_FULL_OPTIONS_REQUIRED');
        }
        $snapshot = [];
        foreach (['games', 'picks', 'videos', 'fixtures', 'analysts', ...($this->full ? ['profiles','evaluations','monthly','scores'] : [])] as $name) {
            $file = $name.'.json';
            $bytes = $this->readFile($directory.'/'.$file);
            $entry = $manifest[$file] ?? [];
            if (!hash_equals($entry['sha256'] ?? '', hash('sha256', $bytes))) {
                throw new RuntimeException("Legacy snapshot SHA-256 mismatch for {$file}");
            }
            $rows = json_decode($bytes, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($rows) || !array_is_list($rows) || count($rows) !== ($entry['rows'] ?? null)
                || count(array_unique(array_column($rows, 'id'))) !== count($rows)) {
                throw new RuntimeException("Legacy snapshot row count or source ID mismatch for {$file}");
            }
            $snapshot[$name] = $rows;
        }

        $snapshot['attendance']=[];
        if($this->importAttendance){
            $bytes=$this->readFile($directory.'/attendance.json');$entry=$manifest['attendance.json']??[];
            $rows=json_decode($bytes,true,512,JSON_THROW_ON_ERROR);
            if(!hash_equals($entry['sha256']??'',hash('sha256',$bytes))||!is_array($rows)||!array_is_list($rows)||($entry['rows']??null)!==count($rows)||count(array_unique(array_column($rows,'id')))!==count($rows))throw new RuntimeException('V2_ATTENDANCE_SNAPSHOT_INVALID');
            foreach($rows as $row)if(!isset($row['id'],$row['gid'],$row['uid'],$row['attendance_status'])||!is_int($row['id'])||!is_int($row['gid'])||!is_int($row['uid'])||$row['id']<1||$row['gid']<1||$row['uid']<1||!in_array($row['attendance_status'],[1,2],true))throw new RuntimeException('V2_ATTENDANCE_SNAPSHOT_INVALID');
            $snapshot['attendance']=$rows;
        }
        // 000016/000017: optional display names only; never import authentication LINE IDs or CSDA bindings.
        $snapshot['line_names'] = [];
        if (isset($manifest['analyst_line_names.json'])) {
            $bytes = $this->readFile($directory.'/analyst_line_names.json');
            $entry = $manifest['analyst_line_names.json'];
            $rows = json_decode($bytes, true, 512, JSON_THROW_ON_ERROR);
            if (!hash_equals($entry['sha256'] ?? '', hash('sha256', $bytes)) || !is_array($rows)
                || !array_is_list($rows) || count($rows) !== ($entry['rows'] ?? null)
                || count(array_unique(array_column($rows, 'legacy_analyst_id'))) !== count($rows)) {
                throw new RuntimeException('V2_SNAPSHOT_LINE_NAMES_INVALID');
            }
            $snapshot['line_names'] = $rows;
        }
        foreach ($snapshot['games'] as $game) {
            $at = CarbonImmutable::createFromFormat('!Y-m-d H:i:s', $game['recommended_time'], 'Asia/Taipei');
            if (!$at || $at->format('Y-m-d H:i:s') !== $game['recommended_time'] || (!$this->full && $at->format('Y-m-d') < '2026-07-01')) {
                throw new RuntimeException('V2_SNAPSHOT_DATE_OUTSIDE_OWNER_SCOPE');
            }
        }
        $expertImporter=$this->importExpertIds?new SnapshotExpertIdentities($this->db):null;
        $expertPlan=$expertImporter?->prepare($snapshot['games']);
        $counts = $this->db->transaction(function () use ($snapshot,$expertImporter,$expertPlan) {
            $gameIds=[];$this->expertReport=[];
            $this->conflicts = [];
            $this->videoDifferences = [];
            $this->eventInserts = 0;
            $this->removed = [];
            foreach ($this->db->table('ppb_schedule_events')->where('event', 'manuscript.legacy_removed')->get(['detail_json']) as $event) {
                $detail = json_decode((string) $event->detail_json, true);
                foreach (($detail['source_pick_ids'] ?? []) as $id) if (is_int($id) && $id > 0) $this->removed[$id] = true;
            }
            $counts = array_fill_keys(self::TABLES, ['inserted' => 0, 'updated' => 0, 'skipped' => 0]);
            if ($this->full) $counts['ppb_games']['duplicate_slot_games_without_active_number'] = 0;
            $this->lockScheduleScopes($snapshot['games']);
            [$mapping, $nativeNames] = $this->analystMapping($snapshot['analysts']);
            if ($this->full) {
                $counts['picks_author_synced'] = 0;
                $counts['picks_author_changes'] = [];
                $history = new SnapshotHistory($this->db);
                $history->profiles($snapshot, $mapping, $counts['ppb_analysts']);
            }
            if ($this->full && array_diff(array_column($snapshot['attendance'], 'uid'), array_column($snapshot['profiles'], 'id'))) {
                throw new RuntimeException('V2_ATTENDANCE_PROFILE_MISSING');
            }
            $this->lineNames($snapshot, $mapping, $counts);
            $fixtureIds = $this->importFixtures($snapshot['fixtures'], $counts['ppb_sport_fixtures']);

            $pickTimes = $this->full ? array_column($snapshot['scores'], 'recommended_time', 'id') : [];
            $picks = collect($snapshot['picks'])->groupBy('game_id');
            $analystNames = array_column($snapshot['analysts'], 'name', 'id');
            $games = [];
            $existingIds = $this->db->table('ppb_games')->where('notes', 'like', '%"legacy_source_schedule_id"%')
                ->get(['id', 'notes'])->groupBy(fn ($game) =>
                    json_decode($game->notes, true)['legacy_source_schedule_id'] ?? 0);
            foreach ($snapshot['games'] as $game) {
                $games[$game['id']] = true;
                $gamePicks = $picks->get($game['id'], collect());
                if ($gamePicks->isNotEmpty() && $gamePicks->every(fn ($pick) => isset($this->removed[$pick['id']]))
                    && $existingIds->get($game['id'], collect())->isEmpty()) {
                    $this->conflicts['games_removed_in_v2'][] = (string) $game['id'];
                    ++$counts['ppb_games']['skipped'];
                    continue;
                }
                $fixtureKey = substr($game['recommended_time'], 0, 10).'|'.$game['matchup'];
                try {
                    $gameId = $this->importGame($game, $gamePicks, $fixtureIds[$fixtureKey] ?? null,
                        $mapping, $existingIds->get($game['id'], collect()), $counts['ppb_games']);
                } catch (RuntimeException $conflict) {
                    $this->skipOrFail($conflict, 'games', $counts['ppb_games']);
                    foreach ($gamePicks as $pick) {
                        $this->conflicts['picks_of_skipped_games'][] = (string) $pick['id'];
                        ++$counts['ppb_legacy_pick_contents']['skipped'];
                    }
                    continue;
                }
                $gameIds[$game['id']]=$gameId;
                foreach ($gamePicks as $pick) {
                    if ($this->full) {
                        if (!isset($analystNames[$pick['analyst_id']])) {
                            throw new RuntimeException('V2_HISTORY_PROFILE_MISSING');
                        }
                        $pick['recommended_time'] = $pickTimes[$pick['id']] ?? throw new RuntimeException('V2_PICK_TIME_MISSING');
                    }
                    $this->importPick($pick, $game, $gameId, $mapping, $analystNames[$pick['analyst_id']], $counts);
                }
            }
            if (array_diff_key($picks->all(), $games)) {
                throw new RuntimeException('Legacy snapshot contains picks without a source game');
            }

            if ($this->importAttendance) {
                $counts['ppb_evaluation_attendance'] = (new SnapshotAttendance($this->db))->import(
                    $snapshot['attendance'], $gameIds, $this->full ? $games : null
                );
            }
            if($expertImporter){
                $this->expertReport=$expertImporter->import($expertPlan,$gameIds);
                $counts['ppb_game_expert_publications']=$this->expertReport['counts'];
            }
            $names = array_column($snapshot['analysts'], 'id', 'name');
            $legacyByNative = array_flip($mapping);
            foreach ($snapshot['videos'] as $video) {
                try {
                    $this->importVideo($video, $names, $nativeNames, $legacyByNative, $counts['ppb_evaluation_videos']);
                } catch (RuntimeException $conflict) {
                    $this->skipOrFail($conflict, 'videos', $counts['ppb_evaluation_videos']);
                }
            }
            if ($this->full) {
                if (count($gameIds) !== count($snapshot['games']) || $counts['ppb_evaluation_attendance']['unmapped_game']
                    || array_intersect_key($this->conflicts, array_flip(['games','videos','picks_skipped_lineage','picks_removed_in_v2','picks_reconciled_author']))) {
                    throw new RuntimeException('V2_HISTORY_COVERAGE_INCOMPLETE');
                }
                foreach ($expertPlan as $source => $item) {
                    if ($item['reason'] === 'field_missing') throw new RuntimeException('V2_EXPERT_FIELD_MISSING');
                    if ($item['expert_id'] && !$this->db->table('ppb_game_expert_publications')
                        ->where('game_id',$gameIds[$source])->where('wp_site','https://csdatw.com')
                        ->where('wp_expert_id',$item['expert_id'])->exists()) throw new RuntimeException('V2_EXPERT_MAPPING_CONFLICT');
                    if ($item['expert_id']) {
                        // An already published Expert also freezes its display number.
                        $locked = $this->db->table('ppb_games')->where('id',$gameIds[$source])
                            ->whereNull('wp_locked_at')->update(['wp_locked_at'=>now()]);
                        $counts['expert_number_locks'] = ($counts['expert_number_locks'] ?? 0) + $locked;
                    }
                }
                $history->import($snapshot, $counts);
            }
            $counts['ppb_schedule_events']['inserted'] = $this->eventInserts;
            return $counts;
        }, 3);

        return ['tables' => $counts, 'conflicts' => array_map('count', $this->conflicts), 'video_differences' => $this->videoDifferences]+($this->importExpertIds?['expert_ids'=>$this->expertReport]:[]);
    }

    /** Conflicts that cannot corrupt data are reported and the source row is skipped. */
    private function skip(string $message): RuntimeException
    {
        return new RuntimeException($message, self::SKIP);
    }

    private function skipOrFail(RuntimeException $conflict, string $kind, array &$count): void
    {
        if ($conflict->getCode() !== self::SKIP) {
            throw $conflict;
        }
        $this->conflicts[$kind][] = $conflict->getMessage();
        ++$count['skipped'];
    }

    private function lockScheduleScopes(array $games): void
    {
        $scopes = [];
        foreach ($games as $game) {
            $month = substr($game['recommended_time'], 0, 7);
            $type = $game['game_type'];
            $scopes[$month.':'.$type] = ['month_key' => $month, 'game_type' => $type];
        }
        ksort($scopes);
        foreach ($scopes as $scope) {
            $this->db->table('ppb_schedule_scopes')->insertOrIgnore($scope);
            $this->db->table('ppb_schedule_scopes')->where($scope)->lockForUpdate()->first();
        }
    }

    private function analystMapping(array $analysts): array
    {
        // mappings() derives its evidence entirely from existing local source links.
        $mapping = app(EvaluationSubjects::class)->mappings();
        $nativeNames = [];
        foreach ($this->db->table('ppb_analysts')->get(['id', 'name', 'display_name']) as $row) {
            foreach (array_unique([$row->name, $row->display_name]) as $name) {
                if ($name !== null && $name !== '') {
                    $nativeNames[$name][] = (int) $row->id;
                }
            }
        }

        // Conflicting historical pairs cannot be repaired by guessing from a display name.
        $linked = $this->db->table('ppb_submissions as s')
            ->join('ppb_legacy_pick_contents as p', 'p.source_pick_id', '=', 's.legacy_source_pick_id')
            ->where('s.status', 'legacy_imported')->whereNotNull('s.submitted_analyst_id')
            ->whereColumn('s.game_id', 'p.game_id')->whereColumn('s.kind', 'p.kind')
            ->distinct()->get(['p.legacy_analyst_id', 's.submitted_analyst_id']);
        $linkedLegacy = $linked->pluck('legacy_analyst_id')->flip();
        $linkedNative = $linked->pluck('submitted_analyst_id')->flip();

        $candidates = [];
        foreach ($analysts as $analyst) {
            $matches = $nativeNames[$analyst['name']] ?? [];
            if (!isset($mapping[$analyst['id']]) && count($matches) === 1 && !in_array($matches[0], $mapping, true) && !$linkedLegacy->has($analyst['id']) && !$linkedNative->has($matches[0])) {
                $candidates[$matches[0]][] = $analyst['id'];
            }
        }
        foreach ($candidates as $native => $legacyIds) {
            if (count($legacyIds) === 1) {
                $mapping[$legacyIds[0]] = $native;
            }
        }
        return [$mapping, $nativeNames];
    }

    private function importGame(array $source, $picks, ?object $fixture, array $mapping, $existingIds, array &$count): int
    {
        $time = $this->utc($source['recommended_time']);
        $month = substr($source['recommended_time'], 0, 7);
        $type = $source['game_type'];
        $number = $source['game_number'];
        $scope = $this->db->table('ppb_games')->where('month_key', $month)->where('game_type', $type);
        $legacyId = $source['id'];
        $tuple = (clone $scope)->where('game_number', $number)->where('recommended_at', $time);
        if ($existingIds->isNotEmpty()) {
            // The source key distinguishes even simultaneous games with the same display number.
            // Incremental refreshes retain their existing schedule-drift guard.
            $linked = $this->full ? $this->db->table('ppb_games') : $tuple;
            $old = $linked->where('id', $existingIds->first()->id)->lockForUpdate()->first();
            $notes = json_decode((string) ($old->notes ?? ''), true);
            if ($existingIds->count() !== 1 || (int) ($notes['legacy_source_schedule_id'] ?? 0) !== $legacyId) {
                throw $this->skip("Legacy schedule {$legacyId} no longer matches its linked V2 game");
            }
        } else {
            // Only older, unlinked imports can be adopted by tuple.
            $matches = $tuple->lockForUpdate()->get()->filter(function ($game) {
                $notes = json_decode((string) $game->notes, true);
                return !empty($notes['_ppb_legacy_game_v1']) && !isset($notes['legacy_source_schedule_id']);
            });
            if ($matches->count() > 1) {
                throw $this->skip("Ambiguous imported V2 game for legacy schedule {$legacyId}");
            }
            $old = $matches->first();
        }
        $play = [
            'play_type' => $source['play_type'], 'play_value' => $source['play_value'],
            'market_type' => $source['market_type'],
        ];
        $reviewer = $mapping[$source['reviewer_id']] ?? null;

        if ($old) {
            if ($this->full && $old->active_number === null && $old->status !== 'cancelled') {
                ++$count['duplicate_slot_games_without_active_number'];
            }
            $notes = json_decode($old->notes, true, 512, JSON_THROW_ON_ERROR);
            $merged = $notes;
            $merged['legacy_source_schedule_id'] = $legacyId;
            if (trim((string) ($notes['lottery_no'] ?? '')) === '' && $source['lottery_no'] !== null) {
                $merged['lottery_no'] = $source['lottery_no'];
            }
            $changes = [];
            if ($old->play_type === null && trim((string) $old->play_value) === '') {
                $changes = array_filter($play, fn ($value, $key) => $value !== null && $old->$key === null, ARRAY_FILTER_USE_BOTH);
                if ($source['play_type'] === null && $source['prediction'] !== null) {
                    $merged['legacy_prediction'] ??= $source['prediction'];
                }
            } elseif ((int) $old->play_type === $source['play_type']) {
                $effectiveValue = $old->play_value;
                if (trim((string) $effectiveValue) === '' && $source['play_value'] !== null) {
                    $changes['play_value'] = $effectiveValue = $source['play_value'];
                }
                if ($effectiveValue === $source['play_value'] && $old->market_type === null && $source['market_type'] !== null) {
                    $changes['market_type'] = $source['market_type'];
                }
            }
            if ($old->reviewer_analyst_id === null && $reviewer !== null) {
                $changes['reviewer_analyst_id'] = $reviewer;
            }
            if ($merged !== $notes) {
                $changes['notes'] = $this->json($merged);
            }
            $this->save('ppb_games', ['id' => $old->id], $old, $changes, $count);
            return (int) $old->id;
        }

        $activeNumber = $number;
        if ((clone $scope)->where('active_number', $number)->lockForUpdate()->first()) {
            if (!$this->full) {
                $code = ($type === 1 ? 'G' : 'E').$number;
                throw $this->skip("Legacy schedule {$legacyId} conflicts with occupied V2 slot {$month} {$code}");
            }
            $activeNumber = null;
            ++$count['duplicate_slot_games_without_active_number'];
        }

        // Owner decision: legacy import cancellation flag stays in the format, but cannot cancel a new V2 game.
        $settled = $picks->whereIn('kind', ['short', 'bonus']);
        $completed = $settled->isNotEmpty() && $settled->every(fn ($pick) => in_array($pick['is_win'], [1, 2], true));
        $notes = array_filter([
            '_ppb_legacy_game_v1' => true,
            'legacy_source_schedule_id' => $legacyId,
            'lottery_no' => $source['lottery_no'],
            'legacy_prediction' => $source['prediction'],
        ], fn ($value) => $value !== null);
        // CT2 reused the legacy schedule ID when available. A colliding V2
        // primary key keeps its own identity; notes retain the legacy link.
        $identity = $this->db->table('ppb_games')->where('id', $legacyId)->lockForUpdate()->first() ? [] : ['id' => $legacyId];
        ++$count['inserted'];
        return (int) $this->db->table('ppb_games')->insertGetId($identity + $play + [
            'month_key' => $month, 'game_type' => $type, 'game_number' => $number,
            'active_number' => $activeNumber,
            'recommended_at' => $time, 'starts_at' => $fixture?->starts_at,
            'status' => $completed ? 'completed' : 'scheduled',
            'notes' => $this->json($notes), 'reviewer_analyst_id' => $reviewer,
            'has_long_article' => $source['has_long'], 'matchup_text' => $source['matchup'],
            'matchup_mode' => $fixture ? 'fixture' : 'manual', 'fixture_id' => $fixture?->id,
            'sport' => $fixture?->sport ?? 'other', 'league' => $source['league'],
            'home_team' => $source['home'] ?? '—', 'away_team' => $source['away'] ?? '—',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function importPick(array $pick, array $game, int $gameId, array $mapping, string $analystName, array &$counts): void
    {
        $code=[];
        if(array_key_exists('pick_game_code',$pick)){
            if($pick['pick_game_code']!==null&&(!is_string($pick['pick_game_code'])||mb_strlen($pick['pick_game_code'])>30))throw new RuntimeException('LEGACY_PICK_GAME_CODE_INVALID');
            if(!$this->db->getSchemaBuilder()->hasColumn('ppb_legacy_pick_contents','legacy_pick_game_code'))throw new RuntimeException('LEGACY_PICK_GAME_CODE_MIGRATION_REQUIRED');
            $code=['legacy_pick_game_code'=>$pick['pick_game_code']];
        }

        if (isset($this->removed[$pick['id']])) {
            $this->conflicts['picks_removed_in_v2'][] = (string) $pick['id'];
            ++$counts['ppb_legacy_pick_contents']['skipped'];
            return;
        }
        $kind = $pick['kind'] === 'short' ? 'pick' : $pick['kind'];
        $source = ['source_pick_id' => $pick['id']];
        $archive = $this->db->table('ppb_legacy_pick_contents')->where($source)->lockForUpdate()->first();
        $submissionKey = ['legacy_source_pick_id' => $pick['id']];
        $submission = $this->db->table('ppb_submissions')->where($submissionKey)->lockForUpdate()->first();
        $analystId = $pick['analyst_id'];
        if (($archive && ((int) $archive->game_id !== $gameId || $archive->kind !== $kind))
            || ($submission && ((int) $submission->game_id !== $gameId || $submission->kind !== $kind
                || $submission->status !== 'legacy_imported'))) {
            // A different game or kind would move the pick; keep the existing V2 rows untouched.
            $this->conflicts['picks_skipped_lineage'][] = (string) $pick['id'];
            ++$counts['ppb_legacy_pick_contents']['skipped'];
            return;
        }
        // The lineage guard above excludes native and edited submissions. Only cutover follows a reassignment.
        $syncAuthor = $this->full && $archive && $submission && (int) $archive->legacy_analyst_id !== $analystId;
        $authorCorrected = false;
        // Owner-verified 000016 REASSIGN / 000017 SLOTS, not a new name/ID inference.
        $corrections = $syncAuthor ? [] : [3988 => [15, 4], 4008 => [11, 5]];
        if ($archive && (int) $archive->legacy_analyst_id === 24
            && isset($corrections[$pick['id']]) && $analystId === $corrections[$pick['id']][0]
            && $submission && $submission->status === 'legacy_imported') {
            $assignment = $submission->assignment_id ? $this->db->table('ppb_assignments')->where('id', $submission->assignment_id)->lockForUpdate()->first() : null;
            $target = $mapping[$analystId] ?? null;
            $from = $mapping[24] ?? null;
            $safe = !$assignment || ($assignment->status === 'active' && (int) $assignment->slot_no === $corrections[$pick['id']][1]
                && $from !== null && (int) $assignment->current_analyst_id === $from
                && (int) $assignment->original_analyst_id === $from
                && !$this->db->table('ppb_submissions')->where('assignment_id', $assignment->id)->where('id', '!=', $submission->id)->exists());
            if ($safe) {
                if ($assignment && $target !== null) {
                    if ($this->db->table('ppb_assignments')->where('game_id', $gameId)->where('kind', $kind)
                        ->where('id', '!=', $assignment->id)->where('original_analyst_id', $target)->exists()) $safe = false;
                    else {
                        $this->db->table('ppb_assignments')->where('id', $assignment->id)->update(['current_analyst_id' => $target, 'original_analyst_id' => $target, 'updated_at' => now()]);
                        ++$counts['ppb_assignments']['updated'];
                    }
                }
                if ($safe) {
                    $this->db->table('ppb_legacy_pick_contents')->where($source)->update(['legacy_analyst_id' => $analystId]);
                    $this->db->table('ppb_submissions')->where($submissionKey)->update(['submitted_analyst_id' => $target,
                        'assignment_id' => $target === null ? null : $submission->assignment_id]);
                    ++$counts['ppb_submissions']['updated'];
                    $authorCorrected = true;
                }
            }
        }
        if ($archive && $submission && $submission->status === 'legacy_imported' && $submission->assignment_id === null
            && isset($corrections[$pick['id']]) && $analystId === $corrections[$pick['id']][0]
            && ((int) $archive->legacy_analyst_id === $analystId || $authorCorrected)) {
            // 000017 also repaired slots whose imported submission was deliberately unlinked.
            $from = $mapping[24] ?? null; $to = $mapping[$analystId] ?? null;
            if ($from !== null && $to !== null) {
                $active = $this->db->table('ppb_assignments')->where('game_id', $gameId)->where('kind', $kind)->where('status', 'active')->lockForUpdate()->get();
                $target = $active->first(fn ($row) => (int) $row->slot_no === $corrections[$pick['id']][1] && (int) $row->current_analyst_id === $from);
                $byAuthor = $active->filter(fn ($row) => (int) $row->current_analyst_id === $from);
                $target ??= $byAuthor->count() === 1 ? $byAuthor->first() : null;
                if ($target && !$this->db->table('ppb_submissions')->where('assignment_id', $target->id)->exists()) {
                    $originTaken = $active->contains(fn ($row) => $row->id !== $target->id && (int) $row->original_analyst_id === $to);
                    $this->db->table('ppb_assignments')->where('id', $target->id)->update(['current_analyst_id' => $to, 'updated_at' => now()]
                        + ($originTaken ? [] : ['original_analyst_id' => $to]));
                    ++$counts['ppb_assignments']['updated'];
                }
            }
        }
        if ($archive && !$syncAuthor && !$authorCorrected && (int) $archive->legacy_analyst_id !== $analystId) {
            // Same legacy pick ID, game and kind, but the legacy author was reassigned
            // after the earlier import. Keep the existing V2 attribution, links and
            // numbers; refresh only the text and record the reconciliation.
            $text = ['recommend_pick' => $pick['long_url'] ?? $pick['recommend'],
                'short_analysis' => $kind === 'long' ? ($archive->short_analysis ?? $pick['analysis']) : $pick['analysis']]+$code;
            $text = array_filter($text, fn ($value) => $value !== null)+$code;
            if ($this->changes($archive, $text)) {
                $kept = array_merge((array) $archive, $text);
                $text['source_sha256'] = hash('sha256', $this->json($source + [
                    'legacy_analyst_id' => (int) $kept['legacy_analyst_id'], 'kind' => $kept['kind'],
                    'legacy_game_code' => $kept['legacy_game_code'], 'recommend_pick' => $kept['recommend_pick'],
                    'short_analysis' => $kept['short_analysis'], 'legacy_is_substitute' => (int) $kept['legacy_is_substitute'],
                    'legacy_is_win' => $kept['legacy_is_win'] === null ? null : (int) $kept['legacy_is_win'],
                    'legacy_recommended_time' => $kept['legacy_recommended_time'],
                    'legacy_source_schedule_id' => $game['id'],
                ]+$code));
            }
            $this->save('ppb_legacy_pick_contents', $source, $archive, $text, $counts['ppb_legacy_pick_contents'], false);
            $this->conflicts['picks_reconciled_author'][] = $pick['id'].':'.$archive->legacy_analyst_id.'->'.$analystId;
            ++$counts['ppb_assignments']['skipped'];
            ++$counts['ppb_submissions']['skipped'];
            return;
        }

        // CT6 stores the source URL in recommend_pick. Verified CT4 archives
        // and WP IDs need independent evidence unavailable in this export.
        $values = [
            'game_id' => $gameId, 'legacy_analyst_id' => $analystId, 'kind' => $kind,
            'legacy_game_code' => ($game['game_type'] === 1 ? 'G' : 'E').$game['game_number'],
            'recommend_pick' => $pick['long_url'] ?? $pick['recommend'],
            'short_analysis' => $kind === 'long' && (!$syncAuthor || $pick['analysis'] === null)
                ? ($archive?->short_analysis ?? $pick['analysis']) : $pick['analysis'],
            'legacy_is_substitute' => $pick['is_substitute'], 'legacy_is_win' => $pick['is_win'],
            'legacy_recommended_time' => $pick['recommended_time'] ?? $game['recommended_time'],
        ]+$code;
        $archiveChanged = !$archive || $this->changes($archive, $values) !== [];
        if ($archiveChanged) {
            $sourceContent = array_diff_key($values, ['game_id' => true]);
            $values['source_sha256'] = hash('sha256', $this->json($source + $sourceContent + [
                'legacy_source_schedule_id' => $game['id'],
            ]));
        }
        $this->save('ppb_legacy_pick_contents', $source, $archive, $values, $counts['ppb_legacy_pick_contents'], false);

        $native = $mapping[$analystId] ?? null;
        if ($submission) {
            $body = json_decode((string) $submission->content_body, true);
            $changes = [];
            if ($syncAuthor) {
                $from = (int) $archive->legacy_analyst_id;
                $changes['submitted_analyst_id'] = $native;
                $changes['assignment_id'] = $this->syncImportedAssignment($submission, $pick, $mapping, $from, $counts['ppb_assignments']);
                if ($body['_ppb_legacy_pick_v1'] ?? false) {
                    if ($changes['assignment_id'] === null) $body['legacy_slot_no'] = $pick['slot'];
                    if ($changes['assignment_id'] === null || isset($body['legacy_analyst_label'])) $body['legacy_analyst_label'] = $analystName;
                    if (array_key_exists('is_substitute', $body)) $body['is_substitute'] = $pick['is_substitute'];
                    $changes['content_body'] = $this->json($body);
                }
                ++$counts['picks_author_synced'];
                $counts['picks_author_changes'][$pick['id']] = ['from' => $from, 'to' => $analystId];
            } else {
                ++$counts['ppb_assignments']['skipped'];
                if ($this->full && $submission->submitted_analyst_id === null) {
                    $changes['submitted_analyst_id'] = $native;
                }
            }
            if ($archiveChanged && $archive && ($body['_ppb_legacy_pick_v1'] ?? false)) {
                foreach (['recommend_pick' => 'recommend_pick', 'short_analysis' => 'short_analysis', 'is_win' => 'legacy_is_win'] as $key => $column) {
                    if (array_key_exists($key, $body) && ($syncAuthor || $this->sameValue($body[$key], $archive->$column))
                        && !$this->sameValue($body[$key], $values[$column])) {
                        $body[$key] = $values[$column];
                        $changes['content_body'] = $this->json($body);
                    }
                }
            }
            $this->save('ppb_submissions', $submissionKey, $submission, $changes, $counts['ppb_submissions']);
            return;
        }

        if ($archive) {
            // CT2 also kept archives without linked submissions, including
            // historical slot exceptions. Retain those original dispositions.
            ++$counts['ppb_assignments']['skipped'];
            ++$counts['ppb_submissions']['skipped'];
            return;
        }

        $original = $pick['is_substitute'] > 1 ? ($mapping[$pick['is_substitute']] ?? $native) : $native;
        $assignmentId = $this->assignment($gameId, $kind, $pick['slot'], $original, $native, $counts['ppb_assignments']);
        $body = ['_ppb_legacy_pick_v1' => true];
        if ($assignmentId === null) {
            $body += ['legacy_slot_no' => $pick['slot'], 'legacy_analyst_label' => $analystName];
        }
        $this->save('ppb_submissions', $submissionKey, null, [
            'game_id' => $gameId, 'kind' => $kind, 'status' => 'legacy_imported',
            'assignment_id' => $assignmentId, 'submitted_analyst_id' => $native,
            'content_body' => $this->json($body),
        ], $counts['ppb_submissions']);
    }

    /** Only an untouched imported submission can move its own slot at cutover. */
    private function syncImportedAssignment(object $submission, array $pick, array $mapping, int $from, array &$count): ?int
    {
        $native = $mapping[$pick['analyst_id']] ?? throw new RuntimeException('V2_HISTORY_PROFILE_MISSING');
        $previous = $mapping[$from] ?? null;
        if ($submission->last_edited_by_account_id !== null || ($submission->submitted_analyst_id !== null
            && !in_array((int) $submission->submitted_analyst_id, [$previous, $native], true))) {
            throw new RuntimeException('V2_PICK_AUTHOR_CONFLICT');
        }
        $original = $pick['is_substitute'] > 1 ? ($mapping[$pick['is_substitute']] ?? $native) : $native;
        $slots = $this->db->table('ppb_assignments')->where('game_id', $submission->game_id)->where('kind', $submission->kind);
        $slot = (clone $slots)->where($submission->assignment_id === null ? 'slot_no' : 'id',
            $submission->assignment_id ?? $pick['slot'])->lockForUpdate()->first();
        if (!$slot && $submission->assignment_id === null) {
            return $this->assignment($submission->game_id, $submission->kind, $pick['slot'], $original, $native, $count);
        }
        if (!$slot || $slot->status !== 'active' || !in_array((int) $slot->current_analyst_id, [$previous, $native], true)
            || $this->db->table('ppb_submissions')->where('assignment_id', $slot->id)->where('id', '!=', $submission->id)->exists()) {
            // Unlinked historical exceptions must not take another submission's slot.
            if ($submission->assignment_id === null) {
                ++$count['skipped'];
                return null;
            }
            throw new RuntimeException('V2_PICK_AUTHOR_CONFLICT');
        }
        // Same rule as migration 000017: retain the slot and its origin if another slot owns the target origin.
        $values = ['current_analyst_id' => $native];
        if (!$slots->where('id', '!=', $slot->id)->where('original_analyst_id', $original)->lockForUpdate()->first()) {
            $values['original_analyst_id'] = $original;
        }
        return $this->save('ppb_assignments', ['id' => $slot->id], $slot, $values, $count);
    }

    private function assignment(int $gameId, string $kind, int $slot, ?int $original, ?int $native, array &$count): ?int
    {
        ++$count['skipped'];
        // Production assignments require real V2 analyst IDs. The archive and
        // nullable submission link retain unmapped authors and conflicting slots.
        if ($native === null) {
            return null;
        }
        $key = ['game_id' => $gameId, 'kind' => $kind, 'slot_no' => $slot];
        $existing = $this->db->table('ppb_assignments')->where($key)->lockForUpdate()->first();
        if ($existing) {
            $hasSubmission = $this->db->table('ppb_submissions')->where('assignment_id', $existing->id)->exists();
            return (int) $existing->current_analyst_id === $native && $existing->status === 'active' && !$hasSubmission
                ? (int) $existing->id : null;
        }
        if ($this->db->table('ppb_assignments')->where('game_id', $gameId)->where('kind', $kind)
            ->where('original_analyst_id', $original)->exists()) {
            return null;
        }
        --$count['skipped'];
        ++$count['inserted'];
        return (int) $this->db->table('ppb_assignments')->insertGetId($key + [
            'original_analyst_id' => $original, 'current_analyst_id' => $native, 'status' => 'active',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function importFixtures(array $fixtures, array &$count): array
    {
        $byMatch = [];
        foreach ($fixtures as $fixture) {
            $key = ['source' => 'pay_sport_schedule', 'source_id' => (string) $fixture['id']];
            try {
                $old = $this->uniqueRow('ppb_sport_fixtures', $key);
            } catch (RuntimeException $conflict) {
                $this->skipOrFail($conflict, 'fixtures', $count);
                continue;
            }
            $matchup = trim($fixture['league'].' '.$fixture['away'].'@'.$fixture['home']);
            $values = [
                'sport' => $fixture['sport'], 'league' => $fixture['league'],
                'away_team' => $fixture['away'], 'home_team' => $fixture['home'],
                'matchup_text' => $fixture['away'].'@'.$fixture['home'], 'starts_at' => $this->utc($fixture['game_time']),
            ];
            if ($old && $this->changes($old, $values)
                && $this->db->table('ppb_games')->where('fixture_id', $old->id)->exists()) {
                $this->conflicts['bound_fixtures_preserved'][] = (string) $fixture['id'];
                ++$count['skipped'];
                continue;
            }
            $id = $this->save('ppb_sport_fixtures', $key, $old, $values, $count);
            $byMatch[substr($fixture['game_time'], 0, 10).'|'.$matchup][] = (object) (['id' => $id] + $values);
        }
        return array_map(fn ($rows) => count($rows) === 1 ? $rows[0] : null, $byMatch);
    }

    private function importVideo(array $source, array $names, array $nativeNames, array $legacyByNative, array &$count): void
    {
        // The legacy numeric ID is not a V2 primary key. Match one weekly
        // slot on the date and week label, both available in this schema.
        $week = array_search($source['week_label'], [1 => '第一周', '第二周', '第三周', '第四周', '第五周'], true);
        if ($week === false) {
            throw $this->skip("Unknown week label for legacy video {$source['id']}");
        }
        $key = ['scheduled_at' => $this->utc($source['date'].' 00:00:00'), 'week_no' => $week];
        // 000015's weekly key has no legacy ID column. Track source IDs in existing metadata events,
        // game_id=0 denotes importer metadata (not a game); never add a migration or guess identity after edits.
        $links = $this->db->table('ppb_schedule_events')->where('event', 'snapshot.video_link')->orderByDesc('id')->get()
            ->map(fn ($row) => json_decode((string) $row->detail_json, true))
            ->filter(fn ($data) => ($data['source_id'] ?? null) === $source['id']);
        $link = $links->first();
        if ($links->pluck('target_id')->unique()->count() > 1) throw $this->skip('Conflicting video source link');
        $old = $link ? $this->db->table('ppb_evaluation_videos')->where('id', $link['target_id'])->lockForUpdate()->first()
            : $this->uniqueRow('ppb_evaluation_videos', $key);
        if ($link && !$old) throw $this->skip('Video removed in V2');
        $values = ['host_name' => $source['host'], 'editor_name' => $source['editor'], 'sport_label' => $source['sport_tag']];
        for ($i = 1; $i <= 3; $i++) {
            $name = $source["guest{$i}"];
            $legacy = $names[$name] ?? null;
            $native = $nativeNames[$name] ?? [];
            $values["guest_{$i}"] = match (true) {
                $legacy !== null => 'legacy:'.$legacy,
                count($native) === 1 && isset($legacyByNative[$native[0]]) => 'legacy:'.$legacyByNative[$native[0]],
                count($native) === 1 => 'v2:'.$native[0],
                default => null,
            };
        }
        $tracked = ['scheduled_at','week_no','host_name','editor_name','sport_label','guest_1','guest_2','guest_3','cancelled','revision'];
        $fingerprint = fn ($row) => hash('sha256', $this->json(array_map(fn ($column) =>
            in_array($column, ['week_no','cancelled','revision'], true) ? (int) $row->$column : $row->$column, $tracked)));
        $differences = $old ? array_keys($this->changes($old, $key + $values)) : [];
        $changedLocally = $link && !hash_equals($link['sha256'], $fingerprint($old));
        if ($old && ($differences || $changedLocally)) {
            $this->videoDifferences[] = ['source_id' => $source['id'], 'week_no' => $week,
                'fields' => $differences, 'local_revision_changed' => (bool) $changedLocally];
        }
        if ($old && ($changedLocally || $differences) && !$this->updateChangedVideos) {
            throw $this->skip('Video changes require explicit option');
        }
        if ($link) {
            $occupied = $this->db->table('ppb_evaluation_videos')->where($key)->where('id', '!=', $old->id)->exists();
            if ($occupied) throw $this->skip('Video destination occupied in V2');
        }
        $values = $key + $values;
        if ($old && $this->changes($old, $values)) $values['revision'] = (int) $old->revision + 1;
        $id = $this->save('ppb_evaluation_videos', $old ? ['id' => $old->id] : $key, $old, $values, $count);
        $current = $this->db->table('ppb_evaluation_videos')->where('id', $id)->first();
        $hash = $fingerprint($current);
        if (!$link || !hash_equals($link['sha256'], $hash)) {
            $this->db->table('ppb_schedule_events')->insert(['game_id' => 0, 'event' => 'snapshot.video_link',
                'detail_json' => $this->json(['source_id' => $source['id'], 'target_id' => $id, 'sha256' => $hash]), 'created_at' => now()]);
            ++$this->eventInserts;
        }
    }

    private function lineNames(array $snapshot, array $mapping, array &$counts): void
    {
        $profiles = $this->db->getSchemaBuilder()->hasTable('ppb_legacy_analyst_profiles');
        if ($snapshot['line_names'] && !$profiles) throw new RuntimeException('V2_SNAPSHOT_LINE_NAME_SCHEMA_MISSING');
        $names = collect($snapshot['analysts'])->groupBy('name');
        foreach ($snapshot['line_names'] as $row) {
            $legacy = (int) $row['legacy_analyst_id'];
            $value = trim((string) $row['line_name']);
            $key = ['legacy_analyst_id' => $legacy];
            $old = $this->db->table('ppb_legacy_analyst_profiles')->where($key)->first();
            // Display names edited in V2 win, including the local archival profile.
            if (!$old || trim((string) $old->line_name) === '') {
                $this->save('ppb_legacy_analyst_profiles', $key, $old, ['line_name' => $value], $counts['ppb_legacy_analyst_profiles']);
            }
            $native = $mapping[$legacy] ?? null;
            if ($native === null) {
                $name = collect($snapshot['analysts'])->firstWhere('id', $legacy)['name'] ?? null;
                $matches = $name === null ? collect() : $this->db->table('ppb_analysts')->where(fn ($q) => $q->where('name', $name)->orWhere('display_name', $name))->get();
                if ($name !== null && $names->get($name, collect())->count() === 1 && $matches->count() === 1
                    && !in_array((int) $matches->first()->id, $mapping, true)) $native = $matches->first()->id;
            }
            if ($native !== null) {
                $analyst = $this->db->table('ppb_analysts')->where('id', $native)->lockForUpdate()->first();
                if ($analyst && trim((string) $analyst->line_name) === '' && $value !== '') {
                    $this->db->table('ppb_analysts')->where('id', $native)->update(['line_name' => $value, 'updated_at' => now()]);
                    ++$counts['ppb_analysts']['updated'];
                }
            }
        }
    }

    private function uniqueRow(string $table, array $key): ?object
    {
        $rows = $this->db->table($table)->where($key)->lockForUpdate()->limit(2)->get();
        if ($rows->count() > 1) {
            throw $this->skip("Ambiguous legacy snapshot match in {$table}: ".$this->json($key));
        }
        return $rows->first();
    }

    private function save(string $table, array $key, ?object $old, array $values, array &$count, bool $timestamps = true): int
    {
        $query = $this->db->table($table)->where($key);
        if (!$old) {
            ++$count['inserted'];
            $row = $key + $values + ['created_at' => now()];
            if ($timestamps) {
                return (int) $this->db->table($table)->insertGetId($row + ['updated_at' => now()]);
            }
            $this->db->table($table)->insert($row);
            return (int) reset($key);
        }
        $changes = $this->changes($old, $values);
        if ($changes) {
            ++$count['updated'];
            $query->update($changes + ($timestamps ? ['updated_at' => now()] : []));
        } else {
            ++$count['skipped'];
        }
        return (int) ($old->id ?? reset($key));
    }

    private function changes(object $old, array $values): array
    {
        return array_filter($values, fn ($value, $field) => !$this->sameValue($value, $old->$field), ARRAY_FILTER_USE_BOTH);
    }

    private function sameValue($left, $right): bool
    {
        // SQL drivers can return integer columns as numeric strings.
        return $left === $right || (is_int($left) && (string) $left === $right)
            || (is_int($right) && $left === (string) $right);
    }

    private function utc(string $time): string
    {
        return CarbonImmutable::parse($time, 'Asia/Taipei')->utc()->toDateTimeString();
    }

    private function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function readJson(string $path): array
    {
        return json_decode($this->readFile($path), true, 512, JSON_THROW_ON_ERROR);
    }

    private function readFile(string $path): string
    {
        $bytes = is_readable($path) ? file_get_contents($path) : false;
        if ($bytes === false) {
            throw new RuntimeException("Legacy snapshot file unavailable: {$path}");
        }
        return $bytes;
    }

}
