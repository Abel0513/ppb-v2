<?php

namespace App\Http\Controllers\Ppb;

use App\Http\Controllers\Controller;
use App\Models\PpbAnalyst;
use App\Models\PpbGame;
use App\Services\Ppb\Evaluation\EvaluationInputs;
use App\Services\Ppb\Evaluation\EvaluationService;
use App\Services\Ppb\Evaluation\EvaluationSubjects;
use App\Services\Ppb\Evaluation\LocalEvaluationData;
use App\Services\Ppb\LegacyDisplayLabels;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class LegacyAdminController extends Controller
{
    private const REPORT_TITLES = [
        'analyst-list' => '分析師列表',
        'performance' => '戰績排行榜',
        'rating-salary' => '薪資／評級異動',
        'salary' => '分析師薪資',
        'rating' => '分析師評級異動',
    ];

    private function month(Request $request, bool $previous = false): string
    {
        return $request->validate(['month' => ['nullable', 'date_format:Y-m', 'after_or_equal:2000-01', 'before_or_equal:2099-12']])['month']
            ?? now('Asia/Taipei')->startOfMonth()->subMonths((int) $previous)->format('Y-m');
    }

    public function articles(Request $request)
    {
        // ADM:352-378 analysisScheduleOverview: months that have any schedule, newest first, current month moved to page 1.
        $months = PpbGame::query()->whereNotNull('month_key')->distinct()->orderByDesc('month_key')->pluck('month_key')->values();
        $currentMonth = now('Asia/Taipei')->format('Y-m');
        if ($months->contains($currentMonth)) $months = $months->reject(fn ($m) => $m === $currentMonth)->prepend($currentMonth)->values();
        $pager = $this->monthPager($request, $months);
        $page = max(1, (int) $request->query('p', 1));
        $month = $months->get($page - 1) ?? $currentMonth;
        $start = CarbonImmutable::createFromFormat('!Y-m', $month, 'Asia/Taipei')->utc();
        $end = $start->timezone('Asia/Taipei')->addMonth()->utc();
        $hasLegacy = Schema::hasTable('ppb_legacy_pick_contents');
        // ADM:382-398: only games that have an is_long=1 pick in the month.
        $games = PpbGame::query()->where('recommended_at', '>=', $start->format('Y-m-d H:i:s'))->where('recommended_at', '<', $end->format('Y-m-d H:i:s'))
            ->where(function ($q) use ($hasLegacy) {
                $q->whereExists(fn ($s) => $s->selectRaw('1')->from('ppb_assignments as la')->whereColumn('la.game_id', 'ppb_games.id')->where('la.kind', 'long')->where('la.status', 'active'));
                if ($hasLegacy) $q->orWhereExists(fn ($s) => $s->selectRaw('1')->from('ppb_legacy_pick_contents as lp')->whereColumn('lp.game_id', 'ppb_games.id')->where('lp.kind', 'long'));
            })
            ->with(['assignments' => fn ($rows) => $rows->where('kind', 'long')->where('status', 'active')->with('currentAnalyst')])
            ->orderBy('recommended_at')->orderBy('game_type')->orderBy('game_number')->orderBy('id')->get();
        $legacyLong = collect();
        if ($hasLegacy && $games->isNotEmpty()) {
            foreach (DB::table('ppb_legacy_pick_contents as lp')->whereIn('lp.game_id', $games->pluck('id')->all())->where('lp.kind', 'long')
                ->leftJoin('ppb_submissions as ls', fn ($j) => $j->on('ls.legacy_source_pick_id', '=', 'lp.source_pick_id')->on('ls.game_id', '=', 'lp.game_id')->where('ls.kind', 'long'))
                ->orderBy('lp.source_pick_id')->get(['lp.game_id', 'lp.legacy_analyst_id', 'ls.content_body']) as $row) {
                $label = json_decode((string) $row->content_body, true)['legacy_analyst_label'] ?? null;
                $legacyLong[(int) $row->game_id] = ['legacy_id' => (int) $row->legacy_analyst_id, 'label' => is_string($label) ? $label : null];
            }
        }
        $map = app(EvaluationSubjects::class)->mappings();
        $reverse = array_flip($map);
        $legacyColors = config('ppb_legacy_colors', []);
        foreach ($games as $game) {
            $assigned = $game->assignments->first()?->currentAnalyst;
            $legacy = $legacyLong->get((int) $game->id);
            // ADM:431-435: name/background/color of the long pick's analyst profile; colours fall back to the imported legacy profile colours.
            if ($assigned) {
                $legacyId = $reverse[(int) $assigned->id] ?? null;
                $name = (string) (($assigned->display_name ?: $assigned->name) ?? '');
                $colors = $assigned->scheduleColors($legacyId !== null ? ($legacyColors[(int) $legacyId] ?? null) : null);
            } elseif ($legacy !== null) {
                $legacyId = $legacy['legacy_id'];
                $linked = isset($map[$legacyId]) ? PpbAnalyst::find($map[$legacyId]) : null;
                // The imported label is the old analyst_profiles.analyst_name of that pick (migration 000015).
                $name = $legacy['label'] ?? ($linked ? (string) (($linked->display_name ?: $linked->name) ?? '') : \App\Services\Ppb\LegacyDisplayLabels::unmappedAnalyst($legacyId));
                $colors = $linked?->scheduleColors($legacyColors[$legacyId] ?? null) ?? ($legacyColors[$legacyId] ?? null);
            } else {
                $name = '';
                $colors = null;
            }
            // ADM:433-439: no profile -> '' with #e8f1ff / #1e4fa3.
            $game->setAttribute('article_analyst', [
                'name' => $name,
                'background' => ($colors['background'] ?? null) ?: '#e8f1ff',
                'color' => ($colors['color'] ?? null) ?: '#1e4fa3',
            ]);
        }

        return view($request->routeIs('ppb.public.articles') ? 'ppb.public-articles' : 'ppb.legacy-admin.articles',
            compact('month', 'pager', 'games'));
    }

    private function monthPager(Request $request, $months): LengthAwarePaginator
    {
        $page = max(1, (int) $request->query('p', 1));
        return new LengthAwarePaginator($months->forPage($page, 1), $months->count(), 1, $page, [
            'path' => $request->url(), 'pageName' => 'p',
        ]);
    }

    public function attendance(Request $request, LocalEvaluationData $data, EvaluationInputs $inputs)
    {
        if(!$request->route()->defaults['standalone'])return response()->view('ppb.legacy-admin.frame',['frameTitle'=>'出缺勤紀錄表','frameUrl'=>route('ppb.schedule.attendance.page',$request->query())])->header('Cache-Control','private, no-store');
        $requestedMonth = $request->has('month') ? $this->month($request) : null;
        $ready = Schema::hasTable('ppb_evaluation_attendance');
        $roster = collect($data->roster());
        $legacyProfileIds = app(EvaluationSubjects::class)->mappings();
        $native = $ready ? collect($inputs->attendanceRows($data->records(attendanceOnly: true), $data->corrections())) : collect();

        $unavailable = false;
        $games = PpbGame::whereIntegerInRaw('id', $native->pluck('gid')->unique()->all())->get()->keyBy('id');
        $byMonth = $native->map(function ($row) use ($games) {
            $game = $games->get($row['gid']);

            return $row + ['game' => $game, 'code' => $game->display_code];
        })->groupBy(fn ($row) => substr($row['recommended_time'], 0, 7));

        $current = now('Asia/Taipei')->format('Y-m');
        $months=$byMonth->keys()->reject(fn($m)=>$m===$current)->sortDesc()->values();
        if($byMonth->isNotEmpty())$months->prepend($current);
        $monthIndex=$months->search($requestedMonth,true);$page=max(1,$monthIndex===false?(int)$request->query('p',1):$monthIndex+1);
        $pager=new LengthAwarePaginator($months->forPage($page,1),$months->count(),1,$page,['path'=>$request->url(),'pageName'=>'p']);
        $month=$months->get($page-1)??$current;
        $selected=$byMonth->get($month,collect())->sort(fn($a,$b)=>[(int)$a['gid'],(int)$a['subject_id']]<=>[(int)$b['gid'],(int)$b['subject_id']]);
        $actor = $request->user('ppb');
        $canCorrect = $actor->hasPpbPermission('evaluations.view') && $actor->hasPpbPermission('evaluations.manage');
        // Cutover names come ONLY from V2, through the existing verified mapping.
        // Legacy analyst_name remains PRIVATE_JOIN-only (DBA_ONCE:149); never request it.
        $analystMap=app(EvaluationSubjects::class)->mappings();
        $importedAnalysts=\App\Models\PpbAnalyst::whereIn('id',array_values($analystMap))->get(['id','name','display_name'])->keyBy('id');
        $attendance = $selected->map(function ($row) use ($roster, $canCorrect, $month,$legacyProfileIds,$analystMap,$importedAnalysts) {
            $subject = $roster->get($row['subject_type'].':'.$row['subject_id']);
            $imported=$row['subject_type']==='legacy'?$importedAnalysts->get($analystMap[$row['subject_id']]??0):null;
            return $row + [
                'name' => $imported?($imported->display_name?:$imported->name):($subject['label'] ?? ($row['subject_type']==='legacy'&&isset($legacyProfileIds[$row['subject_id']])?LegacyDisplayLabels::unmappedAnalyst($row['subject_id']):'未知')),
                'native_id' => $imported?->id ?? $subject['native_id'] ?? null,
            ];
        });

        return response()->view('ppb.legacy-admin.attendance', compact('month', 'ready', 'attendance', 'pager', 'unavailable', 'canCorrect'));
    }

    public function report(Request $request, EvaluationSubjects $subjects, LocalEvaluationData $data, EvaluationService $service)
    {
        $kind = $request->route()->defaults['kind'];
        if($kind==='analyst-list')return $this->analystList($request,$subjects,$data,$service);
        if($kind==='performance')return response()->view('ppb.legacy-admin.performance')->header('Cache-Control','private, no-store');
        $title = self::REPORT_TITLES[$kind];
        $isPay = in_array($kind, ['rating-salary', 'salary', 'rating'], true);
        $category = $kind==='salary' ? ($request->validate(['category'=>'sometimes|in:analyst,admin,temporary,sheet'])['category']??'analyst') : 'analyst';
        if($isPay&&!$request->route()->defaults['standalone'])return response()->view('ppb.rating.frame',['frameTitle'=>self::REPORT_TITLES[$kind],'frameUrl'=>route('ppb.rating.'.$request->route()->defaults['rating_path'].'.page',['month'=>$this->month($request,true)]+($category==='analyst'?[]:compact('category')))])->header('Cache-Control','private, no-store');
        $month = $this->month($request, $isPay);
        // Staff pay has no dependency on the analyst roster or rating calculations.
        if (isset(\App\Services\Ppb\StaffPayroll::TYPES[$category])) {
            $payroll = app(\App\Services\Ppb\StaffPayroll::class);
            return response()->view('ppb.rating.salary', [
                'currentMonth'=>$month, 'category'=>$category,
                'columns'=>$payroll->columns($month), 'staff'=>$payroll->staff($month),
            ])->header('Cache-Control','private, no-store');
        }
        $unavailable = false;
        try {
            $roster = collect($subjects->all());
        } catch (\Exception $error) {
            report($error);
            $roster = collect();
            $unavailable = true;
        }
        $context = $data->ready() ? $data->context(CarbonImmutable::createFromFormat('!Y-m', $month, 'Asia/Taipei')) : null;
        $values = $roster->mapWithKeys(function (array $subject) use ($service, $context, $month, $isPay) {
            $key = $subject['type'].':'.$subject['id'];
            if ($context === null) return [$key => ['failed' => true]];
            $summary = $this->reportSummary($service->loadLocal($subject, $month, $context), $subject, $month);
            return [$key => $this->reportCells($summary[$isPay ? 'rating' : 'schedule'], $isPay)];
        });
        $canSeeLineName = $kind === 'analyst-list'
            && $request->user('ppb')->hasPpbPermission('schedules.manage')
            && $request->user('ppb')->hasPpbPermission('accounts.manage');
        $ids = $roster->pluck('native_id')->filter()->unique();
        $profiles = collect();
        if ($canSeeLineName && $ids->isNotEmpty() && Schema::hasColumn('ppb_analysts', 'line_name')) {
            $profiles = PpbAnalyst::whereIn('id', $ids)->get(['id', 'line_name'])->keyBy('id');
        }
        $canSeeWork = $request->user('ppb')->hasPpbPermission('evaluations.view');
        $legacyLineNames = [];
        if ($canSeeLineName && Schema::hasTable('ppb_legacy_analyst_profiles')) {
            $legacyLineNames = DB::table('ppb_legacy_analyst_profiles')->pluck('line_name', 'legacy_analyst_id')->all();
        }

        if($isPay){
            $currentMonth=$month;$monthList=\App\Services\Ppb\RatingPagePresenter::months($month);
            $list=$roster->map(fn($subject)=>\App\Services\Ppb\RatingPagePresenter::row($subject,$values->get($subject['type'].':'.$subject['id']),$month))->all();
            $payrollData=[];
            if($kind==='salary'){
                $other=app(\App\Services\Ppb\SalaryOtherFees::class);$otherTotals=$other->totals($month);
                $list=$roster->map(function($subject)use($values,$month,$other,$otherTotals){
                    $row=\App\Services\Ppb\RatingPagePresenter::row($subject,$values->get($subject['type'].':'.$subject['id']),$month);
                    $fees=$otherTotals[$subject['native_id']??0]??null;
                    return $other->salaryRow($row,$subject,(int)($fees->total??0),$month)
                        + ['native_id'=>$subject['native_id']??null,'admin_fee'=>(int)($fees->admin_fee??0)];
                })->all();
                $payroll=app(\App\Services\Ppb\StaffPayroll::class);
                $columns=$payroll->columns($month);
                $staff=$category==='analyst'?[]:$payroll->staff($month);
                $payrollData=compact('category','columns','staff');
                if ($category==='analyst' && \App\Services\Ppb\Labor\PayrollMonths::ready()) {
                    $payrollData['analystPeriods']=DB::table('ppb_payroll_months')
                        ->where('kind','analyst')->where('salary_month',$month)->whereIn('person_id',$ids)
                        ->get(['person_id','salary_month','accrued'])->keyBy('person_id');
                }
                if ($category==='sheet') {
                    $payrollData['sheet']=$unavailable || collect($list)->contains(fn($row)=>!is_numeric($row['total_salary']))
                        ? null : $payroll->sheet($list,$staff);
                }
            }
            $date=CarbonImmutable::createFromFormat('!Y-m',$month,'Asia/Taipei');
            $monthHeaders=['rank_next'=>$date->addMonth()->format('n月評級'),'rank_current'=>$date->format('n月評級'),'score_current'=>$date->format('n月評分'),'score_prev1'=>$date->subMonth()->format('n月評分'),'score_prev2'=>$date->subMonths(2)->format('n月評分')];
            $page=['rating-salary'=>'index','salary'=>'salary','rating'=>'rating'][$kind];
            return response()->view('ppb.rating.'.$page,compact('currentMonth','monthList','list','monthHeaders','page','unavailable')+$payrollData)->header('Cache-Control','private, no-store');
        }
        return response()->view($kind === 'analyst-list' ? 'ppb.legacy-admin.analyst-list' : 'ppb.legacy-admin.report', compact(
            'kind', 'title', 'month', 'roster', 'profiles', 'canSeeLineName', 'canSeeWork', 'unavailable', 'values', 'isPay',
            'legacyLineNames'
        ))->header('Cache-Control', 'private, no-store');
    }

    /** ADM:3125–3302; standalone old list inside the existing admin iframe. */
    private function analystList(Request $request,EvaluationSubjects $subjects,LocalEvaluationData $data,EvaluationService $service)
    {
        if(!$request->route()->defaults['standalone'])return response()->view('ppb.legacy-admin.frame',['frameTitle'=>'分析師列表','frameUrl'=>route('ppb.analyst-list.page',$request->only('month'))]);
        $currentMonth=$this->month($request);$roster=$subjects->all();$months=[];$list=[];
        $context=$data->ready()?$data->context(CarbonImmutable::createFromFormat('!Y-m',$currentMonth,'Asia/Taipei')):null;
        $nativeNames=Schema::hasColumn('ppb_analysts','line_name')?DB::table('ppb_analysts')->pluck('line_name','id')->all():[];
        $legacyNames=Schema::hasTable('ppb_legacy_analyst_profiles')?DB::table('ppb_legacy_analyst_profiles')->pluck('line_name','legacy_analyst_id')->all():[];
        foreach($roster as $subject){
            $report=$service->loadLocal($subject,$currentMonth,$context);
            $list[]=['id'=>$subject['id'],'type'=>$subject['type'],'name'=>$subject['label'],'line_name'=>$subject['type']==='legacy'?($nativeNames[$subject['native_id']??0]??$legacyNames[$subject['id']]??''):($nativeNames[$subject['native_id']]??''),'month_rate'=>$report['current']['performance']['month']['rate'],'total_score'=>\App\Services\Ppb\Evaluation\AnalystListScore::fromReport($report),'rank_label'=>[0=>'C',1=>'B',2=>'A',3=>'S'][$subject['rating_level']??-1]??'-','level_label'=>(int)($subject['analyst_level']??0)===1?'資深分析師':'新銳分析師'];
        }
        $now=CarbonImmutable::now('Asia/Taipei')->startOfMonth();
        foreach($data->records($now->subMonths(6), $now->addMonth()) as $p)$months[]=substr($p['recommended_time'],0,7);
        $now=CarbonImmutable::now('Asia/Taipei');$months=array_values(array_unique(array_filter($months,fn($m)=>$m>=$now->subMonthsNoOverflow(6)->startOfMonth()->format('Y-m')&&$m<=$now->format('Y-m'))));rsort($months);$months=array_slice($months,0,6);
        $monthList=array_map(fn($m)=>['value'=>$m,'label'=>substr($m,0,4).'/'.(int)substr($m,5).'月'],$months);
        return response()->view('ppb.legacy-admin.analyst-list',compact('list','monthList','currentMonth'))->header('Cache-Control','private, no-store');
    }

    public function performanceRows(Request $request,EvaluationSubjects $subjects,LocalEvaluationData $data,EvaluationService $service)
    {
        $rows=[];
        $month = $this->month($request);
        $context = $data->context(CarbonImmutable::createFromFormat('!Y-m', $month, 'Asia/Taipei'));
        foreach($subjects->all() as $subject){
            $summary=$this->reportSummary($service->loadLocal($subject,$month,$context),$subject,$month)['schedule'];
            $rows[]=\App\Services\Ppb\PublicPages\RankingJson::row((string)$subject['id'],$subject['label'],$summary['performance']);
        }
        return response()->json(['code'=>1,'msg'=>'獲取成功','data'=>$rows],200,['Cache-Control'=>'private, no-store']);
    }

    public function summary(Request $request, string $type, int $id, EvaluationSubjects $subjects, LocalEvaluationData $data, EvaluationService $service)
    {
        $kind = $request->route()->defaults['kind'];
        $month = $this->month($request, $kind === 'rating');
        try {
            $subject = $subjects->get($type, $id);
            if ($data->ready()) {
                $summary = $this->reportSummary($service->loadLocal($subject, $month), $subject, $month);
            }
        } catch (\Exception $error) {
            // Preserve the subject lookup's 404 and any other HTTP boundary.
            if ($error instanceof HttpExceptionInterface) {
                throw $error;
            }
            report($error);
        }

        $headers = ['Cache-Control' => 'private, no-store'];
        if (!isset($summary)) {
            return response()->json(['message' => '讀取失敗'], 503, $headers);
        }

        $values = $summary[$kind];
        $values['cells'] = $this->reportCells($values, $kind === 'rating');
        return response()->json($values, 200, $headers);
    }

    private function reportSummary(array $report, array $subject, string $month): array
    {
        $current = $report['current'];
        $level = $current['level'];
        $next = $report['recorded_next_level'] ?? ($level !== null ? ($current['next_rating']['rating_level'] ?? null) : null);
        $listLevel = $level ?? ($month === now('Asia/Taipei')->format('Y-m') ? ($report['subject']['current_rating_level'] ?? $subject['rating_level'] ?? null) : null);

        return [
            'schedule' => [
                'rating' => LegacyDisplayLabels::rating($listLevel),
                'score' => $current['view']['total_score'],
                'has_monthly_evaluation'=>$report['has_monthly_evaluation']??false,
                'analyst_list_score'=>\App\Services\Ppb\Evaluation\AnalystListScore::fromReport($report),
                'performance' => $current['performance'],
            ],
            'rating' => [
                'salary' => $current['salary'],
                'rating' => LegacyDisplayLabels::rating($level),
                'next_rating' => LegacyDisplayLabels::rating($next),
                'change' => $level === null || $next === null ? '無資料' : ['降級', '維持', '升級'][($next <=> $level) + 1],
                'scores' => array_reverse(array_column(array_column($report['history'], 'rating'), 'total_score')),
            ],
        ];
    }

    private function reportCells(array $summary, bool $isPay): array
    {
        if ($isPay) {
            $salary = $summary['salary'];
            return $salary + [
                'signed_base' => array_sum(array_intersect_key($salary, array_flip(['short', 'long', 'video', 'late', 'absent']))),
                'rating' => $summary['rating'],
                'next_rating' => $summary['next_rating'],
                'change' => $summary['change'],
                ...array_combine(['score_0', 'score_1', 'score_2'], $summary['scores']),
            ];
        }

        $row = ['rating' => $summary['rating'], 'score' => $summary['score']];
        foreach (['month' => 'month', 'recent' => 'recent10', 'bonus' => 'bonus'] as $prefix => $period) {
            $stats = $summary['performance'][$period];
            $row[$prefix.'_rate'] = $stats['rate'];
            $row[$prefix.'_record'] = $stats['wins'] === null ? null : $stats['wins'].' - '.$stats['losses'];
        }
        return $row;
    }
}
