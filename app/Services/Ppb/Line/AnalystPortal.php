<?php
namespace App\Services\Ppb\Line;

use App\Services\Ppb\AssignmentEligibility;
use App\Services\Ppb\ManuscriptFields;
use App\Models\{PpbAssignment, PpbGame, PpbAnalyst};
use App\Services\Ppb\GameStartTime;
use App\Services\Ppb\Evaluation\{AttendanceWaivers, EvaluationPerformance, EvaluationSubjects};
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{DB,Schema};

class AnalystPortal
{
    public function version(PpbAssignment $assignment, ?object $row, PpbGame $game, ?bool $open = null): string
    {
        // Mirror ScheduleManager's wrapping of plain notes when it adds lottery_no.
        $attributes = array_intersect_key($game->getAttributes(), array_flip([
            'id', 'status', 'month_key', 'game_type', 'game_number', 'active_number',
            'recommended_at', 'starts_at', 'fixture_id', 'league', 'sport', 'home_team', 'away_team',
            'matchup_mode', 'matchup_text', 'play_type', 'play_value', 'market_type', 'has_long_article',
        ]));
        $notes = json_decode((string) $game->notes, true);
        if (!is_array($notes)) $notes = ['notes' => $game->notes];
        unset($notes['lottery_no']);
        if (in_array($notes['notes'] ?? null, [null, ''], true)) unset($notes['notes']);
        $attributes['notes'] = $notes;

        return ManuscriptFields::token([
            'portal', $open ?? $this->open($assignment), ManuscriptFields::context($assignment, $row),
            $attributes, $row->content_body ?? null,
        ], $row);
    }

    public function mergeShort(PpbAssignment $a, ?object $row, PpbGame $game, string $revision, string $pick, string $text): array
    {
        $open = $this->open($a);
        $current = $this->version($a, $row, $game, $open);
        if (hash_equals($current, $revision)) return [$pick, $text];
        abort_unless($row && !$open, 409, 'LINE_REVISION_STALE');
        $proposal = clone $row;
        $proposal->recommend_pick = $pick;
        $proposal->analysis_text = $text;
        return ManuscriptFields::merge($revision, $current, $this->version($a, $proposal, $game, false), $row, $pick, $text);
    }

    private function owns(?object $row, PpbAssignment $assignment, int $id): bool
    {
        return !$row || ((int) $row->submitted_analyst_id === $id && (int) $row->game_id === (int) $assignment->game_id && $row->kind === $assignment->kind);
    }

    /** Open offers are explicit V2 metadata or the exact archived legacy sentinel 1.
     * original != current denotes a completed substitution, NEVER an open offer. */
    public function open(PpbAssignment $a): bool
    {
        $state = DB::table('ppb_line_manuscript_states')->where('assignment_id', $a->id)->first();
        if ($state) return (bool) $state->open_substitute;
        // PIP:781 / LLF:130: legacy sentinel 1 means open; attendance 1 means late.
        $row = app(AssignmentManuscripts::class)->row($a);
        return $row?->legacy_source_pick_id && DB::table('ppb_legacy_pick_contents')
            ->where('source_pick_id', $row->legacy_source_pick_id)->where('game_id', $a->game_id)
            ->where('kind', $a->kind)->where('legacy_is_substitute', 1)->exists();
    }

    public function accessible(PpbAssignment $a, int $id, string $kind): bool
    {
        return AssignmentEligibility::canWrite($id) && $this->ownsOrOpen($a, $id, $kind);
    }

    private function ownsOrOpen(PpbAssignment $a, int $id, string $kind): bool
    {
        if ($a->status !== 'active') return false;
        // LLF:225-235: long uploads remain current-analyst only.
        if($kind==='long')return ($a->game->has_long_article ?? true) && $a->kind==='long' && (int)$a->current_analyst_id===$id;
        // LLF:53 (getAnalystData, not getScheduleList): own picks/BONUS, including
        // completed substitutions, plus every open pick/BONUS (including one's own).
        return in_array($a->kind,['pick','bonus'],true)
            && ((int)$a->current_analyst_id===$id || $this->open($a));
    }

    /** Resolve the archived open sentinel before running strict manuscript matching. */
    private function visibleSeats($assignments, $states, int $id)
    {
        $unknown = $assignments->reject(fn ($a) => (int) $a->current_analyst_id === $id || $states->has($a->id));
        $legacy = $unknown->isEmpty() ? collect() : DB::table('ppb_submissions as s')
            ->join('ppb_legacy_pick_contents as l', function ($join) {
                $join->on('l.source_pick_id', 's.legacy_source_pick_id')->on('l.game_id', 's.game_id')->on('l.kind', 's.kind');
            })->whereIn('s.game_id', $unknown->pluck('game_id'))->where('l.legacy_is_substitute', 1)
            ->get(['s.assignment_id', 's.game_id', 's.kind', 's.submitted_analyst_id', 's.status']);
        return $assignments->filter(function ($a) use ($states, $id, $legacy) {
            if ($a->kind === 'long' && !($a->game->has_long_article ?? true)) return false;
            if ((int) $a->current_analyst_id === $id) return true;
            if ($a->kind === 'long') return false;
            if ($states->has($a->id)) return (bool) $states[$a->id]->open_substitute;
            return $legacy->contains(fn ($s) => $s->assignment_id == $a->id ||
                ($s->assignment_id === null && $s->status === 'legacy_imported' && $s->game_id == $a->game_id
                    && $s->kind === $a->kind && $s->submitted_analyst_id == $a->current_analyst_id));
        });
    }

    public function picks(int $id, string $month, string $page = 'schedule'): array
    {
        if ($page !== 'schedule' && !AssignmentEligibility::canWrite($id)) return [];
        $now = CarbonImmutable::now('UTC');
        $assignments = PpbAssignment::with('game')->select('ppb_assignments.*')
            ->where('ppb_assignments.status', 'active')
            ->whereIn('kind', $page === 'longtext' ? ['long'] : ($page === 'upload' ? ['pick', 'bonus'] : ['pick', 'bonus', 'long']))
            ->when($page !== 'upload', fn ($q) => $q->where('current_analyst_id', $id))
            // PIP:619-627 querySchedule: recommended_time > now-1h (strict), ORDER BY recommended_time ASC.
            // The schedule page joins ppb_games once (a correlated order subquery would reference a MySQL temporary table twice).
            ->when($page === 'schedule', fn ($q) => $q->join('ppb_games as sched_game', 'sched_game.id', '=', 'ppb_assignments.game_id')
                ->where('sched_game.recommended_at', '>', $now->subHour())->orderBy('sched_game.recommended_at'))
            ->when($page !== 'schedule', fn ($q) => $q->whereHas('game', fn ($g) => $g->where('recommended_at', '>=', $now->subHour())
                ->when($page === 'upload', fn ($u) => $u->where('recommended_at','<=',$now->addDay()))))
            ->orderBy('game_id')->orderBy('kind')->orderBy('slot_no')->get();
        if ($assignments->isEmpty()) return [];
        $states = DB::table('ppb_line_manuscript_states')->whereIn('assignment_id', $assignments->modelKeys())->get()->keyBy('assignment_id');
        $assignments = $this->visibleSeats($assignments, $states, $id);
        if ($assignments->isEmpty()) return [];
        $keys = $assignments->modelKeys();
        $ids = $assignments->pluck('game_id')->unique();
        $linked = app(AssignmentManuscripts::class)->batch($assignments);
        $submissions = $linked->collapse();
        $legacy = DB::table('ppb_legacy_pick_contents')->whereIn('source_pick_id', $submissions->pluck('legacy_source_pick_id')->filter())
            ->get()->keyBy('source_pick_id');
        $drafts = Schema::hasTable('ppb_manuscript_drafts')
            ? DB::table('ppb_manuscript_drafts')->whereIn('assignment_id', $keys)->where('analyst_id', $id)->get()->keyBy('assignment_id')
            : collect();
        $waivers = AttendanceWaivers::rows($ids->all());
        $clearedRows = $waivers->pluck('submission_id')->flip();
        $clearedAssignments = AttendanceWaivers::clearedAssignments($ids->all());
        $out = [];
        foreach ($assignments as $a) {
            $game = $a->game;
            $state = $states->get($a->id);
            $rows = $linked->get($a->id, collect());
            $row = $rows->count() === 1 ? $rows->first() : null;
            $source = $legacy->get($row?->legacy_source_pick_id);
            if ($source && ($source->game_id != $game->id || $source->kind !== $a->kind)) $source = null;
            $open = $state ? (bool) $state->open_substitute : (int) $source?->legacy_is_substitute === 1;
            if ($page === 'schedule' && $open) continue;
            if ($page === 'upload' && (int) $a->current_analyst_id !== $id && !$open) continue;
            $own = $rows->count() <= 1 && $this->owns($row, $a, (int) $a->current_analyst_id);
            $archive = $own && $row?->status === 'legacy_imported' && $a->kind !== 'long' ? $source : null;
            $revision = $this->version($a, $row, $game, $open);
            $draft = $drafts->get($a->id);
            $out[] = ['pick_id' => $a->id, 'gid' => $game->id, 'kind' => $a->kind, 'slot_no' => $a->slot_no,
                'date_label' => $game->recommended_at->timezone('Asia/Taipei')->format('m/d H:i'),
                'recommended_time' => $game->recommended_at->timezone('Asia/Taipei')->format('Y-m-d H:i'),
                'matchup' => $game->matchup_text ?: $game->home_team.' vs '.$game->away_team,
                'is_bonus' => (int) ($a->kind === 'bonus'), 'is_long' => (int) ($a->kind === 'long'),
                // liff_upload.html:157: the upload page labels only open offers (is_substitute==1); completed takeovers are not labeled.
                // C2 / ADM:626-633: a cleared substitute marker no longer labels the slot.
                'is_substitute' => (int) ($page==='upload' ? $open : ($open || ((int) $a->original_analyst_id !== (int) $a->current_analyst_id
                    && !(($row && isset($clearedRows[$row->id])) || isset($clearedAssignments[$a->id]))))),
                'recommend_pick' => $own ? ($archive?->recommend_pick ?? $row?->recommend_pick ?? '') : '',
                'short_analysis' => $own ? ($archive?->short_analysis ?? $row?->analysis_text ?? '') : '',
                // Same confirmed labels as the existing V2 game form, not a raw numeric code.
                'play_type' => [1 => '讓分', 2 => '不讓分', 3 => '大小分', 4 => '特殊玩法', 5 => '手動填寫'][$game->play_type] ?? '',
                'play_value' => $game->play_value,
                'publication_status' => $state?->wp_status ?? 'pending',
                'can_autosave' => $page === 'upload' && (int) $a->current_analyst_id === $id,
                'editable' => $own,
                'revision_token' => $revision, 'draft' => $draft ? ['recommend_pick'=>$draft->recommend_pick,'short_analysis'=>$draft->body,'seq'=>(int)$draft->draft_seq,'stale'=>$draft->base_revision!==$revision] : null];
        }
        usort($out, fn ($a, $b) => [$a['recommended_time'], $a['gid'], $a['kind'], $a['slot_no']] <=> [$b['recommended_time'], $b['gid'], $b['kind'], $b['slot_no']]);
        return $out;
    }

    public function content(int $id, int $assignmentId): string
    {
        $a = PpbAssignment::whereKey($assignmentId)->where('current_analyst_id', $id)->where('status', 'active')->where('kind', 'long')->firstOrFail();
        $row = app(AssignmentManuscripts::class)->row($a);
        abort_unless($this->owns($row, $a, $id), 409);
        return (string) ($row?->analysis_text ?? ''); // Only local text; never fetch a URL.
    }

    public function videos(int $id, string $month): array
    {
        $subject = app(EvaluationSubjects::class)->forNative($id); // Existing V2 lineage only; no legacy reader calls.
        $keys = array_unique(['v2:'.$id, $subject['type'].':'.$subject['id']]);
        $date = CarbonImmutable::now('Asia/Taipei')->startOfDay();
        $rows = DB::table('ppb_evaluation_videos')
            ->where('scheduled_at', '>=', $date->utc())->where('scheduled_at', '<', $date->addDays(31)->utc())
            ->where(function ($q) use ($keys) {
                foreach (range(1, 3) as $slot) $q->orWhereIn('guest_'.$slot, $keys);
            })
            ->orderBy('scheduled_at')->orderBy('id')->limit(51)->get();
        abort_if($rows->count() > 50, 503, 'LINE_VIDEO_COVERAGE_LIMIT');
        $maps = app(EvaluationSubjects::class)->mappings();
        $out = [];
        foreach ($rows as $row) {
            $guests = [];
            foreach (range(1, 3) as $slot) {
                $key = $row->{'guest_'.$slot}; $native = null;
                if (is_string($key) && preg_match('/^(legacy|v2):([1-9][0-9]*)$/D', $key, $m)) $native = $m[1] === 'v2' ? (int) $m[2] : ($maps[(int) $m[2]] ?? null);
                $profile = $native ? PpbAnalyst::find($native) : null;
                $guests[] = $profile ? ($profile->display_name ?: $profile->name) : ($key ? '尚未對應' : '');
            }
            $out[] = ['date' => CarbonImmutable::parse($row->scheduled_at, 'UTC')->tz('Asia/Taipei')->format('Y-m-d H:i'),
                'week' => $row->week_no, 'matchup' => $row->sport_label, 'host_name' => $row->host_name,
                'editor' => $row->editor_name, 'guests' => $guests];
        }
        return $out;
    }

    public function stats(int $id, string $month): array
    {
        $query = DB::table('ppb_submissions as s')->join('ppb_games as g', 'g.id', '=', 's.game_id')
            ->join('ppb_assignments as a', 'a.id', '=', 's.assignment_id')
            ->whereColumn('a.game_id', 's.game_id')->whereColumn('a.kind', 's.kind')
            ->where('g.status', '!=', 'cancelled')
            ->where('s.submitted_analyst_id', $id)->whereIn('s.status', \App\Services\Ppb\ManuscriptStatus::FORMAL)
            ->whereIn('s.kind', ['pick', 'bonus'])
            ->leftJoin('ppb_evaluation_ratings as r', fn ($q) => $q->on('r.source_id', '=', 's.id')->where('r.source_type', 'v2'))
            ->leftJoin('ppb_legacy_pick_contents as l', fn ($q) => $q->on('l.source_pick_id', '=', 's.legacy_source_pick_id')
                ->on('l.game_id', '=', 's.game_id')->on('l.kind', '=', 's.kind'))
            // PickResults precedence (ADM:2113-2140 toggles stored in V2 win).
            ->when($stored = app(\App\Services\Ppb\PickResults::class)->available(), fn ($q) => \App\Services\Ppb\PickResults::joinOverrides($q));
        $rows = $query->orderByDesc('g.recommended_at')->orderByDesc('s.id')->limit(2001)
            ->get(['s.id', 's.game_id', 's.submitted_analyst_id', 's.kind', 's.status', 's.submitted_at', 's.legacy_source_pick_id', 'g.recommended_at',
                'a.original_analyst_id', 'r.result_state', 'l.legacy_is_win', 'l.legacy_is_substitute',
                ...($stored ? ['prl.result_state as legacy_override', 'pra.result_state as slot_override'] : [])]);
        abort_if($rows->count() > 2000, 503, 'LINE_STATS_COVERAGE_LIMIT');
        $attribution = app(\App\Services\Ppb\Evaluation\NativeAttribution::class); $context = $attribution->context($rows);
        $regular = []; $bonus = []; $recent = [];
        foreach ($rows as $row) {
            $legacy = $row->status === 'legacy_imported' && $row->legacy_source_pick_id !== null;
            if (!$legacy && !$row->submitted_at) continue;
            $nonSub = $legacy ? $row->legacy_is_substitute !== null && (int) $row->legacy_is_substitute === 0 : !$attribution->resolve($row, $context)['is_substitution'];
            $result = $legacy ? ($row->legacy_override ?? $row->legacy_is_win) : ($row->slot_override ?? $row->legacy_override ?? $row->result_state);
            if (!$nonSub || !in_array((int) $result, [1, 2], true)) continue;
            $value = ['is_win' => (int) $result];
            if ($row->kind === 'pick') $recent[] = $value;
            if (CarbonImmutable::parse($row->recommended_at, 'UTC')->tz('Asia/Taipei')->format('Y-m') === $month) {
                if ($row->kind === 'bonus') $bonus[] = $value; else $regular[] = $value;
            }
        }
        return (new EvaluationPerformance)->summarize(['regular' => $regular, 'bonus' => $bonus], array_slice($recent, 0, 20));
    }

    private function messageOffer(PpbAssignment $a, int $id, string $kind): bool
    {
        // PIP:619-631,699-706,776-812: message offers also include own open short rows.
        if ($a->status !== 'active' || !($kind==='long'?$a->kind==='long':in_array($a->kind,['pick','bonus'],true)) || !$a->game->recommended_at) return false;
        $now = CarbonImmutable::now('UTC'); $time = $a->game->recommended_at;
        if ($time->lte($now->subHour())) return false;
        if ($kind === 'long') return ($a->game->has_long_article ?? true) && (int) $a->current_analyst_id === $id;
        return $this->open($a) || ((int)$a->current_analyst_id === $id && $time->lte($now->addDay()));
    }

    public function messagePicks(int $id, string $kind): array
    {
        if (!AssignmentEligibility::canWrite($id)) return [];
        $out = [];
        $rows = PpbAssignment::with('game')->where('status', 'active')->whereIn('kind', $kind === 'long' ? ['long'] : ['pick','bonus'])
            ->whereHas('game', fn ($q) => $q->where('recommended_at', '>', CarbonImmutable::now('UTC')->subHour()))
            ->orderBy('game_id')->orderBy('kind')->orderBy('slot_no')->get();
        $states = DB::table('ppb_line_manuscript_states')->whereIn('assignment_id', $rows->modelKeys())->get()->keyBy('assignment_id');
        $rows = $this->visibleSeats($rows, $states, $id);
        $bySeat = app(AssignmentManuscripts::class)->batch($rows);
        $counts=[];$indices=[];
        foreach ($rows as $row) if($row->kind==='pick' && (int)$row->current_analyst_id===$id && !$this->open($row)) $counts[$row->game_id]=($counts[$row->game_id]??0)+1;
        foreach ($rows as $a) {
            if (!$this->messageOffer($a, $id, $kind)) continue;
            $submissions = $bySeat->get($a->id, collect());
            if ($submissions->count() > 1 || !$this->owns($submissions->first(), $a, (int) $a->current_analyst_id)) continue;
            // PIP:681-684,708-734,806-808: legacy labels, with suffix inside the 20-character budget.
            $parts=explode('@',(string)$a->game->matchup_text);
            $matchup=preg_replace('/.*\s/','',trim($parts[0])).'@'.trim($parts[count($parts)-1]);
            $suffix='';
            if($this->open($a)) $label='【代班】'.$a->game_id.' '.(PpbAnalyst::find($a->current_analyst_id)?->name??'').' '.($a->kind==='bonus'?'BONUS':'短文');
            else {
                $label=($a->kind==='long'?'分析文':($a->kind==='bonus'?'BONUS':'推薦+短文')).': '.$matchup;
                if($a->kind==='pick' && ($counts[$a->game_id]??0)>1){$indices[$a->game_id]=($indices[$a->game_id]??0)+1;$suffix=[1=>'(一)',2=>'(二)',3=>'(三)'][$indices[$a->game_id]]??'';}
            }
            $out[] = ['id'=>(int)$a->id, 'label'=>mb_substr($label,0,20-mb_strlen($suffix)).$suffix,
                'revision'=>$this->version($a, $submissions->first(), $a->game)];
        }
        return $out;
    }

    public function submit(int $id, int $assignmentId, string $kind, string $text, string $recommend, string $revision, string $requestId, bool $directMessage = false, ?string $rawText = null, ?array $rawFile = null, bool $workbench = false): void
    {
        abort_if($workbench && ($kind !== 'long' || $directMessage), 422);
        $rawText ??= $text;
        if ($kind === 'long') $text = app(LongTextReader::class)->text($text);
        $hint = PpbAssignment::whereKey($assignmentId)->firstOrFail();
        abort_unless($this->accessible($hint, $id, $kind), 404);
        $hash = hash('sha256', json_encode([$id, $assignmentId, $kind, $text, $recommend, $revision], JSON_THROW_ON_ERROR));
        try { DB::transaction(function () use ($hint, $id, $assignmentId, $kind, $text, $recommend, $revision, $requestId, $hash, $directMessage, $rawText, $rawFile, $workbench) {
            $game = app(GameStartTime::class)->lockGame($hint->game);
            $a = PpbAssignment::whereKey($assignmentId)->lockForUpdate()->firstOrFail();
            AssignmentEligibility::lock([$id], outgoing: [$a->current_analyst_id]);
            $a->setRelation('game', $game);
            abort_unless($this->accessible($a, $id, $kind) && $a->game_id === $game->id, 404);
            $state = $this->lockManuscriptState($a);
            $jsonRequest = "JSON_EXTRACT(CASE WHEN JSON_VALID(detail_json) THEN detail_json ELSE '{}' END, '$.request_id')";
            if (DB::connection()->getDriverName() !== 'sqlite') $jsonRequest = 'JSON_UNQUOTE('.$jsonRequest.')';
            $event = DB::table('ppb_schedule_events')->where('game_id', $game->id)->where('event', 'line.manuscript_submitted')
                ->whereRaw($jsonRequest.' = ?', [$requestId])->first();
            if ($event) {
                $receipt = json_decode($event->detail_json, true, 512, JSON_THROW_ON_ERROR);
                abort_unless(hash_equals($receipt['payload_sha256'], $hash), 409, 'LINE_REQUEST_CONFLICT');
                return;
            }
            // Current locking read uses the same game->assignment->submission order as W2.
            $row = app(AssignmentManuscripts::class)->row($a, true);
            abort_unless($this->owns($row, $a, (int)$a->current_analyst_id), 409, 'LINE_SUBMISSION_CONFLICT');
            $open = $state ? (bool)$state->open_substitute : $this->open($a);
            abort_unless((int)$a->current_analyst_id === $id || ($kind !== 'long' && $open), 409, 'LINE_REVISION_STALE');
            if ($kind === 'short' && !$open && !$directMessage && !$rawFile) {
                [$recommend, $merged] = $this->mergeShort($a, $row, $game, $revision, $recommend, $text);
                abort_if(trim($recommend) === '' || trim($merged) === '', 422, '請填寫完整的推薦與短文。');
                if ($merged !== $text) $rawText = $text = $merged;
            } else {
                abort_unless(hash_equals($this->version($a, $row, $game, $open), $revision), 409, 'LINE_REVISION_STALE');
            }
            if ($workbench) {
                app(AnalystWorkbench::class)->assertWritable($id, $game);
            }
            $this->writeSubmission($a, $row, $state, $id, $kind, $text, $recommend, $open,
                $directMessage ? 'line_dm' : 'liff', $rawText, $requestId, $hash, $rawFile);
        }, 3); } catch (\Illuminate\Database\QueryException $e) { app(ManuscriptArchive::class)->unavailable(); }
    }

    public const AUTO_REASON = '自動上稿代班';

    /** Internal only. Caller holds game and assignment locks and has verified the draft/revision. */
    public function takeOver(PpbAssignment $a, array $draft): void
    {
        $id = 18;
        abort_unless(DB::transactionLevel() && $a->status === 'active' && in_array($a->kind, ['pick','bonus'], true)
            && (int) $a->current_analyst_id !== $id && (int) $a->current_analyst_id === (int) $a->original_analyst_id
            && !$a->substitutions()->exists() && !$this->open($a), 409);
        AssignmentEligibility::lock([$id], outgoing: [$a->current_analyst_id]);
        $state = $this->lockManuscriptState($a);
        $row = app(AssignmentManuscripts::class)->row($a, true);
        abort_unless($this->owns($row, $a, (int) $a->current_analyst_id)
            && trim($draft['title']) !== '' && trim($draft['body']) !== '', 409);
        abort_unless(app(SubmissionDeadline::class)->record($a, 2), 409);
        $this->writeSubmission($a, $row, $state, $id, 'short', $draft['body'], $draft['title'], true,
            'automatic', $draft['body'], (string) \Illuminate\Support\Str::uuid(),
            self::draftHash($draft['title'], $draft['body']), null, ['label' => $draft['label']]);
    }

    public static function draftHash(string $title, string $body): string
    {
        return hash('sha256', json_encode([$title, $body], JSON_THROW_ON_ERROR));
    }

    private function writeSubmission(PpbAssignment $a, ?object $row, ?object $state, int $id, string $kind,
        string $text, string $recommend, bool $open, string $source, string $rawText, string $requestId,
        string $hash, ?array $rawFile, array $meta = []): void
    {
        $game = $a->game;
        $automatic = $source === 'automatic';
        $absence = null;
        // PIP:443-459 / LLF:130-161 are short/BONUS paths; long is always an own assignment.
        if ($kind !== 'long' && $open) {
            $from = (int) $a->current_analyst_id;
            if ($from !== $id) {
                DB::table('ppb_substitutions')->insert(['assignment_id' => $a->id, 'from_analyst_id' => $from,
                    'to_analyst_id' => $id, 'performed_by_account_id' => null, 'reason' => $automatic ? self::AUTO_REASON : 'LINE 開放代班上傳', 'changed_at' => now()]);
                $subject = app(EvaluationSubjects::class)->forNative($from);
                $query = DB::table('ppb_evaluation_attendance')->where('subject_type', $subject['type'])
                    ->where('subject_id', $subject['id'])->where('game_id', $game->id);
                $old = $query->lockForUpdate()->first();
                $absence = ['before' => $old ? (array) $old : null, 'subject' => $subject, 'attendance_status' => 2];
                $attendance = ['attendance_status' => 2, 'waived_submission_id' => null, 'actor_id' => null,
                    'revision' => $old ? (int) $old->revision + 1 : 1, 'updated_at' => now()];
                // PIP:443-459 / LLF:145-161: substitution overwrites existing attendance.
                if ($old) {
                    if (!$automatic) $query->update($attendance); // Stage 2 already recorded the absence.
                }
                else $query->insert($attendance + ['subject_type' => $subject['type'], 'subject_id' => $subject['id'], 'game_id' => $game->id, 'created_at' => now()]);
                $a->update(['current_analyst_id' => $id]);
            }
        }
        $values = ['submitted_analyst_id' => $id, 'recommend_pick' => $kind === 'long' ? ($state?->wp_post_id ? $row?->recommend_pick : null) : $recommend, 'analysis_text' => $text,
            'status' => 'submitted', 'submitted_at' => now(), 'updated_at' => now(), 'last_edited_by_account_id' => null];
        if ($row) { DB::table('ppb_submissions')->where('id', $row->id)->update($values + ['assignment_id'=>$a->id]); $submissionId = $row->id; }
        else $submissionId = DB::table('ppb_submissions')->insertGetId($values + ['game_id' => $game->id,
            'assignment_id' => $a->id, 'submitted_analyst_id' => $id, 'kind' => $a->kind, 'content_body' => null,
            'legacy_source_pick_id' => null, 'created_at' => now()]);
        $this->syncState($a, $row, $state, $text);
        app(ManuscriptArchive::class)->record('assignment',$a->id,$id,$a->kind,$source,$rawText,$requestId,$rawFile);
        DB::table('ppb_manuscript_drafts')->where('assignment_id',$a->id)->where('analyst_id',$id)->delete();
        if ($row && $row->status === 'approved') LineAudit::event($game->id, 'line.reapproval_required', ['assignment_id' => $a->id, 'submission_id' => $submissionId]);
        DB::table('ppb_schedule_events')->insert(['game_id' => $game->id, 'actor_id' => null,
            'event' => 'line.manuscript_submitted', 'detail_json' => json_encode($meta + ['actor_boundary' => $automatic ? 'automatic' : 'line_analyst',
                'analyst_id' => $id, 'assignment_id' => $a->id, 'submission_id' => $submissionId,
                'request_id' => $requestId, 'payload_sha256' => $hash, 'absence' => $absence], JSON_THROW_ON_ERROR), 'created_at' => now()]);
    }

    public function lockManuscriptState(PpbAssignment $a): ?object
    {
        return DB::table('ppb_line_manuscript_states')->where('assignment_id', $a->id)->lockForUpdate()->first();
    }

    public function syncState(PpbAssignment $a, ?object $row, ?object $state, string $text, bool $admin = false): void
    {
        $hash = hash('sha256', $text);
        $metadata = ['content_sha256' => $hash, 'updated_at' => now()];
        if (!$admin) {
            $metadata['open_substitute'] = false;
            // Editing must not release an in-flight publication or erase its reconciliation state.
            if (!in_array($state?->wp_status, ['processing', 'scheduled', 'uncertain'], true)) {
                $metadata['wp_status'] = 'pending';
            }
        }
        if ($state?->content_sha256 !== $hash) {
            $metadata += ['score_typos' => null, 'score_tone' => null,
                'score_defaults_sha256' => trim($text) === '' ? null : $hash];
        }
        if ($row?->status === 'legacy_imported' && $row->legacy_source_pick_id && $a->kind !== 'long') {
            app(\App\Services\Ppb\PickResults::class)->inheritManual($a->game_id, $a->id, $row->legacy_source_pick_id);
        }
        if ($row && $row->status === 'legacy_imported' && $row->legacy_source_pick_id !== null && (!$state || !$state->legacy_source_pick_id)) {
            $metadata += ['legacy_source_pick_id' => $row->legacy_source_pick_id, 'source_analyst_id' => $row->submitted_analyst_id];
        }
        if ($state) DB::table('ppb_line_manuscript_states')->where('assignment_id', $a->id)->update($metadata);
        else DB::table('ppb_line_manuscript_states')->insert($metadata + ['assignment_id' => $a->id, 'created_at' => now()]);
    }
}
