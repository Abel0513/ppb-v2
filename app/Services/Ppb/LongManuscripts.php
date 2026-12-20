<?php

namespace App\Services\Ppb;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

final class LongManuscripts
{
    // Keep the subject namespace in every lookup. Assignment and post IDs can coincide.
    private function versions(string $type, int $id): Builder
    {
        return DB::table('ppb_manuscript_versions')
            ->where('subject_type', $type)->where('subject_id', $id)
            ->where('kind', $type === 'assignment' ? 'long' : 'standalone');
    }

    // A LINE replacement can retain legacy_source_pick_id. Only suppress the
    // imported copy while its matching archived pick still supplies the row.
    private function submissions(): Builder
    {
        return DB::table('ppb_submissions as s')->where('s.kind', 'long')
            ->where(fn ($q) => $q->where('s.status', '!=', 'legacy_imported')
                ->orWhereNotExists(fn ($p) => $p->selectRaw('1')->from('ppb_legacy_pick_contents')
                    ->whereColumn('source_pick_id', 's.legacy_source_pick_id')
                    ->whereColumn('game_id', 's.game_id')->where('kind', 'long')))
            ->select('s.id', 's.assignment_id', 's.game_id', 's.submitted_analyst_id', 's.submitted_at', 's.status');
    }

    private function catalog(): Builder
    {
        $assigned = DB::table('ppb_assignments as a')->where('a.kind', 'long')
            ->leftJoinSub($this->submissions(), 's', fn ($j) => $j->on('s.assignment_id', 'a.id')->on('s.game_id', 'a.game_id'))
            ->leftJoin('ppb_line_manuscript_states as m', 'm.assignment_id', 'a.id')
            ->selectRaw("'assignment' as type, a.id as subject, a.game_id, s.id as submission,
                s.submitted_analyst_id as analyst, s.submitted_at as uploaded, null as title,
                case when s.status = 'legacy_imported' then 'legacy' else m.wp_status end as status, m.wp_post_id as wp, null as legacy");

        $posts = DB::table('ppb_standalone_posts')
            ->selectRaw("'standalone', id, null, null, author_analyst_id, created_at, title, status, wp_post_id, null");

        // Imported submissions are represented once by their source pick, including slot exceptions.
        $history = DB::table('ppb_legacy_pick_contents as p')->where('p.kind', 'long')
            ->leftJoin('ppb_submissions as s', fn ($j) => $j->on('s.legacy_source_pick_id', 'p.source_pick_id')
                ->on('s.game_id', 'p.game_id')->where('s.kind', 'long')->where('s.status', 'legacy_imported'))
            ->leftJoin('ppb_legacy_analyst_links as l', 'l.legacy_analyst_id', 'p.legacy_analyst_id')
            ->leftJoin('ppb_legacy_wp_articles as w', fn ($j) => $j->on('w.source_pick_id', 'p.source_pick_id')->on('w.game_id', 'p.game_id'))
            ->selectRaw("'legacy', p.source_pick_id, p.game_id, s.id, coalesce(s.submitted_analyst_id, l.analyst_id),
                s.submitted_at, null, 'legacy', w.wp_post_id, p.legacy_analyst_id");

        $unassigned = DB::query()->fromSub($this->submissions(), 's')->whereNull('s.assignment_id')
            ->selectRaw("'submission', s.id, s.game_id, s.id, s.submitted_analyst_id, s.submitted_at, null,
                case when s.status = 'legacy_imported' then 'legacy' end, null, null");

        $subjects = $assigned->unionAll($posts)->unionAll($history)->unionAll($unassigned);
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
                'v.version_no', 'v.source', 'v.published_wp_id')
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

    public function detail(string $type, int $id, ?int $number): array
    {
        $row = $this->catalog()->where('d.type', $type)->where('d.subject', $id)->firstOrFail();
        $versions = collect();
        $raw = $adjusted = $file = $url = null;
        if ($row->version_no !== null) {
            $query = $this->versions($type, $id);
            $versions = (clone $query)->orderByDesc('version_no')->pluck('version_no');
            $v = $query->where('version_no', $number ?? $row->version_no)
                ->firstOrFail(['version_no', 'analyst_id', 'source', 'created_at', 'raw_text', 'adjusted_text', 'raw_file_name', 'published_wp_id']);
            if ($v->version_no != $row->version_no) {
                $row->status = $row->wp = null;
                if ($type === 'assignment') {
                    $row->name = DB::table('ppb_analysts')->where('id', $v->analyst_id)->value('name');
                }
            }
            $row->version_no = $v->version_no;
            $row->uploaded_at = $v->created_at;
            $row->source = $v->source;
            $row->published_wp_id = $v->published_wp_id;
            $raw = $v->raw_text;
            $adjusted = $v->adjusted_text;
            $file = $v->raw_file_name;
        } else {
            abort_if($number !== null, 404);
            if ($row->submission) {
                $raw = DB::table('ppb_submissions')->where('id', $row->submission)->where('kind', 'long')->value('analysis_text');
            }
            if ($type === 'legacy') {
                $pick = DB::table('ppb_legacy_pick_contents')->where('source_pick_id', $id)->where('kind', 'long')->firstOrFail();
                $url = $pick->recommend_pick;
                $raw = $raw ?: $pick->short_analysis ?: DB::table('ppb_legacy_wp_articles')
                    ->where('game_id', $pick->game_id)->where('source_pick_id', $id)->value('body_text');
            }
        }
        $row = $this->present($row);

        return compact('row', 'versions', 'raw', 'adjusted', 'file', 'url');
    }

    private function present(object $row): object
    {
        $row->date = $row->dated ? CarbonImmutable::parse($row->dated, 'UTC')->tz('Asia/Taipei')->format('Y/m/d') : '—';
        $row->time = $row->uploaded_at ? CarbonImmutable::parse($row->uploaded_at, 'UTC')->tz('Asia/Taipei')->format('Y/m/d H:i') : '—';
        $row->label = $row->type === 'standalone' ? ($row->title ?: '未命名獨立長文')
            : ($row->game_type == 1 ? 'G' : 'E').($row->game_number ?? '?').' '.($row->matchup_text ?: $row->away_team.' @ '.$row->home_team);
        $row->name ??= $row->legacy ? '歷史分析師 #'.$row->legacy : '—';
        $row->origin = match ($row->source) {
            'line_dm', 'line' => 'LINE', 'liff' => 'LIFF', 'republish' => '重發', 'admin' => '後台',
            default => $row->status === 'legacy' ? '歷史匯入' : '未記錄',
        };
        $wp = $row->published_wp_id ?: (in_array($row->status, ['published', 'legacy'], true) ? $row->wp : null);
        $row->publication = $wp ? '已發布 · WP #'.$wp : match ($row->status) {
            'legacy', 'uncertain' => '發布狀態待確認', 'processing' => '發布中', default => '未發布',
        };

        return $row;
    }
}
