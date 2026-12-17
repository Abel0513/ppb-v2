<?php
declare(strict_types=1);
namespace App\Services\Ppb\Evaluation;

use App\Models\PpbEvaluation;
use Illuminate\Support\Facades\DB;
use Carbon\CarbonImmutable;

/** All source reads use the nonroot fixed reader. All writes target V2 tables. */
class EvaluationService
{
    public function __construct(private LegacyReader $reader,private EvaluationSubjects $subjects,private LegacyMonthSelector $selector,private EvaluationReport $report,private LegacyRatingCalculator $rating) {}

    public function loadLocal(array $subject, string $month, ?array $context = null, bool $includePayDetails = false): array
    {
        $date = CarbonImmutable::createFromFormat('!Y-m', $month, 'Asia/Taipei');
        $subject['current_rating_level']=app(CurrentRating::class)->resolve($subject,$subject['type']==='legacy'?$this->reader->ratingHistory((int)$subject['id']):[]);
        $context ??= app(LocalEvaluationData::class)->context($date);
        $key = $subject['type'].':'.$subject['id'];
        $ratings = $context['ratings']->get($key, collect())->keyBy(fn ($row) => $row->source_type.':'.$row->source_id);
        $local = $context['evaluations']->get($key, collect())->keyBy('month');
        $records = $context['records']->get($key, collect())->map(function ($pick) use ($ratings, $context) {
            $type = $pick['_source_type'];
            $id = $pick['_source_id'];
            $rating = $ratings->get($type.':'.$id);
            if ($rating) {
                foreach (LegacyScheduleCalculator::RATING_FIELDS as $field) $pick[$field] = (int) $rating->$field;
                if ($type === 'v2' && $rating->result_state !== null) $pick['is_win'] = (int) $rating->result_state;
            }
            if ($type === 'v2' && $context['waived']->has($pick['_absence_key'].':'.$id)) {
                $pick['_is_substitution'] = false;
                $pick['_absence_key'] = null;
            }
            return $pick;
        });
        // PickResults precedence: a stored V2 toggle (ADM:2113-2140) wins over the rating's result_state.
        $records = app(\App\Services\Ppb\PickResults::class)->applyToRecords($records);
        $schedules = $records->keyBy('_schedule_key')->all();
        $videos = $context['videos']->filter(fn ($v) => in_array($key, [$v->guest_1, $v->guest_2, $v->guest_3], true));
        $attendance = $context['attendance']->get($key, collect());
        $level = fn ($period) => $this->level(['ratings' => []], $local, $period);
        $history = $manuals = $inputs = [];
        foreach ([$date->subMonths(2), $date->subMonth(), $date] as $period) {
            $name = $period->format('Y-m');
            $manual = $this->report->defaults($name);
            $manuals[$name] = array_replace($manual, array_intersect_key($local->get($name)?->getAttributes() ?? [], $manual));
            $selected = $this->selector->select($records->all(), $key, $name, $schedules);
            $absences = $attendance->filter(fn ($row) => str_starts_with($row['recommended_time'], $name))->values()->all();
            $monthVideos = $videos->filter(fn ($v) => $v->scheduled_at >= $period->utc()->toDateTimeString()
                && $v->scheduled_at < $period->addMonth()->utc()->toDateTimeString());
            $inputs[$name] = ['attendance' => $absences, 'videos' => $monthVideos->map(fn ($v) => (array) $v)->values()->all()];
            $grade = $level($name);
            $history[$name] = $this->report->calculate($selected, $manuals[$name], $schedules, $absences,
                $monthVideos->count(), $grade) + ['level' => $grade, 'selected' => $selected];
        }
        $current = $history[$month];
        $previous = $history[$date->subMonth()->format('Y-m')];
        $recent = $records->filter(fn ($row) => !$row['is_long'] && !$row['is_bonus'] && !$row['_is_substitution']
            && in_array($row['is_win'], [1, 2], true))
            ->sortByDesc(fn ($row) => [$row['recommended_time'], $row['_source_type'], $row['_source_id']])->take(20)->values()->all();
        $current['performance'] = (new EvaluationPerformance)->summarize($current['selected'], $recent);
        $base = $current['level'] ?? $subject['rating_level'] ?? null;
        if ($base !== null && in_array((int) $base, [0, 1, 2, 3], true)) {
            $current['next_rating'] = $this->rating->rating((int) $base, $previous['level'],
                (int) $current['rating']['total_score'], (int) $previous['rating']['total_score']);
        }
        return [
            'has_monthly_evaluation'=>$local->has($month), 'subject' => $subject, 'current' => $current, 'history' => $history, 'manual' => $manuals[$month], 'inputs' => $inputs[$month],
            'recorded_next_level' => $level($date->addMonth()->format('Y-m')), 'revision' => $local->get($month)?->revision ?? 0,
            'source_sha256' => hash('sha256', json_encode([$key, $month, $records->all(), $inputs, $history,
                ...(($revisions = app(\App\Services\Ppb\PickResults::class)->revisionFingerprint($records->all())) !== [] ? [$revisions] : [])],
                JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)),
        ] + ($includePayDetails?['_pay_details'=>['schedules'=>$schedules,'attendance'=>array_map(fn($a)=>$a+['_detail_schedule_key'=>isset($a['gid'])?'v2:'.$a['gid']:'missing'],$inputs[$month]['attendance']),'videos'=>$inputs[$month]['videos'],'legacy_video_count'=>0]]:[]);
    }

    public function load(array $subject,string $month,bool $includePayDetails = false,bool $includeOlderSnapshot = true): array
    {
        $date=CarbonImmutable::createFromFormat('!Y-m',$month,'Asia/Taipei');
        if(!$date||$date->format('Y-m')!==$month)throw new \InvalidArgumentException('Invalid month.');
        $prior=$date->subMonth()->format('Y-m');$earlier=$date->subMonths(2)->format('Y-m');$key=$subject['type'].':'.$subject['id'];
        $snapshot=$subject['type']==='legacy'?LegacyDisplayCache::read(
            ($includeOlderSnapshot?'pair:':'single:').$subject['id'].':'.$month,
            function () use ($subject,$month,$prior,$includeOlderSnapshot) {
                $current=$this->reader->snapshot($subject['id'],$month);
                // Keep the pair together: verify overlap before publishing either half.
                return $includeOlderSnapshot
                    ? $this->history($current,$this->reader->snapshot($subject['id'],$prior),$prior)
                    : $current;
            }, $includeOlderSnapshot?600:1800):
            ['picks'=>[],'pick_columns'=>[],'schedules'=>[],'attendance'=>[],'evaluations'=>[],'ratings'=>[],'video_counts'=>[],'recent'=>[],'source_sha256'=>hash('sha256',$key.':'.$month)];
        if($subject['type']==='legacy'){
            $snapshot=(new AttendanceDeletions)->filterSnapshot($snapshot,(int)$subject['id']);
        }
        $subject['current_rating_level']=app(CurrentRating::class)->resolve($subject,$subject['type']==='legacy'?$this->reader->ratingHistory((int)$subject['id']):[]);
        $rows=RemovedManuscripts::filter($this->selector->legacyRows($snapshot));$schedules=[];
        foreach($snapshot['schedules'] as $s){$s['_display_code']=((int)$s['game_type']===1?'G':'E').($s['game_id']??'?');$schedules['legacy:'.$s['id']]=$s;}
        [$native,$nativeSchedules]=$this->nativeRows($date,$subject);
        $rows=array_merge($rows,$native);$schedules+=$nativeSchedules;
        foreach($rows as &$p)$p['_game_code']=$schedules[$p['_schedule_key']]['_display_code']??'來源排程缺失';unset($p);
        $overrides=DB::table('ppb_evaluation_ratings')->where('subject_type',$subject['type'])->where('subject_id',$subject['id'])->whereIntegerInRaw('source_id', array_unique(array_column($rows, '_source_id')))->get();
        $bySource=[];foreach($overrides as $r)$bySource[$r->source_type.':'.$r->source_id]=(array)$r;
        foreach($rows as &$row){
            if($row['_author_key']!==$key)continue;
            $override=$bySource[$row['_source_type'].':'.$row['_source_id']]??null;
            if($override){foreach(LegacyScheduleCalculator::RATING_FIELDS as $f)$row[$f]=(int)$override[$f];if($row['_source_type']==='v2'&&$override['result_state']!==null)$row['is_win']=(int)$override['result_state'];}
        }unset($row);
        $rows=app(\App\Services\Ppb\PickResults::class)->applyToRecords($rows);
        $local=PpbEvaluation::where('subject_type',$subject['type'])->where('subject_id',$subject['id'])->whereIn('month',[$date->subMonths(3)->format('Y-m'),$earlier,$prior,$month])->get()->keyBy('month');
        $sourceHash=hash('sha256',json_encode([$snapshot['source_sha256'],$native,$nativeSchedules],JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
        $reports=[];$manuals=[];$inputs=[];
        foreach([$earlier,$prior,$month] as $period){
            $manual=$this->report->defaults($period);
            foreach($snapshot['evaluations'] as $e)if($e['eval_month']===$period)$manual=array_replace($manual,array_intersect_key($e,$manual));
            if($local->has($period))$manual=array_replace($manual,array_intersect_key($local[$period]->getAttributes(),$manual));
            $manuals[$period]=$manual;
            $selected=$this->selector->select($rows,$key,$period,$schedules);
            $inputs[$period]=(new EvaluationInputs)->read($subject,$period,$native);
            $attendance=array_values(array_filter($snapshot['attendance'],fn($a)=>substr($a['recommended_time'],0,7)===$period));
            if($includePayDetails){
                // Provenance is explicit: never infer legacy/V2 schedule identity from numeric gids.
                $payAttendance=array_merge(array_map(fn($a)=>$a+['_detail_schedule_key'=>isset($a['gid'])?'legacy:'.$a['gid']:'missing'],$attendance),array_map(fn($a)=>$a+['_detail_schedule_key'=>isset($a['gid'])?'v2:'.$a['gid']:'missing'],$inputs[$period]['attendance']));
                usort($payAttendance,fn($a,$b)=>[$a['recommended_time'],(int)($a['id']??$a['gid'])]<=>[$b['recommended_time'],(int)($b['id']??$b['gid'])]);
            }
            $attendance=array_merge($attendance,$inputs[$period]['attendance']);
            usort($attendance,fn($a,$b)=>[$a['recommended_time'],(int)($a['id']??$a['gid'])]<=>[$b['recommended_time'],(int)($b['id']??$b['gid'])]);
            $level=$this->level($snapshot,$local,$period);
            $reports[$period]=$this->report->calculate($selected,$manual,$schedules,$attendance,(int)($snapshot['video_counts'][$period]??0)+$inputs[$period]['video_count'],$level);
            $reports[$period]['has_monthly_evaluation']=$local->has($period)||collect($snapshot['evaluations'])->contains(fn($e)=>$e['eval_month']===$period);
            $reports[$period]['level']=$level;$reports[$period]['selected']=$selected;
        }
        // A preceding month's V2 grade/manual/rating can affect this month's
        // pay or next grade without changing this evaluation's own revision.
        // Bind the effective calculations, not stored source hashes/event IDs:
        // writing an otherwise unchanged snapshot must not invalidate itself.
        $dependencies=array_map(static fn($r)=>array_intersect_key($r,array_flip(['view','rating','salary','level'])),$reports);
        $sourceHash=hash('sha256',json_encode([$sourceHash,$inputs,$dependencies],JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
        // M3: bind stored V2 勝負 revisions, so a save from a window opened before a toggle is rejected (409).
        // Pay only distinguishes 勝 from the rest, so 敗 <-> 未結算 toggles would otherwise leave the hash unchanged.
        if(($revisions=app(\App\Services\Ppb\PickResults::class)->revisionFingerprint($rows))!==[])$sourceHash=hash('sha256',$sourceHash.':'.json_encode($revisions,JSON_THROW_ON_ERROR));
        $current=$reports[$month];$previous=$reports[$prior];
        $base=$current['level']??($subject['type']==='v2'?($subject['rating_level']??2):(int)($snapshot['profile']['rating_level']??2));
        if(!in_array($base,[0,1,2,3],true))throw new \RuntimeException('UNVERIFIED_PROFILE_RATING_LEVEL');
        $current['next_rating']=$this->rating->rating($base,$previous['level'],(int)$current['rating']['total_score'],(int)$previous['rating']['total_score']);
        $recent=$this->legacyRecent($snapshot,(int)$subject['id']);
        $recent=array_merge($recent,$this->nativeRecent($subject));
        usort($recent,fn($a,$b)=>[$b['recommended_time'],$b['_source_type'],(int)$b['id']]<=>[$a['recommended_time'],$a['_source_type'],(int)$a['id']]);
        $recent=array_slice($recent,0,20);
        $current['performance']=(new EvaluationPerformance)->summarize($current['selected'],$recent);
        $salaryEvent=DB::table('ppb_evaluation_events as ev')->join('ppb_evaluations as e','e.id','=','ev.evaluation_id')
            ->where('e.subject_type',$subject['type'])->where('e.subject_id',$subject['id'])->where('e.month',$month)
            ->where('ev.operation','salary_snapshot')->orderByDesc('ev.id')->first(['ev.request_id','ev.after_json','ev.created_at']);
        $savedSalary=null;
        if($salaryEvent){
            $saved=json_decode($salaryEvent->after_json,true,512,JSON_THROW_ON_ERROR);
            $savedSalary=['request_id'=>$salaryEvent->request_id,'created_at'=>$salaryEvent->created_at,
                'revision'=>(int)$saved['evaluation']['revision'],'snapshot'=>$saved['salary_snapshot']];
        }
        return ['subject'=>$subject,'month'=>$month,'previous_month'=>$prior,'source_sha256'=>$sourceHash,'legacy_sha256'=>$snapshot['source_sha256'],
            'manual'=>$manuals[$month],'current'=>$current,'previous'=>$previous,'revision'=>$local->has($month)?$local[$month]->revision:0,
            'earlier_month'=>$earlier,'history'=>$reports,
            'recorded_next_level'=>$this->level($snapshot,$local,$date->addMonth()->format('Y-m')),'saved_next_rating'=>$local->has($month)?$local[$month]->next_rating_level:null,'recent'=>$recent,'source_rows'=>count($rows),
            'has_monthly_evaluation'=>$reports[$month]['has_monthly_evaluation'],'native_attendance_video_supported'=>true,'inputs'=>$inputs[$month],'saved_salary'=>$savedSalary]+($includePayDetails?['_pay_details'=>['schedules'=>$schedules,'attendance'=>$payAttendance,'videos'=>$inputs[$month]['videos'],'legacy_video_count'=>(int)($snapshot['video_counts'][$month]??0),'native_video_count'=>$inputs[$month]['video_count']]]:[]);
    }

    /** Each month is one fixed snapshot; shared-month drift aborts the read. */
    private function history(array $current,array $older,string $overlap): array
    {
        $periodRows=static function(array $snapshot,string $key,string $dateField)use($overlap):array{
            if($key==='picks'){
                $index=array_search('recommended_time',$snapshot['pick_columns'],true);
                return array_values(array_filter($snapshot[$key],fn($r)=>substr($r[$index],0,7)===$overlap));
            }
            return array_values(array_filter($snapshot[$key],fn($r)=>substr($r[$dateField],0,7)===$overlap));
        };
        $same=static function($a,$b):void{if($a!==$b)throw new \RuntimeException('LEGACY_HISTORY_CHANGED_DURING_READ');};
        $same($current['profile']??null,$older['profile']??null);$same($current['pick_columns'],$older['pick_columns']);
        foreach(['picks'=>'recommended_time','attendance'=>'recommended_time','evaluations'=>'eval_month'] as $key=>$field)$same($periodRows($current,$key,$field),$periodRows($older,$key,$field));
        $same($current['video_counts'][$overlap]??0,$older['video_counts'][$overlap]??0);
        foreach(['schedules'=>'id','evaluations'=>'eval_month','ratings'=>'rating_month','attendance'=>'id','picks'=>null] as $key=>$idField){
            $merged=[];
            foreach(array_merge($older[$key],$current[$key]) as $row){$id=$idField===null?$row[array_search('id',$current['pick_columns'],true)]:$row[$idField];if(isset($merged[$id]))$same($merged[$id],$row);$merged[$id]=$row;}
            $current[$key]=array_values($merged);
        }
        $current['video_counts']=$current['video_counts']+$older['video_counts'];
        $current['source_sha256']=hash('sha256',$current['source_sha256'].':'.$older['source_sha256']);
        return $current;
    }

    /**
     * Legacy recent list for load() (evaluation page, 分析師列表, legacy 排行 summary).
     * The old recent query (evaluation-snapshot.php:69, ADM:2308-2318) keeps only settled rows (is_win IN (1,2)),
     * top 20. Stored V2 toggles (ADM:2113-2140) are applied after that filter, so a pick toggled
     * 未結算 -> 勝/敗 has to be added back, and a pick toggled 勝/敗 -> 未結算 has to be replaced by the
     * next settled pick. Both need rows outside snapshot['recent']; they come from the imported archive
     * ppb_legacy_pick_contents (same old columns). Without stored toggles, or without the archive,
     * the previous snapshot-only behaviour is kept unchanged.
     */
    private function legacyRecent(array $snapshot,int $analyst): array
    {
        $results=app(\App\Services\Ppb\PickResults::class);
        $overrides=$results->states(\App\Services\Ppb\PickResults::LEGACY,array_column($snapshot['recent'],'id'));
        $recent=[];
        foreach($snapshot['recent'] as $row){
            if(isset($overrides[(int)($row['id']??0)]))$row['is_win']=$overrides[(int)$row['id']];
            if(in_array((int)$row['is_win'],[1,2],true))$recent[]=$row+['_source_type'=>'legacy'];
        }
        if($analyst<=0||!$results->available()||!\App\Support\Ppb\RequestMemo::hasTable('ppb_legacy_pick_contents'))return $recent;
        $stored=DB::table('ppb_pick_results')->where('source_type',\App\Services\Ppb\PickResults::LEGACY)->pluck('result_state','source_id')
            ->mapWithKeys(fn($state,$id)=>[(int)$id=>(int)$state])->all();
        if($stored===[])return $recent;
        $time=fn($value)=>\Carbon\CarbonImmutable::parse((string)$value,'Asia/Taipei')->format('Y-m-d H:i:s');
        $snapshotIds=array_map('intval',array_column($snapshot['recent'],'id'));
        $known=array_map(fn($row)=>(int)$row['id'],$recent);
        $target=count($snapshot['recent']);
        $pool=[];
        foreach(DB::table('ppb_legacy_pick_contents')->where('legacy_analyst_id',$analyst)->where('kind','pick')
            ->where('legacy_is_substitute',0)->orderByDesc('legacy_recommended_time')->orderByDesc('source_pick_id')
            ->get(['source_pick_id','legacy_is_win','legacy_recommended_time']) as $row){
            $id=(int)$row->source_pick_id;
            $state=$stored[$id]??($row->legacy_is_win===null?0:(int)$row->legacy_is_win);
            $pool[]=['id'=>$id,'recommended_time'=>$time($row->legacy_recommended_time),'is_win'=>$state,'_source_type'=>'legacy'];
        }
        // Rows toggled from 未結算 into 勝/敗 were never in the old top 20; add them.
        foreach($pool as $row){
            if(in_array($row['id'],$snapshotIds,true)||in_array($row['id'],$known,true))continue;
            if(isset($stored[$row['id']])&&in_array($row['is_win'],[1,2],true)){$recent[]=$row;$known[]=$row['id'];}
        }
        // Rows toggled from 勝/敗 back to 未結算 left gaps; refill from the next settled archive rows.
        foreach($pool as $row){
            if(count($recent)>=$target)break;
            if(in_array($row['id'],$known,true)||!in_array($row['is_win'],[1,2],true))continue;
            $recent[]=$row;$known[]=$row['id'];
        }
        usort($recent,fn($a,$b)=>[$b['recommended_time'],(int)$b['id']]<=>[$a['recommended_time'],(int)$a['id']]);
        return array_slice($recent,0,20);
    }

    private function level(array $snapshot,$local,string $period): ?int
    {
        $previous=CarbonImmutable::createFromFormat('!Y-m',$period)->subMonth()->format('Y-m');
        if($local->has($previous)&&$local[$previous]->next_rating_level!==null)return (int)$local[$previous]->next_rating_level;
        foreach($snapshot['ratings'] as $r)if($r['rating_month']===$period)return isset($r['rating_level'])?(int)$r['rating_level']:null;
        return null; // Source salary falls back to2; do not invent stored history.
    }

    private function nativeRecent(array $subject): array
    {
        if(($subject['native_id']??null)===null)return [];
        $query=DB::table('ppb_submissions as p')->join('ppb_games as g','g.id','=','p.game_id')->join('ppb_assignments as a','a.id','=','p.assignment_id')
            ->leftJoin('ppb_evaluation_ratings as r',fn($q)=>$q->on('r.source_id','=','p.id')->where('r.source_type','v2')
                ->where('r.subject_type',$subject['type'])->where('r.subject_id',$subject['id']))
            ->when($stored=app(\App\Services\Ppb\PickResults::class)->available(),fn($q)=>$q
                ->leftJoin('ppb_pick_results as pra',fn($j)=>$j->on('pra.source_id','=','p.assignment_id')->where('pra.source_type','assignment')))
            ->whereColumn('a.game_id','p.game_id')->whereColumn('a.kind','p.kind')
            ->where('p.submitted_analyst_id',(int)$subject['native_id'])
            ->whereNull('p.legacy_source_pick_id')->whereIn('p.status',['submitted','approved','changes_requested'])->whereNotNull('p.submitted_at')->whereNotNull('g.recommended_at')->where('p.kind','pick')
            ->whereIn(DB::raw($stored?'COALESCE(pra.result_state, r.result_state)':'r.result_state'),[1,2])
            ->orderByDesc('g.recommended_at')->orderByDesc('p.id');
        $attribution = app(NativeAttribution::class); $mappings = $this->subjects->mappings();
        $recent = []; $cursor = null; $batchSize = 500;
        do {
            $page = clone $query;
            // Seek by both ordering columns so equal-time rows cannot be skipped or repeated.
            if ($cursor !== null) $page->where(fn ($q) => $q->where('g.recommended_at', '<', $cursor['time'])
                ->orWhere(fn ($tie) => $tie->where('g.recommended_at', $cursor['time'])->where('p.id', '<', $cursor['id'])));
            $rows = $page->limit($batchSize)->get(['p.id','p.game_id','p.submitted_analyst_id','a.original_analyst_id','g.recommended_at',
                DB::raw(($stored?'COALESCE(pra.result_state, r.result_state)':'r.result_state').' as result_state')]);
            $context = $attribution->context($rows, $mappings);
            foreach ($rows as $row) {
                if ($attribution->resolve($row, $context)['is_substitution']) continue;
                $recent[] = ['id'=>(int)$row->id,'recommended_time'=>CarbonImmutable::parse($row->recommended_at,'UTC')->tz('Asia/Taipei')->format('Y-m-d H:i:s'),'is_win'=>(int)$row->result_state,'_source_type'=>'v2'];
                if (count($recent) === 20) return $recent;
            }
            if ($rows->isNotEmpty()) $cursor = ['time'=>$rows->last()->recommended_at, 'id'=>(int)$rows->last()->id];
        } while ($rows->count() === $batchSize);
        return $recent;
    }

    private function nativeRows(CarbonImmutable $date,array $subject): array
    {
        if(($subject['native_id']??null)===null)return [[],[]];
        $nativeId=(int)$subject['native_id'];
        $records=DB::table('ppb_submissions as p')->join('ppb_games as g','g.id','=','p.game_id')->join('ppb_assignments as a','a.id','=','p.assignment_id')
            ->where(fn($q)=>$q->where('p.submitted_analyst_id',$nativeId)->orWhere('a.original_analyst_id',$nativeId))
            ->whereColumn('a.game_id','p.game_id')->whereColumn('a.kind','p.kind')->whereIn('p.kind',['pick','bonus','long'])
            ->whereNull('p.legacy_source_pick_id')->whereIn('p.status',['submitted','approved','changes_requested'])->whereNotNull('p.submitted_at')->whereNotNull('p.submitted_analyst_id')
            ->whereBetween('g.recommended_at',[$date->subMonths(2)->startOfMonth()->utc()->format('Y-m-d H:i:s'),$date->endOfMonth()->utc()->format('Y-m-d H:i:s')])
            ->orderBy('g.recommended_at')->orderBy('p.id')->limit(2001)
            ->select(['p.id','p.game_id','p.assignment_id','p.submitted_analyst_id','p.kind','a.original_analyst_id','g.recommended_at','g.market_type','g.game_type','g.game_number'])
            // Bind the actual W2 content/version without exporting manuscript
            // text into the evaluation report, source receipt or audit payload.
            ->selectRaw('SHA2(JSON_ARRAY(p.status,p.submitted_at,p.recommend_pick,p.analysis_text,p.content_body),256) as manuscript_sha256')->get();
        if($records->count()>2000)throw new \RuntimeException('V2_EVALUATION_COVERAGE_LIMIT');
        $attribution = app(NativeAttribution::class); $context = $attribution->context($records, $this->subjects->mappings());
        $subjectKey=$subject['type'].':'.$subject['id'];
        $rows=[];$schedules=[];
        foreach($records as $r){
            $attributed=$attribution->resolve($r,$context);$author=$attributed['author_key'];$original=$attributed['original_key'];$sub=$attributed['is_substitution'];
            $p=array_fill_keys(LegacyScheduleCalculator::RATING_FIELDS,0);
            $p+=['_manuscript_sha256'=>$author===$subjectKey?$r->manuscript_sha256:null,'_source_type'=>'v2','_source_id'=>(int)$r->id,'_author_key'=>$author,'_absence_key'=>$sub?$original:null,'_is_substitution'=>$sub,'_schedule_key'=>'v2:'.$r->game_id,'_assignment_id'=>(int)$r->assignment_id,
                'recommended_time'=>CarbonImmutable::parse($r->recommended_at,'UTC')->tz('Asia/Taipei')->format('Y-m-d H:i:s'),'is_win'=>0,'is_bonus'=>$r->kind==='bonus'?1:0,'is_long'=>$r->kind==='long'?1:0];
            $rows[]=$p;$schedules[$p['_schedule_key']]=['id'=>(int)$r->game_id,'market_type'=>(int)$r->market_type,'_display_code'=>((int)$r->game_type===1?'G':'E').($r->game_number??'?')];
        }
        return [$rows,$schedules];
    }
}
