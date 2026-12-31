<?php

namespace App\Services\Ppb;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class LongManuscripts
{
    private function catalog(): Builder
    {
        // V2 replacements can retain legacy_source_pick_id. The submission status
        // distinguishes those uploads from untouched imports.
        $assigned = DB::table('ppb_assignments as a')->where('a.kind', 'long')
            ->leftJoin('ppb_submissions as s', fn ($j) => $j->on('s.assignment_id', 'a.id')
                ->on('s.game_id', 'a.game_id')->where('s.kind', 'long'))
            ->where(fn ($q) => $q->whereNull('s.id')->orWhere('s.status', '!=', 'legacy_imported'))
            ->leftJoin('ppb_line_manuscript_states as m', 'm.assignment_id', 'a.id')
            ->selectRaw("'assignment' as type, a.id as subject, a.game_id, s.id as submission,
                s.submitted_analyst_id as analyst, s.submitted_at as uploaded, null as title,
                m.wp_status as status, m.wp_post_id as wp");

        $posts = DB::table('ppb_standalone_posts')->where('status', '!=', 'legacy_imported')
            ->selectRaw("'standalone', id, null, null, author_analyst_id, created_at, title, status, wp_post_id");

        $unassigned = DB::table('ppb_submissions')->whereNull('assignment_id')
            ->where('kind', 'long')->where('status', '!=', 'legacy_imported')
            ->selectRaw("'submission', id, game_id, id, submitted_analyst_id, submitted_at, null, null, null");

        $subjects = $assigned->unionAll($posts)->unionAll($unassigned);
        $latest = DB::table('ppb_manuscript_versions')
            ->where(fn ($q) => $q->where('subject_type', 'assignment')->where('kind', 'long'))
            ->orWhere(fn ($q) => $q->where('subject_type', 'standalone')->where('kind', 'standalone'))
            ->groupBy('subject_type', 'subject_id')->selectRaw('subject_type, subject_id, max(version_no) as latest');

        return DB::query()->fromSub($subjects, 'd')
            ->leftJoinSub($latest, 'lv', fn ($j) => $j->on('lv.subject_type', 'd.type')->on('lv.subject_id', 'd.subject'))
            ->leftJoin('ppb_manuscript_versions as v', fn ($j) => $j->on('v.subject_type', 'lv.subject_type')
                ->on('v.subject_id', 'lv.subject_id')->on('v.version_no', 'lv.latest'))
            ->leftJoin('ppb_games as g', 'g.id', 'd.game_id')
            ->leftJoin('ppb_analysts as n', 'n.id', DB::raw("case when d.type = 'standalone' then d.analyst else coalesce(v.analyst_id, d.analyst) end"))
            ->where(fn ($q) => $q->where('d.type', '!=', 'assignment')->orWhereNotNull('d.submission')->orWhereNotNull('v.id'))
            ->select('d.*', 'n.name', 'g.game_number', 'g.game_type', 'g.matchup_text', 'g.home_team', 'g.away_team',
                'v.published_wp_id', 'n.id as person_id', 'n.author_id', 'n.status as person_status')
            ->selectRaw('coalesce(v.created_at, d.uploaded) as uploaded_at, coalesce(g.recommended_at, d.uploaded) as dated');
    }

    public function listing(array $filters): array
    {
        $query = $this->catalog();
        if ($id = $filters['analyst'] ?? null) {
            $query->where('n.id', $id);
        }
        $term = trim($filters['q'] ?? '');
        if ($term !== '') {
            $query->where(function ($q) use ($term) {
                foreach (['n.name', 'd.title', 'g.matchup_text', 'g.home_team', 'g.away_team'] as $column) {
                    $q->orWhere($column, 'like', "%{$term}%");
                }
                if (preg_match('/^([GE]?)([0-9]+)$/i', $term, $match)) {
                    $q->orWhere(function ($game) use ($match) {
                        $game->where('g.game_number', $match[2]);
                        if ($match[1] !== '') {
                            $game->where('g.game_type', strtoupper($match[1]) === 'G' ? '=' : '!=', 1);
                        }
                    });
                }
            });
        }
        $rows = $query->orderByDesc('dated')->orderByDesc('uploaded_at')->orderBy('d.type')
            ->orderByDesc('d.subject')->paginate(20)->withQueryString()->through($this->present(...));

        return ['rows' => $rows, 'analysts' => DB::table('ppb_analysts')->orderBy('name')->pluck('name', 'id')];
    }

    public function detail(string $type, int $id): array
    {
        $row = $this->catalog()->where('d.type', $type)->where('d.subject', $id)
            ->addSelect('v.raw_text', 'v.adjusted_text', 'v.raw_file_name')->firstOrFail();
        $raw = $row->raw_text;
        if ($raw === null && $row->submission) {
            $raw = DB::table('ppb_submissions')->where('id', $row->submission)
                ->where('kind', 'long')->where('status', '!=', 'legacy_imported')->value('analysis_text');
        }

        return ['row' => $this->present($row), 'raw' => $raw, 'adjusted' => $row->adjusted_text, 'file' => $row->raw_file_name];
    }

    private function present(object $row): object
    {
        $row->date = $row->dated ? CarbonImmutable::parse($row->dated, 'UTC')->tz('Asia/Taipei')->format('Y/m/d') : '—';
        $row->time = $row->uploaded_at ? CarbonImmutable::parse($row->uploaded_at, 'UTC')->tz('Asia/Taipei')->format('Y/m/d H:i') : '—';
        $row->label = $row->type === 'standalone' ? ($row->title ?: '未命名獨立長文')
            : ($row->game_type == 1 ? 'G' : 'E').($row->game_number ?? '?').' '.($row->matchup_text ?: $row->away_team.' @ '.$row->home_team);
        $row->name ??= '—';
        $wp = $row->published_wp_id ?: ($row->status === 'published' ? $row->wp : null);
        $row->publication = $wp ? '已發布 · WP #'.$wp : match ($row->status) {
            'uncertain' => '發布狀態待確認', 'processing' => '發布中', default => '未發布',
        };

        if ($row->type === 'assignment' && $row->status === 'pending') {
            $row->blocked = Line\LongPublishNotice::blocked((object) [
                'id' => $row->person_id, 'status' => $row->person_status, 'author_id' => $row->author_id,
            ]) ?? '待核對稿件狀態及發布紀錄';
            $row->publication = ($wp ? "舊版 WP #$wp，最新稿" : '').'未發布 · '.$row->blocked;
        }

        return $row;
    }
}
