<?php
namespace App\Services\Ppb\Labor;

use App\Models\PpbAnalyst;
use App\Services\Ppb\Evaluation\{EvaluationSubjects,EvaluationService};
use App\Services\Ppb\RatingPayDetails;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class SalaryRewardData
{
    public function previousMonth(): string
    {
        // savePdf/saveAllPdf: fixed previous month, never supplied by the request.
        return CarbonImmutable::now('Asia/Taipei')->startOfMonth()->subMonth()->format('Y-m');
    }
    public function build(int $id,?string $month=null): array
    {
        $analyst=PpbAnalyst::findOrFail($id);
        $month ??= $this->previousMonth(); $subject=$this->subject($analyst);
        // Local imported/native records only: never call legacy generation, DB writes or LINE here.
        $report=app(EvaluationService::class)->loadLocal($subject,$month,null,true);
        // LaborRewardPdfController:1236–1285 counts every long pick, without a content/result test.
        // A native scheduled slot is the V2 equivalent before its first submission. Do not change
        // the existing salary/report page; augment only this document's long-row selection.
        $covered=array_fill_keys(array_column($report['current']['selected']['salary_long'],'_assignment_id'),true);
        $start=CarbonImmutable::createFromFormat('!Y-m',$month,'Asia/Taipei');
        $slots=DB::table('ppb_assignments as a')->join('ppb_games as g','g.id','=','a.game_id')
            ->where('a.current_analyst_id',$id)->where('a.kind','long')->where('a.status','active')
            ->where('g.recommended_at','>=',$start->utc()->toDateTimeString())
            ->where('g.recommended_at','<',$start->addMonth()->utc()->toDateTimeString())
            ->orderBy('g.recommended_at')->orderBy('a.id')->get(['a.id','a.game_id','g.game_type','g.game_number','g.recommended_at']);
        foreach($slots as $slot)if(!isset($covered[(int)$slot->id])) {
            $report['current']['selected']['salary_long'][]=['_source_type'=>'v2_assignment','_source_id'=>(int)$slot->id,
                '_assignment_id'=>(int)$slot->id,'_schedule_key'=>'v2:'.$slot->game_id,
                '_game_code'=>((int)$slot->game_type===1?'G':'E').$slot->game_number,
                'recommended_time'=>CarbonImmutable::parse($slot->recommended_at,'UTC')->tz('Asia/Taipei')->toDateTimeString()];
        }
        $report['current']['salary']['long']=app(\App\Services\Ppb\Evaluation\LegacyRatingCalculator::class)
            ->longPickPay(count($report['current']['selected']['salary_long']));
        // Source order: recommended_time ASC, pick id ASC (native equivalent uses assignment id).
        foreach(['salary_short','salary_long'] as $kind)usort($report['current']['selected'][$kind],
            fn($a,$b)=>[$a['recommended_time'],(int)$a['_source_id']]<=>[$b['recommended_time'],(int)$b['_source_id']]);
        usort($report['_pay_details']['videos'],fn($a,$b)=>[$a['scheduled_at'],(int)$a['id']]<=>[$b['scheduled_at'],(int)$b['id']]);
        $details=[];
        foreach(['short','long','video','absence'] as $kind) {
            $details[$kind]=app(RatingPayDetails::class)->build($report,$kind,$month,$analyst->name);
        }
        $data=app(SalaryRewardTemplate::class)->data($analyst->name,$month,$details);
        $data['other_fees']=app(\App\Services\Ppb\SalaryOtherFees::class)->rows($id,$month);
        $notice=$this->noticeFromReport($report,$analyst);
        return compact('month','data','notice');
    }
    public function notice(int $id,string $month): array
    {
        // Source computes notice at send time, even if the PDF was generated earlier.
        $analyst=PpbAnalyst::findOrFail($id);$subject=$this->subject($analyst);
        return $this->noticeFromReport(app(EvaluationService::class)->loadLocal($subject,$month),$analyst);
    }
    private function subject(PpbAnalyst $analyst): array
    {
        // Source buildDataFromDatabase:947–960 only requires an existing profile.
        // user_type IN(0,1) applies to batch operations, not a single generation.
        // Keep the verified legacy/native identity mapping; never equate their PKs.
        return app(EvaluationSubjects::class)->forNative((int)$analyst->id)+[
            'native_id'=>(int)$analyst->id,'label'=>$analyst->name,
            'rating_level'=>$analyst->rating_level,'analyst_level'=>$analyst->analyst_level];
    }
    private function noticeFromReport(array $report,PpbAnalyst $analyst): array
    {
        // LaborRewardPdfController:324–440,530–715.
        $level=(int)($report['current']['level']??$analyst->rating_level??0);
        $next=(int)($report['recorded_next_level']??$level);$labels=[0=>'C',1=>'B',2=>'A',3=>'S'];
        return ['score'=>(int)$report['current']['rating']['total_score'],
            'next_level_text'=>$labels[$next]??'C','change_text'=>$next>$level?'升級':($next<$level?'降級':'維持')];
    }

}
