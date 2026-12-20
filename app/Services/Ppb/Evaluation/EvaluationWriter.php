<?php
declare(strict_types=1);
namespace App\Services\Ppb\Evaluation;

use App\Models\PpbEvaluation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Receipt-bound, revision-checked V2-only transactions; no legacy connection. */
class EvaluationWriter
{
    public function __construct(private EvaluationService $service,private LegacyInteractionCalculator $interaction) {}

    /** Initialize the month only. No manual save, rating rebuild or salary snapshot. */
    public function createMonthly(array $subjects, string $month): array
    {
        $defaults = app(EvaluationReport::class)->defaults($month);
        $write = function (callable $assertHeld) use ($subjects, $month, $defaults) {
            return DB::transaction(function () use ($subjects, $month, $defaults, $assertHeld) {
                $assertHeld();
                $created = 0;
                foreach ($subjects as $subject) {
                    $key = ['subject_type' => $subject['type'], 'subject_id' => $subject['id'], 'month' => $month];
                    $hash = hash('sha256', json_encode($key + $defaults, JSON_THROW_ON_ERROR));
                    $evaluation = PpbEvaluation::firstOrCreate($key, $defaults + [
                        'revision' => 1, 'actor_id' => null, 'source_sha256' => $hash,
                    ]);
                    if (!$evaluation->wasRecentlyCreated) {
                        continue;
                    }

                    DB::table('ppb_evaluation_events')->insert([
                        'evaluation_id' => $evaluation->id, 'request_id' => (string) \Illuminate\Support\Str::uuid(),
                        'operation' => 'monthly_create', 'payload_sha256' => $hash, 'actor_id' => null,
                        'after_json' => json_encode(['evaluation' => $evaluation->getAttributes(), 'operation_payload' => []], JSON_THROW_ON_ERROR),
                        'created_at' => now(),
                    ]);
                    ++$created;
                }
                $assertHeld();

                return ['created' => $created, 'skipped' => count($subjects) - $created];
            });
        };

        // SQLite has no MySQL advisory locks. Its transaction and unique key protect local runs.
        return DB::connection()->getDriverName() === 'sqlite'
            ? $write(static fn () => null)
            : (new EvaluationWriteLock)->run($write);
    }

    public function save(array $subject,string $month,string $operation,array $payload,string $requestId,int $revision,string $sourceHash,int $actor,bool $local=false): array
    {
        abort_unless(in_array($operation,['manual','rate','rebuild','input','salary_snapshot'],true),422);
        abort_unless(preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/iD',$requestId),422);
        $load = $local ? fn () => $this->service->loadLocal($subject, $month) : fn () => $this->service->load($subject, $month);
        $fingerprint=hash('sha256',json_encode([$subject['type'],$subject['id'],$month,$operation,$payload,$revision,$sourceHash,$actor,...($local ? ['v2-schedule'] : [])],JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
        $existing=DB::table('ppb_evaluation_events')->where('request_id',$requestId)->first();
        if($existing)return $this->receipt($existing,$fingerprint);
        $resultChanged=false;
        $receipt = (new EvaluationWriteLock)->run(function($assertHeld)use(&$resultChanged,$subject,$month,$operation,$payload,$requestId,$revision,$sourceHash,$actor,$fingerprint,$load,$local){
            // Another subject/month may have saved while we waited for exclusion.
            $again=DB::table('ppb_evaluation_events')->where('request_id',$requestId)->first();
            if($again)return $this->receipt($again,$fingerprint);
            $report=$load();
            abort_unless(hash_equals($report['source_sha256'],$sourceHash),409,'來源資料已變更，請重新讀取後再評鑑。');
            return DB::transaction(function()use(&$resultChanged,$subject,$month,$operation,$payload,$requestId,$revision,$sourceHash,$actor,$fingerprint,$report,$assertHeld,$load,$local){
                $assertHeld();
                // Recheck after locking the game, before creating the evaluation or changing its rating.
                if ($operation==='rate' && array_key_exists('result_state',$payload) && $payload['source_type']==='v2' && Schema::hasTable('ppb_pick_results')) {
                    $target=collect($report['current']['selected']['records'])->first(fn($p)=>$p['_source_type']==='v2' && $p['_source_id']===(int)$payload['source_id']);
                    abort_unless($target,422);
                    DB::table('ppb_games')->where('id',$target['_game_id'])->lockForUpdate()->firstOrFail();
                    abort_unless(hash_equals($load()['source_sha256'],$sourceHash),409,'來源資料已變更，請重新讀取後再評鑑。');
                }
                // Unique request and subject/month indexes close concurrent-create races.
                DB::table('ppb_evaluations')->insertOrIgnore(['subject_type'=>$subject['type'],'subject_id'=>$subject['id'],'month'=>$month,'revision'=>0,'source_sha256'=>$sourceHash,'created_at'=>now(),'updated_at'=>now()]);
                $evaluation=PpbEvaluation::where('subject_type',$subject['type'])->where('subject_id',$subject['id'])->where('month',$month)->lockForUpdate()->firstOrFail();
                $again=DB::table('ppb_evaluation_events')->where('request_id',$requestId)->first();
                if($again)return $this->receipt($again,$fingerprint);
                abort_unless($evaluation->revision===$revision,409,'評鑑已由其他操作更新，請重新讀取。');
                $before=$evaluation->getAttributes();$changes=$revision===0 && !$local?$report['manual']:[];
                // A first record-rating must recompute against the source manual
                // baseline, not the newly inserted row's nullable SQL defaults.
                if($revision===0 && !$local){$evaluation->fill($report['manual']);$evaluation->save();}
                if($operation==='manual'){
                    $weeks=array_intersect_key($payload,array_fill_keys(array_map(fn($w)=>'score_interaction_w'.$w,range(1,5)),true));
                    $changes=array_replace($changes,$this->interaction->manual($weeks,$payload['score_interaction_feedback']??0));
                    abort_unless($changes['score_interaction_avg']===null||abs($changes['score_interaction_avg'])<=999999.99,422,'互動平均超出可儲存範圍。');
                    $changes['score_initiative']=(int)$payload['score_initiative'];$changes['score_extra_adjustment']=(int)$payload['score_extra_adjustment'];
                }elseif($operation==='rate'){
                    $pick=null;
                    foreach($report['current']['selected']['records'] as $p)if($p['_source_type']===$payload['source_type']&&$p['_source_id']===(int)$payload['source_id'])$pick=$p;
                    abort_unless($pick!==null,422,'稿件不屬於本月份與分析師。');
                    if ($local) {
                        $game = DB::table('ppb_games')->where('id', $pick['_game_id'])->lockForUpdate()->first(['status']);
                        $assignment = DB::table('ppb_assignments')->where('id', $pick['_assignment_id'])
                            ->where('game_id', $pick['_game_id'])->where('kind', $pick['_kind'])->lockForUpdate()->first();
                        abort_unless($game && $game->status !== 'cancelled' && $assignment && $assignment->status === 'active'
                            && (int) $assignment->current_analyst_id === $subject['native_id'], 409,
                            '賽事或分析師指派已變更，請重新讀取。');
                    }
                    $values=array_intersect_key($payload,array_fill_keys(LegacyScheduleCalculator::RATING_FIELDS,true));
                    abort_unless(count($values)===9,422);
                    if($payload['source_type']==='legacy')abort_if(array_key_exists('result_state',$payload),422,'舊稿勝負唯讀。');
                    $values+=['subject_type'=>$subject['type'],'subject_id'=>$subject['id'],'month'=>$month,'source_sha256'=>$sourceHash,'actor_id'=>$actor,'updated_at'=>now()];
                    if(array_key_exists('result_state',$payload))$values['result_state']=$payload['result_state'];
                    $row=DB::table('ppb_evaluation_ratings')->where('source_type',$payload['source_type'])->where('source_id',$payload['source_id'])->first();
                    $values['revision']=$row?(int)$row->revision+1:1;
                    // Keep the single 勝負 source (PickResults) in step with a result chosen in the rating modal.
                    if(array_key_exists('result_state',$payload)&&$payload['source_type']==='v2'&&!empty($pick['_assignment_id'])&&Schema::hasTable('ppb_pick_results')){
                        // M3/M4: same game lock as PickResultToggle, then re-check the source hash so a toggle committed
                        // while this save waited cannot be overwritten by the window's older result_state.
                        $gameId=(int)($pick['_game_id']??explode(':',(string)$pick['_schedule_key'])[1]??0);
                        $slot=DB::table('ppb_pick_results')->where('source_type','assignment')->where('source_id',(int)$pick['_assignment_id'])->lockForUpdate()->first();
                        $state=(int)($payload['result_state']??0);
                        $before=$slot?(int)$slot->result_state:(int)($pick['is_win']??0);
                        if($slot){
                            $resultRevision=(int)$slot->revision+1;
                            DB::table('ppb_pick_results')->where('id',$slot->id)->update(['result_state'=>$state,'revision'=>$resultRevision,'actor_id'=>$actor,'updated_at'=>now()]);
                        }else{
                            $resultRevision=1;
                            DB::table('ppb_pick_results')->insert(['source_type'=>'assignment','source_id'=>(int)$pick['_assignment_id'],'game_id'=>$gameId,'result_state'=>$state,'revision'=>1,'actor_id'=>$actor,'created_at'=>now(),'updated_at'=>now()]);
                        }
                        DB::table('ppb_schedule_events')->insert(['game_id'=>$gameId,'actor_id'=>$actor,'event'=>'pick.result_rated',
                            'detail_json'=>json_encode(['assignment_id'=>(int)$pick['_assignment_id'],'source_type'=>'assignment','source_id'=>(int)$pick['_assignment_id'],
                                'before'=>$before,'after'=>$state,'revision'=>$resultRevision],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),'created_at'=>now()]);
                        $resultChanged=true;
                    }
                    if($row)DB::table('ppb_evaluation_ratings')->where('id',$row->id)->update($values);
                    else DB::table('ppb_evaluation_ratings')->insert($values+['source_type'=>$payload['source_type'],'source_id'=>$payload['source_id'],'created_at'=>now()]);
                    // The full evaluation cache may include source periods outside the V2 copy.
                    if (!$local) {
                        $fresh=$load();
                        foreach(['score_delivery_time','score_compliance','score_professionalism'] as $f)$changes[$f]=$fresh['current']['cached'][$f];
                    }
                }elseif($operation==='input'){
                    $inputChange=(new EvaluationInputs)->write($subject,$month,$payload,$report['inputs'],$actor,$local);
                }elseif($operation==='salary_snapshot'){
                    abort_unless($payload===[],422,'薪酬快照僅使用伺服器已核對的計算結果。');
                    $salarySnapshot=(new EvaluationSalarySnapshot)->capture($report,$subject,$month,$sourceHash);
                }else $changes['next_rating_level']=$report['current']['next_rating']['rating_level'];
                $evaluation->fill($changes+['source_sha256'=>$sourceHash,'actor_id'=>$actor,'revision'=>$revision+1]);$evaluation->save();
                $after=['evaluation'=>$evaluation->getAttributes(),'operation_payload'=>$payload];
                if(isset($inputChange))$after['input_change']=$inputChange;
                if(isset($salarySnapshot))$after['salary_snapshot']=$salarySnapshot;
                DB::table('ppb_evaluation_events')->insert(['evaluation_id'=>$evaluation->id,'request_id'=>$requestId,'operation'=>$operation,'payload_sha256'=>$fingerprint,'actor_id'=>$actor,'before_json'=>json_encode($before,JSON_THROW_ON_ERROR),'after_json'=>json_encode($after,JSON_THROW_ON_ERROR),'created_at'=>now()]);
                return ['replayed'=>false,'request_id'=>$requestId,'revision'=>$evaluation->revision];
            },1);
        });
        // M4: like PickResultToggle, drop the unsettled badge cache after the result write committed.
        if(!empty($resultChanged))\App\Services\Ppb\LegacyUnsettledCount::forgetToday();
        return $receipt;
    }
    private function receipt(object $event,string $fingerprint): array
    {
        abort_unless(hash_equals($event->payload_sha256,$fingerprint),409,'同一請求編號不可重用於不同內容。');
        $after=json_decode($event->after_json,true,512,JSON_THROW_ON_ERROR);
        return ['replayed'=>true,'request_id'=>$event->request_id,'revision'=>(int)$after['evaluation']['revision']];
    }
}
