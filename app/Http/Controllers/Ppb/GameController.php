<?php
namespace App\Http\Controllers\Ppb;

use App\Services\Ppb\AnalystScheduleTags;
use App\Services\Ppb\AssignmentEligibility;
use App\Services\Ppb\Line\ShiftOffers;
use App\Http\Controllers\Controller;
use App\Models\PpbAnalyst;
use App\Models\PpbGame;
use App\Services\Ppb\Evaluation\EvaluationInputs;
use App\Services\Ppb\Evaluation\EvaluationSubjects;
use App\Services\Ppb\Evaluation\LocalEvaluationData;
use App\Services\Ppb\LegacyUnsettledCount;
use App\Services\Ppb\ScheduleManager;
use App\Services\Ppb\ScheduleVersion;
use App\Services\Ppb\SchedulePickDisplay;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/** PPB B1 | 2026-11-04 | Schedule UI; no WP posts are created here. */
class GameController extends Controller
{
    /**
     * ADM:645-831 scheduleOverview paging.
     * Page 1: every match when searching, otherwise every game from today 00:00 Taipei, ascending.
     * Later pages: the history (rows not on page 1), 7 distinct dates per page, newest dates first,
     * displayed ascending (_sortByTime ADM:2142-2156).
     * Pager: Think\Page($virtualTotal, $r) with r default 20 (ADM:646, 703-711).
     */
    private function scheduleOverview(Request $request, $games, string $matchNo, string $matchDate, bool $public): View
    {
        $search=$matchNo!=='' || $matchDate!=='';
        $todayUtc=CarbonImmutable::now('Asia/Taipei')->startOfDay()->utc()->format('Y-m-d H:i:s');
        $asc=fn($q)=>$q->reorder()->orderBy('recommended_at')->orderBy('game_type')->orderBy('game_number')->orderBy('id');
        $first=(clone $games)->when(!$search,fn($q)=>$q->where('recommended_at','>=',$todayUtc));
        $firstIds=$asc(clone $first)->pluck('id')->map(fn($id)=>(int)$id)->all();
        $firstCount=count($firstIds);
        $total=$search ? (clone $games)->count() : PpbGame::query()->count();
        $r=$request->query('r',20);
        $r=is_scalar($r) ? (int)$r : 0;
        if ($r===0) $r=20; // intval() of a non-number is 0; ThinkPHP Page treats 0 as its default.
        $remaining=$total-$firstCount;
        $virtualTotal=$firstCount<$r && $remaining>0 ? $r+$remaining : $total;
        $page=$request->query('p',1);
        $page=is_scalar($page) ? (int)$page : 0;
        if ($page===1) {
            $items=$asc(clone $first)->get();
        } else {
            $history=(clone $games)->when($firstIds!==[],fn($q)=>$q->whereIntegerNotInRaw('id',$firstIds));
            $dates=[];
            foreach ((clone $history)->reorder()->orderBy('recommended_at','desc')->pluck('recommended_at') as $at) {
                $d=CarbonImmutable::parse((string)$at,'UTC')->timezone('Asia/Taipei')->format('Y-m-d');
                if (!in_array($d,$dates,true)) $dates[]=$d;
            }
            $pageDates=$page>=2 ? array_slice($dates,($page-2)*7,7) : [];
            $items=collect();
            if ($page>=2 && $pageDates!==[]) {
                $start=CarbonImmutable::createFromFormat('!Y-m-d',end($pageDates),'Asia/Taipei')->utc()->format('Y-m-d H:i:s');
                $end=CarbonImmutable::createFromFormat('!Y-m-d',$pageDates[0],'Asia/Taipei')->addDay()->utc()->format('Y-m-d H:i:s');
                $items=$asc((clone $history)->where('recommended_at','>=',$start)->where('recommended_at','<',$end))->get();
            }
        }
        // ADM:798-807: has_long = the game has an is_long pick (imported long picks or an active long assignment).
        $ids=$items->pluck('id')->all();
        $longIds=[];
        if ($ids!==[]) {
            if (Schema::hasTable('ppb_legacy_pick_contents')) $longIds=DB::table('ppb_legacy_pick_contents')->whereIn('game_id',$ids)->where('kind','long')->pluck('game_id')->all();
            $longIds=array_merge($longIds,DB::table('ppb_assignments')->whereIn('game_id',$ids)->where('kind','long')->where('status','active')->pluck('game_id')->all());
        }
        $longIds=array_fill_keys(array_map('intval',$longIds),true);
        foreach ($items as $game) $game->setAttribute('overview_has_long',isset($longIds[(int)$game->id]));
        $size=max(1,$r);
        $games=new \Illuminate\Pagination\LengthAwarePaginator($items,max(0,$virtualTotal),$size,max(1,$page),['path'=>$request->url(),'pageName'=>'p']);
        $games->appends($request->except('p'));
        $matchNo=$matchNo; $matchDate=$matchDate;
        return view($public ? 'ppb.public-overview' : 'ppb.legacy-admin.overview', compact('games','matchNo','matchDate','public') + ['resultCount'=>$total]);
    }

    public function index(Request $request): View {
        // The modal follows the redirect inside its iframe before the parent loads the schedule.
        if ($request->routeIs('ppb.games.index') && $request->session()->get('game_edit_modal')) {
            $request->session()->keep('status');
        }
        $readOnly = $request->routeIs('ppb.games.readonly');
        $public = $request->routeIs('ppb.public.overview');
        $overview = $public || $request->routeIs('ppb.schedule.overview');
        $matchNo=trim((string)$request->query('match_no',''));
        $matchDate=trim((string)$request->query('match_date',''));
        // PPB PG2 2026-11-05 | No default month filter: 2026-10-15+ and future schedules are visible.
        // An explicit ?month=YYYY-MM remains supported for bookmarked links.
        $month=trim((string)$request->query('month',''));
        if ($month!=='' && !preg_match('/^20\d\d-(0[1-9]|1[012])$/',$month)) $month='';
        // When searching an explicit date, use its month instead of the previous hidden filter.
        if (preg_match('/^20\d{2}-(0[1-9]|1[0-2])-([0-3]\d)$/',$matchDate) &&
            checkdate((int)substr($matchDate,5,2),(int)substr($matchDate,8,2),(int)substr($matchDate,0,4))) {
            $month=substr($matchDate,0,7);
        }
        $type=(string)$request->query('type','');
        $status=(string)$request->query('status','');
        $dateValid=$matchDate!=='' && preg_match('/^20\d{2}-(0[1-9]|1[0-2])-([0-3]\d)$/',$matchDate)
            && checkdate((int)substr($matchDate,5,2),(int)substr($matchDate,8,2),(int)substr($matchDate,0,4));
        $codeValid=$matchNo!=='' && preg_match('/^([GE])([1-9]\d{0,5})$/i',$matchNo,$codeParts);
        $games=PpbGame::query()->when(!$overview,fn($q)=>$q->with(['assignments.currentAnalyst','submissions']))
            ->withCount(['assignments','submissions','publications'])
            ->when($month!=='',fn($q)=>$q->where('month_key',$month))
            ->when(in_array($type,['1','2'],true),fn($q)=>$q->where('game_type',(int)$type))
            ->when(in_array($status,['scheduled','completed','cancelled'],true),fn($q)=>$q->where('status',$status));
        if ($overview && $matchNo!=='') {
            // ADM:654-663 scheduleOverview: only a G/E prefix filters (game_type + intval of the rest); any other text is ignored.
            $prefix=strtoupper(substr($matchNo,0,1));
            if ($prefix==='G' || $prefix==='E') $games->where('game_type',$prefix==='G'?1:2)->where('game_number',(int)substr($matchNo,1));
        } elseif ($matchNo!=='') {
            if (!$codeValid) $games->whereRaw('1=0');
            else {
                $t=strtoupper($codeParts[1])==='G'?1:2;
                $n=(int)$codeParts[2];
                $games->where('game_type',$t)->where(function($q)use($n){$q->where('active_number',$n)->orWhere('game_number',$n);});
            }
        }
        if ($matchDate!=='') {
            if (!$dateValid) $games->whereRaw('1=0');
            else {
                $start=CarbonImmutable::createFromFormat('!Y-m-d H:i',$matchDate.' 00:00','Asia/Taipei')->utc();
                $end=$start->addDay();
                $games->where('recommended_at','>=',$start->format('Y-m-d H:i:s'))
                    ->where('recommended_at','<',$end->format('Y-m-d H:i:s'));
            }
        }
        // PPB PG8 | 2026-11-05 | Legacy future-first unlimited first page; past pages of 10.
        // The old shift(): p=1 is ALL games from the current local day at 00:00,
        // ordered ascending. History uses DESC 10-row batches, displayed ASC.
        // When there are no current or future games, history starts at p=1.
        // Filtered searches/bookmarked month/type/status retain the existing 10-row pager.
        $legacyList=config('ppb_legacy_listing');
        if (!is_array($legacyList) || ($legacyList['order'] ?? null)!==[
                ['recommended_at','desc'], ['game_type','desc'], ['game_number','desc']
            ] || (int)($legacyList['per_page']??0)!==10) {
            throw new \RuntimeException('Legacy schedule list config changed unexpectedly.');
        }
        $perPage=(int)$legacyList['per_page'];
        $sortAsc=static function($a,$b): int {
            return strcmp((string)$a->getRawOriginal('recommended_at'),(string)$b->getRawOriginal('recommended_at'))
                ?: ((int)$a->game_type <=> (int)$b->game_type)
                ?: ((int)$a->game_number <=> (int)$b->game_number)
                ?: ((int)$a->id <=> (int)$b->id);
        };
        if ($overview) return $this->scheduleOverview($request, $games, $matchNo, $matchDate, $public);
        // The badge targets a stable ID, even when multiple historical games share a display code.
        $targeted = $request->routeIs('ppb.games.index') && $request->has('game_id');
        if ($targeted) {
            $id = filter_var($request->query('game_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            $games->whereKey($id ?: 0);
        }
        $filtered=$targeted || $matchNo!=='' || $matchDate!=='' || $month!==''
            || in_array($type,['1','2'],true)
            || in_array($status,['scheduled','completed','cancelled'],true);
        if ($filtered) {
            foreach ($legacyList['order'] as $pair) $games->orderBy($pair[0],$pair[1]);
            $games=$games->orderBy('id','desc')
                ->paginate($perPage,['*'],'p')->withQueryString();
            $games->setCollection($games->getCollection()->sort($sortAsc)->values());
        } else {
            // Source is UTC in V2; old ThinkPHP compares local start of TODAY.
            $todayUtc=CarbonImmutable::now('Asia/Taipei')->startOfDay()->utc()->format('Y-m-d H:i:s');
            $future=(clone $games)->where('recommended_at','>=',$todayUtc);
            $history=(clone $games)->where('recommended_at','<',$todayUtc);
            $futureItems=(clone $future)->reorder()->orderBy('recommended_at')
                ->orderBy('game_type')->orderBy('game_number')->orderBy('id')->get();
            $futureCount=$futureItems->count();
            $historyCount=(clone $history)->count();
            $total=(clone $games)->count();
            if ($futureCount+$historyCount!==$total) {
                throw new \RuntimeException('Schedule date partition would omit a row.');
            }
            $rawPage=$request->query('p','1');
            $page=is_scalar($rawPage)?max(1,(int)$rawPage):1;
            if ($page===1 && $futureCount>0) {
                $items=$futureItems;
            } else {
                $historyPage=$page-($futureCount>0 ? 1 : 0);
                $items=(clone $history)->reorder()->orderBy('recommended_at','desc')
                    ->orderBy('game_type','desc')->orderBy('game_number','desc')
                    ->orderBy('id','desc')->offset(($historyPage-1)*$perPage)->limit($perPage)
                    ->get()->sort($sortAsc)->values();
            }
            $virtualTotal=$futureCount>0 && $historyCount>0
                ? $perPage+$historyCount : $total;
            // An unlimited today+ page with no history is the only page.
            $paginatorSize=$historyCount===0 ? max($perPage,$futureCount) : $perPage;
            $games=new \Illuminate\Pagination\LengthAwarePaginator(
                $items,$virtualTotal,$paginatorSize,$page,
                ['path'=>$request->url(),'pageName'=>'p']
            );
            $games->appends($request->except('p'));
        }
        if ($overview) {
            $resultCount = $total ?? $games->total();
            return view($public ? 'ppb.public-overview' : 'ppb.legacy-admin.overview',
                compact('games','matchNo','matchDate','resultCount','public'));
        }
        $ids=$games->getCollection()->pluck('reviewer_analyst_id')->filter()->unique()->values();
        $reviewers=$ids->isEmpty()?collect():PpbAnalyst::whereIn('id',$ids)->get()->keyBy('id');
        // PPB INS2 | Compute every VISIBLE card boundary once, without changing PG8 ordering.
        // Blocked boundaries still render a tiny, explanatory control; safe ones open the
        // existing create modal. All SQL below is SELECT; ScheduleManager rechecks on POST.
        $insertGaps=[];
        $visible=$games->getCollection()->values();
        if (!$readOnly && auth('ppb')->user()?->hasPpbPermission('schedules.manage')) {
            $scopes=[];
            $todayMonth=CarbonImmutable::now('Asia/Taipei')->format('Y-m');
            for ($i=1;$i<$visible->count();$i++) {
                $before=$visible->get($i-1);
                $after=$visible->get($i);
                $state=['safe'=>false,'reason'=>''];
                if ($before->month_key!==$after->month_key ||
                    (int)$before->game_type!==(int)$after->game_type) {
                    $state['reason']='前後賽事的月份或 G／E 類型不同，無法共用一個插入編號。';
                } elseif ($after->month_key<$todayMonth) {
                    $state['reason']='這個月份已經結束，新建賽事的推薦時間必須在未來。';
                } elseif ($before->status==='cancelled' || $after->status==='cancelled' ||
                    !$before->active_number || !$after->active_number) {
                    $state['reason']='此間隔含已取消或無現行編號的賽事，無法判定安全插入位置。';
                } elseif ((int)$before->active_number >= (int)$after->active_number) {
                    $state['reason']='目前卡片日期順序與 G／E 編號順序不同，請選擇同類型的連續編號。';
                } else {
                    $scopeKey=$after->month_key.':'.$after->game_type;
                    if (!isset($scopes[$scopeKey])) {
                        $byNumber=[];
                        // Includes hidden/off-page and WP-number-reserving cancelled rows.
                        $rows=PpbGame::query()->where('month_key',$after->month_key)
                            ->where('game_type',$after->game_type)
                            ->whereNotNull('active_number')->get();
                        foreach ($rows as $row) $byNumber[(int)$row->active_number]=$row;
                        $scopes[$scopeKey]=$byNumber;
                    }
                    $byNumber=$scopes[$scopeKey];
                    // A natural free number can be used after the previous game without
                    // touching the following WP-held game (important for MG4 imports).
                    $hasGap=(int)$after->active_number>(int)$before->active_number+1;
                    $position=$hasGap?'after':'before';
                    $anchor=$hasGap?$before:$after;
                    $target=$hasGap ? (int)$before->active_number+1 : (int)$after->active_number;
                    $cursor=$target;
                    $blocked='';
                    while (isset($byNumber[$cursor])) {
                        $moving=$byNumber[$cursor];
                        if ($moving->status==='cancelled' || $moving->hasVerifiedWp()) {
                            $blocked='此位置後方含已發布 WP、已取消且保留編號的賽事，不可順延。';
                            break;
                        }
                        if ($moving->hasUnresolvedWp()) {
                            $blocked='此位置後方有 WP 發布狀態待查的賽事，暫不能改號。';
                            break;
                        }
                        if ($moving->hasRenumberBlockingHistory()) {
                            $blocked='此位置後方有投稿、代班或歷史例外，不能安全順延。';
                            break;
                        }
                        $cursor++;
                    }
                    if ($blocked!=='') $state['reason']=$blocked;
                    else {
                        $state['safe']=true;
                        $state['position']=$position;
                        $state['anchor_id']=$anchor->id;
                    }
                }
                $insertGaps[(int)$after->id]=$state;
            }
        }
        // Combine verified V2 article URLs with the existing legacy selection. Never link a post ID.
        // Preserve all WP state and number-lock decisions in the existing backend.
        // One batched read per source, not per game. No content bodies or DB writes.
        $longArticleLinks=[];
        $visibleGameIds=$games->getCollection()->pluck('id')->map(static fn($id)=>(int)$id)->all();
        if ($visibleGameIds!==[]) {
            $safeLongUrl=static function ($raw): ?string {
                $url=trim((string)$raw);
                if ($url==='' || strlen($url)>500 || !filter_var($url,FILTER_VALIDATE_URL)) return null;
                if (preg_match('/[\\\\\x00-\x1f\x7f]/',$url)) return null;
                $parts=parse_url($url);
                if (!is_array($parts) || strtolower((string)($parts['scheme']??''))!=='https') return null;
                if (isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) return null;
                if (!in_array(strtolower((string)($parts['host']??'')),['csdatw.com','www.csdatw.com'],true)) return null;
                return $url;
            };
            $legacyUrls=[];
            $legacyLinks=[];
            foreach (DB::table('ppb_legacy_pick_contents')->whereIn('game_id',$visibleGameIds)
                ->where('kind','long')->orderBy('source_pick_id')
                ->get(['game_id','recommend_pick']) as $item) {
                $url=$safeLongUrl($item->recommend_pick);
                if ($url!==null) $legacyUrls[(int)$item->game_id][$url]=true;
            }
            foreach ($legacyUrls as $id=>$urls) {
                // Do not guess when one legacy game references multiple distinct URLs.
                if (count($urls)===1) $legacyLinks[$id]=array_key_first($urls);
            }
            $verifiedUrls=[];
            foreach (DB::table('ppb_legacy_wp_articles')->whereIn('game_id',$visibleGameIds)
                ->orderBy('source_pick_id')->get(['game_id','wp_link']) as $article) {
                $url=$safeLongUrl($article->wp_link);
                if ($url!==null) $verifiedUrls[(int)$article->game_id][$url]=true;
            }
            foreach ($verifiedUrls as $id=>$urls) {
                if (count($urls)===1) $legacyLinks[$id]=array_key_first($urls);
                else unset($legacyLinks[$id]);
            }
            // The index already eager-loads submissions. Preserve distinct legacy links as well.
            foreach ($games->getCollection() as $game) {
                $urls = [];
                foreach ($game->submissions as $submission) {
                    if ($submission->kind !== 'long') continue;
                    $url = $safeLongUrl($submission->recommend_pick);
                    if ($url !== null) $urls[$url] = true;
                }
                if (isset($legacyLinks[$game->id])) $urls[$legacyLinks[$game->id]] = true;
                $longArticleLinks[$game->id] = array_keys($urls);
            }
        }
        $deletionBlocks=[];
        if(!$readOnly && auth('ppb')->user()?->hasPpbPermission('schedules.manage'))
            $deletionBlocks=app(ScheduleManager::class)->deletionBlockReasons($visible);
        $pickDisplay = app(\App\Services\Ppb\SchedulePickDisplay::class)->load($visible);
        $offers = app(ShiftOffers::class)->load($visible->flatMap(fn ($game) => $game->assignments->all()));
        return view('ppb.games-index',compact('offers','deletionBlocks','pickDisplay','games','month','type','status','matchNo','matchDate','reviewers','insertGaps','longArticleLinks','readOnly'));
    }
    private function formData(?PpbGame $game): array {
        $scheduleTags = AnalystScheduleTags::options();
        $analysts=PpbAnalyst::query()->where('status','active')->whereIn('user_type',AssignmentEligibility::WRITERS)->orderBy('name')
            ->get($scheduleTags ? ['id','name','display_name','schedule_visible'] : ['id','name','display_name']);
        $writerTags = $scheduleTags ? AnalystScheduleTags::forAnalysts($analysts->modelKeys()) : [];
        $reviewers=PpbAnalyst::query()->where('status','active')->whereIn('user_type',AssignmentEligibility::REVIEWERS)->orderBy('name')
            ->get(['id','name','display_name']);
        $date = old('match_date') ?? request()->query('match_date');
        $date = is_string($date) && preg_match('/^20\d{2}-\d{2}-\d{2}$/D', $date)
            && checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))
            ? CarbonImmutable::parse($date, 'Asia/Taipei')->startOfDay()
            : ($game?->recommended_at?->toImmutable()->tz('Asia/Taipei')->startOfDay() ?? CarbonImmutable::today('Asia/Taipei'));
        $fixtureId = (int) old('fixture_id', $game?->fixture_id);
        $fixtures = $this->fixturesForDate($date, $fixtureId);
        $absences = $this->absenceCounts();
        $selected=[];
        $lockedSlots=[];
        if($game) {
            $game->loadMissing('assignments');
            $lockedSlots=app(ShiftOffers::class)->lockedSlots($game->assignments);
            foreach ($game->assignments->where('status', 'active')->whereIn('kind',['pick','bonus','long']) as $a) {
                if($a->kind==='pick' && $a->slot_no) $selected['short'][$a->slot_no]=$a->current_analyst_id;
                elseif($a->kind==='bonus') $selected['bonus']=$a->current_analyst_id;
                elseif($a->kind==='long') $selected['long']=$a->current_analyst_id;
            }
        }
        $anchors=PpbGame::query()->whereNotNull('active_number')->where('status','!=','cancelled')
            ->where('month_key','>=',now('Asia/Taipei')->subMonths(2)->format('Y-m'))
            ->orderBy('game_type')->orderBy('game_number')->limit(1000)->get(['id','game_type','game_number','matchup_text','month_key']);
        // ADM:1521-1546: edit modal prefills the exact current manuscript values.
        $slotContent=$game?app(\App\Services\Ppb\Line\AssignmentManuscripts::class)->forGame($game->id):[];
        return compact('scheduleTags','writerTags','lockedSlots','analysts','reviewers','fixtures','selected','anchors','absences','slotContent');
    }
    private function fixturesForDate(CarbonImmutable $date, int $selectedId)
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('ppb_sport_fixtures')) return collect();
        $fixtures = DB::table('ppb_sport_fixtures')
            ->where(fn ($query) => $query->whereBetween('starts_at', [
                $date->subDay()->utc()->toDateTimeString(), $date->addDays(4)->utc()->toDateTimeString(),
            ])->orWhereNull('starts_at'))
            ->orderByRaw('CASE WHEN starts_at >= ? AND starts_at < ? THEN 0 WHEN starts_at IS NULL THEN 2 ELSE 1 END',
                [$date->utc()->toDateTimeString(), $date->addDay()->utc()->toDateTimeString()])
            ->orderBy('starts_at')->orderBy('sport')->orderBy('id')->get();
        $filter=app(\App\Services\Ppb\Schedule\VerifiedFixtureFilter::class);$keys=$filter->verifiedKeys();
        $fixtures=$fixtures->filter(fn($r)=>$filter->accepts($r,$keys))->values();
        if ($selectedId && !$fixtures->contains('id', $selectedId)) {
            $selected = DB::table('ppb_sport_fixtures')->where('id', $selectedId)->first();
            if ($selected) $fixtures->push($selected);
        }
        // Identity is the actual match, never the imported row/source number. Prefer an
        // existing selection within its group so editing never silently rebinds its ID.
        $key = fn ($row) => json_encode([$row->sport, $row->league, $row->away_team, $row->home_team, $row->starts_at], JSON_THROW_ON_ERROR);
        $selected = $selectedId ? $fixtures->firstWhere('id', $selectedId) : null;
        $seen = []; $unique = [];
        foreach ($fixtures as $fixture) {
            $identity = $key($fixture);
            if (isset($seen[$identity])) continue;
            $seen[$identity] = true;
            $unique[] = $selected && $key($selected) === $identity ? $selected : $fixture;
        }
        $result = collect($unique)->take(300)->values();
        if ($selected && !$result->contains('id', $selectedId)) $result->push($selected);
        return $result;
    }

    public function unsettledCount(LegacyUnsettledCount $legacy): JsonResponse
    {
        try {
            $data = $legacy->snapshot();
        } catch (\Throwable $error) {
            report($error);
            try {
                // Same ADM:3614-3666 rule over V2 data when the old-site read is unavailable.
                $data = $legacy->localSnapshot();
            } catch (\Throwable $local) {
                report($local);
                $data = ['count' => null, 'games' => []];
            }
        }

        return response()->json($data, 200, ['Cache-Control' => 'private, no-store']);
    }

    private function absenceCounts(): array
    {
        try {
            return $this->computeAbsenceCounts();
        } catch (\Throwable $error) {
            // The absence suffix is advisory; never break the schedule form over it.
            report($error);

            return [];
        }
    }

    private function computeAbsenceCounts(): array
    {
        $start = CarbonImmutable::now('Asia/Taipei')->startOfMonth();
        $end = $start->addMonth();
        $maps = app(EvaluationSubjects::class)->mappings();
        $counts = [];
        if (Schema::hasTable('ppb_evaluation_attendance')) {
            $data = app(LocalEvaluationData::class);
            $inputs = app(EvaluationInputs::class);
            $native = collect($inputs->attendanceRows($data->records($start, $end, true), $data->corrections($start, $end)));
            $normalize = fn ($row) => $row['subject_type'] === 'v2' ? $row['subject_id'] : ($maps[$row['subject_id']] ?? null);
            $counts = $native->filter(fn ($row) => $normalize($row) !== null)
                ->keyBy(fn ($row) => $row['gid'].':'.$normalize($row))
                ->filter(fn ($row) => $row['attendance_status'] === 2)->countBy($normalize)->all();
        }

        return $counts;
    }

    public function formOptions(Request $request): JsonResponse
    {
        $input = $request->validate(['date' => ['required', 'date_format:Y-m-d'], 'fixture_id' => ['nullable', 'integer', 'min:1']]);
        $date = CarbonImmutable::createFromFormat('!Y-m-d', $input['date'], 'Asia/Taipei');
        $fixtures = $this->fixturesForDate($date, (int) ($input['fixture_id'] ?? 0))->map(fn ($fixture) => [
            'id' => $fixture->id, 'sport' => $fixture->sport, 'stamp'=>\App\Services\Ppb\Schedule\FixtureIdentity::stamp($fixture),
            'label' => \App\Services\Ppb\Schedule\FixtureLabel::format($fixture),
        ]);
        return response()->json(['fixtures' => $fixtures, 'absences' => (object) $this->absenceCounts()],
            200, ['Cache-Control' => 'private, no-store']);
    }

    /** Authenticated read-only lookup: insert anchor choices for any selected month. */
    public function anchors(Request $request): JsonResponse {
        $data=$request->validate([
            'month'=>['required','date_format:Y-m'],
            'type'=>['required',Rule::in(['1','2',1,2])],
        ]);
        $rows=PpbGame::query()->where('month_key',$data['month'])
            ->where('game_type',(int)$data['type'])->whereNotNull('active_number')
            ->where('status','!=','cancelled')->orderBy('active_number')
            ->limit(500)->get(['id','game_number','matchup_text']);
        return response()->json(['items'=>$rows]);
    }
    public function create(): View { return view('ppb.games-form',array_merge(['game'=>null],$this->formData(null))); }
    public function edit(PpbGame $game): View {
        abort_if($game->status==='cancelled',422,'已取消賽事只能查看歷史。');
        // Capture the revision before reading form values so a concurrent upload cannot validate stale text.
        $game->load('submissions');
        return view('ppb.games-form',array_merge(compact('game'),$this->formData($game)));
    }
    public function show(PpbGame $game): View {
        $game->load(['assignments.originalAnalyst:id,name,display_name',
            'assignments.currentAnalyst:id,name,display_name',
            'assignments.substitutions.fromAnalyst:id,name',
            'assignments.substitutions.toAnalyst:id,name']);
        $events=DB::table('ppb_schedule_events')->where('game_id',$game->id)
            ->orderByDesc('id')->limit(20)->get();
        return view('ppb.games-show',compact('game','events'));
    }
    // Owner 2026-12-14 §2: distinguish an unchecked box from omitted disabled controls.
    private function longVisibility(Request $request,?PpbGame $game):bool {
        if($request->has('has_long_article'))return $request->boolean('has_long_article');
        if($request->has('has_long_article_present'))return false;
        return (bool)$game?->has_long_article;
    }
    private function validateInputs(Request $request,?PpbGame $game=null): array {
        $v=$request->validate([
            'game_type'=>['required',Rule::in(['1','2',1,2])],
            'match_date'=>['required','date_format:Y-m-d'],
            'match_time'=>['required',Rule::in(['11:00','16:00'])],
            'matchup_mode'=>['required',Rule::in(['manual','fixture'])],
            'fixture_id'=>['nullable','integer','exists:ppb_sport_fixtures,id'],
            'fixture_stamp'=>['nullable'],
            'manual_league'=>['nullable','string','max:50'],
            'manual_matchup'=>['nullable','string','max:255'],
            'play_type'=>['required',Rule::in(['1','2','3','4','5',1,2,3,4,5])],
            'play_value'=>['nullable','string','max:160'],
            'market_type'=>['nullable',Rule::in(['1','2',1,2])],
            'special_play'=>['nullable','string','max:160'],
            'manual_play'=>['nullable','string','max:160'],
            'reviewer_analyst_id'=>['nullable','integer',Rule::exists('ppb_analysts','id')->where('status','active')->whereIn('user_type',AssignmentEligibility::REVIEWERS)],
            'has_long_article'=>['nullable','boolean'],
            'short'=>['nullable','array'],
            'short.*'=>['nullable','integer',Rule::exists('ppb_analysts','id')->where('status','active')->whereIn('user_type',AssignmentEligibility::WRITERS)],
            'bonus_id'=>['nullable','integer',Rule::exists('ppb_analysts','id')->where('status','active')->whereIn('user_type',AssignmentEligibility::WRITERS)],
            'long_id'=>['nullable','integer',Rule::exists('ppb_analysts','id')->where('status','active')->whereIn('user_type',AssignmentEligibility::WRITERS)],
            'starts_local'=>['nullable','date_format:Y-m-d\TH:i'],
            'position'=>['nullable',Rule::in(['append','before','after'])],
            'anchor_id'=>['nullable','integer','exists:ppb_games,id'],
            'notes'=>['nullable','string','max:3000'],
            'lottery_no'=>['nullable','string','max:255'],
        ]);
        $dt=CarbonImmutable::createFromFormat('!Y-m-d H:i', $v['match_date'].' '.$v['match_time'],'Asia/Taipei');
        if (!$dt || $dt->format('Y-m-d')!==$v['match_date'] || $dt->format('H:i')!==$v['match_time']) {
            throw ValidationException::withMessages(['match_date'=>'請選擇有效日期與時段。']);
        }
        if (!$game || ($game->recommended_at && !$game->recommended_at->equalTo($dt->utc()))) {
            if ($dt->lessThanOrEqualTo(CarbonImmutable::now('Asia/Taipei'))) {
                throw ValidationException::withMessages(['match_date'=>'推薦時間必須大於目前時間']);
            }
        }
        $short=[];
        foreach(range(1,5) as $n) $short[$n]=!empty($v['short'][$n])?(int)$v['short'][$n]:null;
        if(ScheduleManager::newDuplicate($short, $game?->assignments)) {
            throw ValidationException::withMessages(['short'=>'同一場的短文五個名額不得重複指派同一位分析師。']);
        }
        $hasLong=$this->longVisibility($request,$game);
        // Old add/edit modals require analyst_name1-5, analyst_nameb and reviewer (add 243-345, edit 95-343);
        // the long analyst is required while 開長文 is checked (add modal JS 380-387). Old backend has no message for these.
        $required=[];
        foreach(range(1,5) as $n) if($short[$n]===null) $required['short.'.$n]='請選擇短文分析師 '.$n.'。';
        if(empty($v['bonus_id'])) $required['bonus_id']='請選擇 BONUS 分析師。';
        if(empty($v['reviewer_analyst_id'])) $required['reviewer_analyst_id']='請選擇核稿人員。';
        // Edit: a legacy long article that is not linked to an assignment shows an empty long select; ADM:1430 treats that
        // empty author as "keep", so it is only required when the game has no stored long author at all.
        $storedLong=$game && (DB::table('ppb_assignments')->where('game_id',$game->id)->where('kind','long')->where('status','active')->exists()
            || (Schema::hasTable('ppb_legacy_pick_contents') && DB::table('ppb_legacy_pick_contents')->where('game_id',$game->id)->where('kind','long')->exists()));
        if($hasLong && empty($v['long_id']) && !$storedLong) $required['long_id']='請選擇長文分析師。';
        if($required) throw ValidationException::withMessages($required);
        $slots=['short'=>$short,'bonus'=>!empty($v['bonus_id'])?(int)$v['bonus_id']:null,
            'long'=>$hasLong && !empty($v['long_id'])?(int)$v['long_id']:null];
        $mode=$v['matchup_mode'];
        if($mode==='fixture') {
            if(empty($v['fixture_id'])) throw ValidationException::withMessages(['fixture_id'=>'請選擇既有賽事。']);
            $fixture=DB::table('ppb_sport_fixtures')->where('id',$v['fixture_id'])->first();
            if(!$fixture) throw ValidationException::withMessages(['fixture_id'=>'對戰賽程已不存在。']);
            $league=$fixture->league;
            $matchup=$fixture->matchup_text;
            $sport=mb_substr((string)$fixture->sport,0,20);
            $home=$fixture->home_team ?: '—'; $away=$fixture->away_team ?: '—';
            if(mb_strlen((string)$league)>50) throw ValidationException::withMessages(['fixture_id'=>'聯賽名稱超出可儲存長度。']);
            $fixtureId=$fixture->id;
            $matchChanged = !$game || $game->matchup_mode !== 'fixture' || (int) $game->fixture_id !== (int) $fixtureId
                || !$game->recommended_at?->equalTo($dt->utc())
                || $game->sport !== $sport || $game->league !== ($league ?: null) || $game->home_team !== $home || $game->away_team !== $away
                || $game->matchup_text !== ScheduleManager::matchupText($league,$matchup);
            if ($matchChanged && (!$game || (int)$game->fixture_id !== (int)$fixtureId || $game->matchup_mode !== 'fixture')) {
                $filter=app(\App\Services\Ppb\Schedule\VerifiedFixtureFilter::class);
                if(!$filter->accepts($fixture,$filter->verifiedKeys()) || !hash_equals(\App\Services\Ppb\Schedule\FixtureIdentity::stamp($fixture),(is_string($v['fixture_stamp']??null)?$v['fixture_stamp']:'')))
                    throw ValidationException::withMessages(['fixture_id'=>'賽程已更新，請重新整理後選擇']);
            }
            if ($matchChanged) {
                if (!$fixture->starts_at) throw ValidationException::withMessages(['fixture_id' => '此賽程尚未提供開賽時間，無法確認晚於推薦時間；請先補齊賽程或改用手動填寫。']);
                if (CarbonImmutable::parse($fixture->starts_at, 'UTC')->lte($dt->utc())) {
                    throw ValidationException::withMessages(['fixture_id' => '所選賽程的開賽時間必須晚於推薦時間，請重新選擇賽程或推薦時段。']);
                }
            }
        } else {
            $league=trim((string)($v['manual_league']??''));
            $matchup=trim((string)($v['manual_matchup']??''));
            if($league==='' && $matchup==='') throw ValidationException::withMessages(['manual_matchup'=>'手動填寫時，聯賽或對戰組合至少填一個']);
            [$away,$home]=array_pad(array_map('trim',explode('@',$matchup,2)),2,'—');
            $home=$home!==''?$home:'—'; $away=$away!==''?$away:'—';
            $sport='other'; $fixtureId=null;
        }
        if(mb_strlen(ScheduleManager::matchupText($league,$matchup))>255) {
            throw ValidationException::withMessages(['manual_matchup'=>'對戰組合內容過長。']);
        }
        $play = $this->playFields($v);
        $start=$mode === 'fixture' && $fixture->starts_at ? CarbonImmutable::parse($fixture->starts_at, 'UTC') : null;
        // An edit pre-fills the saved time at minute precision. When the binding changes,
        // that unchanged prefill is not a new override of the newly selected fixture.
        $unchangedPrefill = $game && $mode === 'fixture' && (int) $game->fixture_id !== (int) $fixtureId
            && $game->starts_at && ($v['starts_local'] ?? '') === $game->starts_at->toImmutable()->tz('Asia/Taipei')->format('Y-m-d\TH:i');
        if(!empty($v['starts_local']) && !$unchangedPrefill) {
            $start=CarbonImmutable::createFromFormat('!Y-m-d\TH:i',$v['starts_local'],'Asia/Taipei');
            if(!$start || $start->format('Y-m-d\TH:i')!==$v['starts_local']) {
                throw ValidationException::withMessages(['starts_local'=>'實際開賽時間格式錯誤。']);
            }
        }
        $fields=[
            'month_key'=>$dt->format('Y-m'),'game_type'=>(int)$v['game_type'],
            'recommended_at'=>$dt->utc()->format('Y-m-d H:i:s'),
            'starts_at'=>$start?->utc()->format('Y-m-d H:i:s'),
            'matchup_mode'=>$mode,'matchup_text'=>ScheduleManager::matchupText($league,$matchup),
            'fixture_id'=>$fixtureId,'league'=>$league?:null,'sport'=>$sport,
            'home_team'=>$home,'away_team'=>$away,
            ...$play,
            'reviewer_analyst_id'=>!empty($v['reviewer_analyst_id'])?(int)$v['reviewer_analyst_id']:null,
            'has_long_article'=>$hasLong,'notes'=>$this->scheduleNotes($v, $game),
        ];
        if($game&&!$game->assignments()->where('kind','long')->exists()&&Schema::hasTable('ppb_legacy_pick_contents')&&DB::table('ppb_legacy_pick_contents')->where('game_id',$game->id)->where('kind','long')->exists())$slots['_preserve_legacy_long']=true;
        if ($game) $fields = app(\App\Services\Ppb\GameEditRevision::class)->preserveUnedited($request, $game, $fields);
        return [$fields,$slots,$v];
    }
    private function scheduleNotes(array $data, ?PpbGame $game): ?string
    {
        $stored = json_decode((string) $game?->notes, true);
        $notes = $data['notes'] ?? null;
        $lottery = array_key_exists('lottery_no', $data) ? $data['lottery_no'] : $game?->lotteryNumber();
        if (!is_array($stored) && $lottery === null) return array_key_exists('notes', $data) ? $notes : $game?->notes;

        $metadata = is_array($stored) ? $stored : [];
        if (!is_array($stored) && !array_key_exists('notes', $data)) {
            $notes = $game?->notes;
        }
        if (array_key_exists('notes', $data) || $notes !== null) {
            if ($notes === null) unset($metadata['notes']);
            else $metadata['notes'] = $notes;
        }
        if ($lottery === null) unset($metadata['lottery_no']);
        else $metadata['lottery_no'] = $lottery;

        return $metadata ? json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : null;
    }

    private function playFields(array $v): array {
        $playType=(int)$v['play_type'];
        if(in_array($playType,[1,2,3],true) && empty($v['market_type'])) {
            throw ValidationException::withMessages(['market_type'=>'請選擇兩路盤或三路盤。']);
        }
        if($playType===4 && trim((string)($v['special_play']??''))==='') {
            throw ValidationException::withMessages(['special_play'=>'請填寫特殊玩法。']);
        }
        if($playType===5 && trim((string)($v['manual_play']??''))==='') {
            throw ValidationException::withMessages(['manual_play'=>'請填寫手動玩法。']);
        }
        $playVal=match($playType) {
            4=>trim((string)($v['special_play']??'')),
            5=>trim((string)($v['manual_play']??'')),
            default=>trim((string)($v['play_value']??'')),
        };
        return ['play_type' => $playType, 'play_value' => $playVal ?: null,
            'market_type' => in_array($playType, [1, 2, 3], true) ? (int) $v['market_type'] : null];
    }

    private function lockChosenFixture(Request $request):void
    {
        if($request->input('matchup_mode')==='fixture' && filter_var($request->input('fixture_id'),FILTER_VALIDATE_INT))
            DB::table('ppb_sport_fixtures')->where('id',(int)$request->input('fixture_id'))->lockForUpdate()->first();
    }

    public function store(Request $request,ScheduleManager $manager): RedirectResponse {
        return DB::transaction(function()use($request,$manager){
        $this->lockChosenFixture($request);
        [$data,$slots,$v]=$this->validateInputs($request);
        $position=$v['position']??'append';
        $game=$manager->create($data,$slots,$position,!empty($v['anchor_id'])?(int)$v['anchor_id']:null);
        // PPB INS1: insertion returns to PG8's today-forward first page and locates the new card.
        if ($position!=='append') {
            return redirect(route('ppb.games.index',['p'=>1]).'#ppb-game-'.$game->id)
                ->with('status','賽事 '.$game->display_code.' 已插入，已定位至班表。');
        }
        return redirect()->route('ppb.games.index')->with('status','賽事 '.$game->display_code.' 已建立。');
        }, 3);
    }
    private function submittedMatchupText(Request $request,PpbGame $game):string
    {
        // Legacy :1290-1305 selects fixture text or composes manual league + matchup.
        // Partial manual submissions retain the omitted component of the stored V2 composition.
        $mode=$request->input('matchup_mode')??(array_key_exists('fixture_id',$request->all())?'fixture':'manual');
        if($mode==='fixture'){
            $id=$request->input('fixture_id',$game->fixture_id);
            $fixture=is_scalar($id)&&Schema::hasTable('ppb_sport_fixtures')?DB::table('ppb_sport_fixtures')->where('id',$id)->first():null;
            if(!$fixture)throw ValidationException::withMessages(['lottery_no'=>'長文已發布：請分開處理賽事／作者變更與編號同步']);
            return ScheduleManager::matchupText($fixture->league,$fixture->matchup_text);
        }
        $storedLeague=(string)$game->league;$storedMatchup=(string)$game->matchup_text;
        $prefix=ltrim($storedLeague).' ';
        if($storedLeague!==''&&str_starts_with($storedMatchup,$prefix))$storedMatchup=substr($storedMatchup,strlen($prefix));
        $league=$request->input('manual_league',$storedLeague);
        $matchup=$request->input('manual_matchup',$storedMatchup);
        if((!is_scalar($league)&&$league!==null)||(!is_scalar($matchup)&&$matchup!==null))
            throw ValidationException::withMessages(['lottery_no'=>'長文已發布：請分開處理賽事／作者變更與編號同步']);
        return ScheduleManager::matchupText(trim((string)$league),trim((string)$matchup));
    }

    public function update(Request $request, PpbGame $game, ScheduleManager $manager): RedirectResponse|Response
    {
        try {
            if (!$request->has('edit_baseline')) {
                // Pre-rollout forms/API callers have no trusted field baseline: retain strict checking.
                return $this->saveUpdate($request, $game, $manager);
            }
            $request->validate(['edit_baseline' => ['required', 'string', 'max:20000'], 'revision_token' => ['required', 'regex:/^[a-f0-9]{64}$/D']]);
            $result = DB::transaction(function () use ($request, $game, $manager) {
                $this->lockChosenFixture($request);
                $manager->scope((string) $game->month_key, (int) $game->game_type);
                $current = PpbGame::whereKey($game->id)->lockForUpdate()->firstOrFail();
                $children = $current->assignments()->orderBy('id')->lockForUpdate()->get();
                // Same ordering as ScheduleManager. Include manuscript/offer locking reads before rebasing.
                ScheduleVersion::game($current, $children, lock: true);
                $merged = app(\App\Services\Ppb\GameEditRevision::class)->merge($request, $current);
                $sync = app(\App\Services\Ppb\Line\LongNumberSync::class);
                if ($merged->has('lottery_no') && $merged->input('lottery_no') !== $current->lotteryNumber() && $sync->hasPublication($current)) {
                    // Remote synchronization must keep its claim/recheck protocol outside DB transactions.
                    return [$merged, $current];
                }
                return $this->saveUpdate($merged, $current, $manager);
            }, 3);
            return is_array($result) ? $this->saveUpdate($result[0], $result[1], $manager) : $result;
        } catch (HttpExceptionInterface $e) {
            if ($e->getStatusCode() !== 409 || $request->query('modal') !== '1' || $request->expectsJson()) {
                throw $e;
            }

            return response()->view('ppb.games-edit-conflict', compact('game'), 409);
        }
    }

    private function editSuccess(Request $request, PpbGame $game, string $message): RedirectResponse
    {
        return redirect(route('ppb.games.index').'#ppb-game-'.$game->id)
            ->with('status', $message)
            ->with('game_edit_modal', $request->query('modal') === '1');
    }

    private function saveUpdate(Request $request,PpbGame $game,ScheduleManager $manager): RedirectResponse {
        $version=$request->validate(['revision_token'=>['required','regex:/^[a-f0-9]{64}$/D']])['revision_token'];
        if($game->status==='cancelled')throw ValidationException::withMessages(['schedule'=>'已取消的賽事只能查看歷史。']);
        // Restore missing disabled fields, but let D19 process explicit reassignments and close offers.
        foreach (app(ShiftOffers::class)->lockedSlots($game->assignments) as $slot => $analyst) {
            $field = $slot === 'bonus' ? 'bonus_id' : "short.$slot";
            if (!$request->filled($field)) $request->merge([$field => $analyst]);
        }
        // D19 / shift_edit_modal.tpl:8,539; ADM:1377-1378: full form carries raw text back.
        $textRules=[];foreach(['1','2','3','4','5','b'] as $slot){$textRules['recommend_pick'.$slot]=['sometimes','nullable','string','max:3000'];$textRules['short_analysis'.$slot]=['sometimes','nullable','string','max:60000'];}
        $textFields=$request->validate($textRules);$content=[];
        foreach(['1','2','3','4','5','b'] as $slot){
            if(array_key_exists('recommend_pick'.$slot,$textFields))$content[$slot]['recommend']=(string)$textFields['recommend_pick'.$slot];
            if(array_key_exists('short_analysis'.$slot,$textFields))$content[$slot]['analysis']=(string)$textFields['short_analysis'.$slot];
        }
        $oldLotteryNumber = $game->lotteryNumber();
        $visibility=$this->longVisibility($request,$game);
        $sync=app(\App\Services\Ppb\Line\LongNumberSync::class);
        if(array_key_exists('lottery_no',$request->all())&&$request->input('lottery_no')!==$oldLotteryNumber&&$sync->hasPublication($game)){
            // Reject stale form data before the number synchronizer contacts WordPress.
            $scoped = $request->attributes->get('number_revision');
            if (!$scoped) {
                $scoped = ScheduleVersion::game($game, content: $content);
                ScheduleVersion::assert($version, ScheduleVersion::game($game));
            }
            $version = $scoped;
            $source=$sync->source($game);
            // ADM:1430: an empty legacy form author is not a request to replace the published author.
            $combined=$visibility&&filled($request->input('long_id'))&&(int)$request->input('long_id')!==$source['analyst_id'];
            if (array_intersect(['fixture_id','manual_league','manual_matchup'], array_keys($request->all()))) {
                // Manual edit fields recompose away@home without the original spaces.
                $compact = static fn (string $text): string => preg_replace('/[\s\p{Z}]+/u', '', $text) ?? $text;
                if ($compact($this->submittedMatchupText($request, $game)) !== $compact((string) $game->matchup_text)) $combined = true;
            }
            if($combined)throw ValidationException::withMessages(['lottery_no'=>'長文已發布：請分開處理賽事／作者變更與編號同步']);
            // ADM:1446-1452 and owner decision: both V2 and imported legacy publications, no LINE flags.
            $validateBeforeSave=null;
            if($request->has('matchup_mode')&&$request->has('match_date')&&$request->has('game_type')){
                [$data,$slots]=$this->validateInputs($request,$game);
                // Preserve the existing fixture→scope→game lock order and revalidate after remote I/O.
                $validateBeforeSave=function()use($request,$game,$data){
                    $this->lockChosenFixture($request);[$current]=$this->validateInputs($request,$game);
                    if(json_encode($current,JSON_THROW_ON_ERROR)!==json_encode($data,JSON_THROW_ON_ERROR))
                        throw new \App\Services\Ppb\Line\LongNumberException('SWAP_PREWRITE_CHANGED');
                };
            }
            else{
                $analystRule=Rule::exists('ppb_analysts','id')->where('status','active')->whereIn('user_type',AssignmentEligibility::WRITERS);
                $data=$request->validate(['lottery_no'=>['nullable','string','max:255'],'play_type'=>['required','integer','between:1,5'],'play_value'=>['nullable','string','max:160'],'market_type'=>['nullable','integer','in:1,2'],'short'=>['nullable','array:1,2,3,4,5'],'short.*'=>['nullable','integer',$analystRule],'bonus_id'=>['nullable','integer',$analystRule],'long_id'=>['nullable','integer',$analystRule]]);
                $existing=$game->assignments()->where('status','active')->get();
                $slots=['short'=>array_map('intval',$data['short']??$existing->where('kind','pick')->pluck('current_analyst_id','slot_no')->all()),'bonus'=>(int)($data['bonus_id']??$existing->where('kind','bonus')->first()?->current_analyst_id??0),'long'=>0];
                $fieldsToKeep=['month_key','game_type','recommended_at','starts_at','matchup_mode','matchup_text','fixture_id','league','sport','home_team','away_team','reviewer_analyst_id','notes'];
                $data=array_replace(array_intersect_key($game->getRawOriginal(),array_flip($fieldsToKeep)),$this->playFields($data),['has_long_article'=>$visibility]);
            }
            if($source['assignment_id']===null)$slots['_preserve_legacy_long']=true;
            $slots['_content']=$content;
            if ($request->attributes->get('game_edit_changed') === ['lottery_no'=>true]) {
                // Do not replay an entire form after HTTP when only the number was edited.
                $data = $slots = [];
            }
            $sync->change($game,$request->input('lottery_no'),$data,$slots,$version,$validateBeforeSave);
            app(\App\Services\Ppb\Line\ExpertPublisher::class)->republishExisting($game->fresh());
            return $this->editSuccess($request, $game, '賽事編號已更新並核對，原文章與發布日期保留。');
        }

        if ($game->hasVerifiedWp() || $game->hasUnresolvedWp()) {
            $publishedLong=Schema::hasTable('ppb_line_manuscript_states') ? DB::table('ppb_assignments as a')
                ->join('ppb_line_manuscript_states as s','s.assignment_id','=','a.id')->where('a.game_id',$game->id)
                ->where('a.kind','long')->where('a.status','active')->whereNotNull('s.wp_post_id')->first(['a.current_analyst_id']) : null;
            $analystRule = Rule::exists('ppb_analysts', 'id')->where('status', 'active')->whereIn('user_type', AssignmentEligibility::WRITERS);
            $fields = $request->validate([
                'lottery_no' => ['sometimes', 'nullable', 'string', 'max:255'],
                'play_type' => ['required', 'integer', 'between:1,5'],
                'play_value' => ['nullable', 'string', 'max:160'],
                'market_type' => ['nullable', 'integer', Rule::in([1, 2])],
                'special_play' => ['nullable', 'string', 'max:160'],
                'manual_play' => ['nullable', 'string', 'max:160'],
                'short' => ['nullable', 'array:1,2,3,4,5'],
                'short.*' => ['nullable', 'integer', $analystRule],
                'bonus_id' => ['nullable', 'integer', $analystRule],
                'long_id' => ['nullable', 'integer', $analystRule],
            ]);
            $slots = ['short' => array_map('intval', $fields['short'] ?? []), 'bonus' => (int) ($fields['bonus_id'] ?? 0),
                'long' => (int) ($fields['long_id'] ?? 0)];
            $slots['_content']=$content;
            // D19 / ADM:1391-1395,1422-1425,1462-1468: only explicit empty fields clear slots.
            $slots['_clear']=[];
            foreach($fields['short']??[] as $slot=>$id)if(!$id)$slots['_clear'][]='pick:'.$slot;
            foreach(['bonus_id'=>'bonus','long_id'=>'long'] as $field=>$kind)
                if(($kind!=='long'||$visibility)&&array_key_exists($field,$fields)&&!$fields[$field])$slots['_clear'][]=$kind.':1';
            if ($publishedLong && config('ppb_line.long_number_swap_enabled') && array_key_exists('lottery_no',$fields) && $fields['lottery_no']===$oldLotteryNumber) {
                $samePlay=true;foreach($this->playFields($fields)as$key=>$value)if($game->getAttribute($key)!==$value)$samePlay=false;
                if($samePlay&&$visibility===(bool)$game->has_long_article&&empty($content)&&empty($slots['_clear'])&&!array_filter([...$slots['short'],$slots['bonus'],$slots['long']])){
                    ScheduleVersion::assert($version,ScheduleVersion::game($game));
                    return $this->editSuccess($request, $game, '編號與賽事資料未變更，未重新發布。');
                }
            }
            if($request->has('matchup_mode')){
                // ADM:1365-1485: published metadata uses the same validated composition as ordinary saving.
                DB::transaction(function()use($request,$game,$manager,$version,$slots){
                    $this->lockChosenFixture($request);[$data,$normalSlots]=$this->validateInputs($request,$game);
                    $normalSlots['_clear']=$slots['_clear'];
                    $normalSlots['_content']=$slots['_content'];
                    $manager->update($game,$data,$normalSlots,$version,wpMetadataOnly:true);
                }, 3);
            }else $manager->update($game, $this->playFields($fields) + array_intersect_key($fields, ['lottery_no' => true])+['has_long_article'=>$visibility], $slots, $version, wpMetadataOnly: true);
        } else {
            DB::transaction(function()use($request,$game,$manager,$version,$content){
                $this->lockChosenFixture($request);
                [$data,$slots]=$this->validateInputs($request,$game);
                $slots['_content']=$content;
                $manager->update($game,$data,$slots,$version);
            }, 3);
        }
        $game->refresh();
        if ($oldLotteryNumber === null && $game->lotteryNumber() !== null) {
            DB::afterCommit(fn () => app(\App\Services\Ppb\Line\LineOperations::class)->republishAfterNumberChange($game));
        }
        // ADM:1482-1485: saving an existing game Expert updates the same id.
        DB::afterCommit(fn () => app(\App\Services\Ppb\Line\ExpertPublisher::class)->republishExisting($game));
        return $this->editSuccess($request, $game, '賽事資訊與分析師指派已更新。');
    }
    public function destroy(Request $request,PpbGame $game,ScheduleManager $manager): RedirectResponse {
        $version=$request->validate(['revision_token'=>['required','regex:/^[a-f0-9]{64}$/D']])['revision_token'];
        $posts = $manager->delete($game, $version);
        if ($posts) {
            // Wait for any outer transaction as well. Never send WP requests from a retried transaction.
            DB::afterCommit(fn () => app(\App\Services\Ppb\Line\LongPostDeletion::class)->attemptPosts($game->id, $posts));
        }
        return redirect()->route('ppb.games.index')->with('status','賽事已刪除，可安全補位的編號已調整。');
    }
}
