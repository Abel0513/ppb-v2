<?php
namespace Tests\Support;

use App\Services\Ppb\Labor\{SalaryRewardData,SalaryRewardTemplate};
use Illuminate\Support\Facades\{DB,Schema};
use Mockery;

/** Payable, deterministic salary source for existing signature/authorization regressions. */
trait LaborBundleFixture
{
    protected function bundleSchemaAndSalary(): void
    {
        if(!Schema::hasTable('ppb_salary_documents')) (require database_path('migrations/2026_12_25_000034_create_ppb_salary_documents.php'))->up();
        (require database_path('migrations/2026_12_27_000037_add_labor_report_salary_month.php'))->up();
        if(!Schema::hasTable('ppb_labor_signature_events'))(require database_path('migrations/2026_12_27_000039_create_ppb_labor_signature_events.php'))->up();
        $data=Mockery::mock(SalaryRewardData::class)->makePartial();
        $data->shouldReceive('build')->andReturnUsing(function($id,$month=null){
            $month??=(new SalaryRewardData)->previousMonth();$details=[];
            foreach(['short','long','video','absence'] as $kind)$details[$kind]=['rows'=>[]];
            $details['video']['rows']=[['date'=>'11/22','week'=>'第三周','pay'=>600]];
            return ['month'=>$month,'data'=>app(SalaryRewardTemplate::class)->data(DB::table('ppb_analysts')->where('id',$id)->value('name'),$month,$details),'notice'=>[]];
        });
        $data->shouldReceive('notice')->andReturn(['score'=>72,'next_level_text'=>'S','change_text'=>'升級']);
        $this->app->instance(SalaryRewardData::class,$data);
    }
}
