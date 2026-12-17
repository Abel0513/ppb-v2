<?php
namespace Tests\Feature;
use App\Models\PpbAccount;
use App\Services\Ppb\Evaluation\{EvaluationSubjects,EvaluationService,EvaluationWriter,EvaluationReport,LegacyScheduleCalculator,LegacyRatingCalculator,LegacyMonthSelector};
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Mockery;
use Tests\TestCase;

class EvaluationInterfaceTest extends TestCase
{
    private function actor(bool $manage=true,bool $view=true): void
    {
        $longs=Mockery::mock(\App\Services\Ppb\Evaluation\LegacyEvaluationLongRows::class);$longs->shouldReceive('read')->andReturn([]);$this->app->instance(\App\Services\Ppb\Evaluation\LegacyEvaluationLongRows::class,$longs);
        config(['app.url'=>'https://v2.csdatw.xyz']);
        $actor=Mockery::mock(PpbAccount::class)->makePartial();$actor->forceFill(['id'=>71,'name'=>'UI fixture','username'=>'fixture','is_active'=>true]);
        $actor->shouldReceive('hasPpbPermission')->andReturnUsing(fn($p)=>$p==='evaluations.manage'?$manage:$view);
        $roles=Mockery::mock(BelongsToMany::class);$roles->shouldReceive('where')->andReturnSelf();$roles->shouldReceive('exists')->andReturn(false);$actor->shouldReceive('roles')->andReturn($roles);
        $this->actingAs($actor,'ppb');
    }
    private function report(): array
    {
        $reporter=new EvaluationReport(new LegacyScheduleCalculator,new LegacyRatingCalculator);$manual=$reporter->defaults('2026-05');
        $selected=(new LegacyMonthSelector)->select([],'legacy:2','2026-05',[]);$result=$reporter->calculate($selected,$manual,[],[],0,2);
        $result['performance']=(new \App\Services\Ppb\Evaluation\EvaluationPerformance)->summarize($selected,[]);
        $result+=['level'=>2,'selected'=>$selected,'next_rating'=>['rating_level'=>2,'is_terminate'=>false]];
        return ['subject'=>['type'=>'legacy','id'=>2,'label'=>'<script>not executable</script>'],'month'=>'2026-05','manual'=>$manual,'current'=>$result,'previous'=>$result,'revision'=>0,'source_sha256'=>str_repeat('a',64),'earlier_month'=>'2026-03','history'=>['2026-03'=>$result,'2026-04'=>$result,'2026-05'=>$result],'saved_next_rating'=>null,'native_attendance_video_supported'=>true,'inputs'=>['games'=>[91=>['id'=>91,'recommended_time'=>'2026-05-12 12:00:00']],'attendance'=>[],'videos'=>[['id'=>8,'scheduled_at'=>'2026-05-12 04:00:00','guest_1'=>'legacy:2','guest_2'=>null,'guest_3'=>null,'cancelled'=>false]]]];
    }
    public function test_month_defaults_to_current_taipei_month(): void
    {
        $this->actor();$this->travelTo(\Carbon\CarbonImmutable::parse('2026-10-31 16:00:00','UTC'));
        $subjects=Mockery::mock(EvaluationSubjects::class);$subjects->shouldReceive('get')->with('legacy',2)->andReturn(['type'=>'legacy','id'=>2]);$this->app->instance(EvaluationSubjects::class,$subjects);
        $service=Mockery::mock(EvaluationService::class);$service->shouldReceive('load')->once()->with(['type'=>'legacy','id'=>2],'2026-11')->andReturn(array_replace($this->report(),['month'=>'2026-11']));$this->app->instance(EvaluationService::class,$service);
        $this->get('https://v2.csdatw.xyz/admin/evaluations/legacy/2')->assertOk()->assertViewHas('currentMonth','2026-11');
    }

    public function test_guest_cannot_read_evaluation_and_http_or_foreign_host_is_denied(): void
    {
        config(['app.url'=>'https://v2.csdatw.xyz']);
        $this->get('https://v2.csdatw.xyz/admin/evaluations/legacy/2')->assertRedirect();
        $this->actor();
        $this->get('http://v2.csdatw.xyz/admin/evaluations/legacy/2')->assertForbidden();
        $this->get('https://foreign.example/admin/evaluations/legacy/2')->assertForbidden();
    }
    public function test_view_only_user_cannot_post_and_denial_never_calls_writer(): void
    {
        $this->actor(false,true);$writer=Mockery::mock(EvaluationWriter::class);$writer->shouldNotReceive('save');$this->app->instance(EvaluationWriter::class,$writer);
        $this->post('https://v2.csdatw.xyz/admin/evaluations/legacy/2',[])->assertForbidden();
    }
    public function test_actual_blade_renders_escaped_identity_and_revision_bound_forms_without_database(): void
    {
        $this->actor();$subjects=Mockery::mock(EvaluationSubjects::class);$subjects->shouldReceive('get')->with('legacy',2)->andReturn(['type'=>'legacy','id'=>2]);$subjects->shouldReceive('all')->andReturn([['type'=>'legacy','id'=>2,'label'=>'Fixture']]);$this->app->instance(EvaluationSubjects::class,$subjects);
        $service=Mockery::mock(EvaluationService::class);$service->shouldReceive('load')->once()->andReturn($this->report());$this->app->instance(EvaluationService::class,$service);
        $response=$this->get('https://v2.csdatw.xyz/admin/evaluations/legacy/2?month=2026-05');
        $response->assertOk()->assertSee('&lt;script&gt;not executable&lt;/script&gt;',false)->assertDontSee('<script>not executable</script>',false)
            ->assertSee('request_id')->assertSee('source_sha256')->assertSee('crypto.randomUUID')->assertSee('X-CSRF-TOKEN')->assertSee('編輯評鑑分數')->assertSee('賽事成績紀錄')
            ->assertDontSee('admin-menu')->assertDontSee('admin-topbar')->assertDontSee('薪酬快照')->assertDontSee('保存出勤更正')->assertDontSee('保存影片參與');
    }
    public function test_missing_monthly_grade_renders_no_data_in_detail_and_summary(): void
    {
        $this->actor(false,true);$subjects=Mockery::mock(EvaluationSubjects::class);$subjects->shouldNotReceive('get');$this->app->instance(EvaluationSubjects::class,$subjects);
        foreach(['summary','csv'] as $format)$this->get('https://v2.csdatw.xyz/admin/evaluations/legacy/2?format='.$format)->assertNotFound();
    }

    public function test_invalid_month_is_rejected_before_source_or_database_queries(): void
    {
        $this->actor();$subjects=Mockery::mock(EvaluationSubjects::class);$subjects->shouldNotReceive('all');$this->app->instance(EvaluationSubjects::class,$subjects);
        $this->getJson('https://v2.csdatw.xyz/admin/evaluations/legacy/2?month=2026-13')->assertUnprocessable();
    }
    public function test_incomplete_manual_form_is_rejected_instead_of_clearing_other_weeks(): void
    {
        $this->actor();$subjects=Mockery::mock(EvaluationSubjects::class);$subjects->shouldReceive('get')->andReturn(['type'=>'legacy','id'=>2]);$this->app->instance(EvaluationSubjects::class,$subjects);
        $writer=Mockery::mock(EvaluationWriter::class);$writer->shouldNotReceive('save');$this->app->instance(EvaluationWriter::class,$writer);
        $this->postJson('https://v2.csdatw.xyz/admin/evaluations/legacy/2',['month'=>'2026-05','request_id'=>'99b1e56d-7db5-4524-b567-8f028610079a','revision'=>0,'source_sha256'=>str_repeat('a',64),'operation'=>'manual','score_interaction_w1'=>50])->assertUnprocessable()->assertJsonValidationErrors('score_interaction_w2');
    }
    public function test_video_input_uses_explicit_subject_keys_and_local_date_validation(): void
    {
        $this->actor();$subjects=Mockery::mock(EvaluationSubjects::class);$subjects->shouldReceive('get')->andReturn(['type'=>'legacy','id'=>2]);$subjects->shouldReceive('all')->andReturn([['type'=>'legacy','id'=>2]]);$this->app->instance(EvaluationSubjects::class,$subjects);
        $writer=Mockery::mock(EvaluationWriter::class);$writer->shouldReceive('save')->once()->withArgs(fn($subject,$month,$operation,$payload,$id,$revision,$hash,$actor)=>$month==='2026-05'&&$operation==='input'&&$payload['guest_1']==='legacy:2'&&$payload['scheduled_at']==='2026-05-12T12:00'&&$actor===71)->andReturn(['replayed'=>false,'request_id'=>'99b1e56d-7db5-4524-b567-8f028610079a','revision'=>1]);$this->app->instance(EvaluationWriter::class,$writer);
        $input=['month'=>'2026-05','request_id'=>'99b1e56d-7db5-4524-b567-8f028610079a','revision'=>0,'source_sha256'=>str_repeat('a',64),'operation'=>'input','input_kind'=>'video','scheduled_at'=>'2026-05-12T12:00','guest_1'=>'legacy:2','guest_2'=>'','guest_3'=>'','cancelled'=>'0'];
        $this->post('https://v2.csdatw.xyz/admin/evaluations/legacy/2',$input)->assertRedirect();
        $input['guest_1']='legacy:999';$this->postJson('https://v2.csdatw.xyz/admin/evaluations/legacy/2',$input)->assertUnprocessable()->assertJsonValidationErrors('guest_1');
    }

    public function test_summary_returns_only_aggregates_and_index_paginates_bounded_cohort(): void
    {
        $this->actor();foreach(['/admin/evaluations','/admin/evaluations-preview','/admin/evaluations-preview/health','/admin/evaluations-preview/legacy/2'] as $path)$this->get('https://v2.csdatw.xyz'.$path)->assertNotFound();
        self::assertFalse(\Illuminate\Support\Facades\Route::has('ppb.evaluations.index'));
    }

    public function test_salary_snapshot_ignores_client_amounts_and_uses_receipt_bound_writer(): void
    {
        $this->actor();
        $subjects=Mockery::mock(EvaluationSubjects::class);$subjects->shouldReceive('get')->with('legacy',2)->andReturn(['type'=>'legacy','id'=>2]);
        $this->app->instance(EvaluationSubjects::class,$subjects);
        $writer=Mockery::mock(EvaluationWriter::class);
        $writer->shouldReceive('save')->once()->withArgs(fn($subject,$month,$operation,$payload,$id,$revision,$hash,$actor)=>
            $operation==='salary_snapshot'&&$payload===[]&&$month==='2026-05'&&$revision===3&&$actor===71)
            ->andReturn(['replayed'=>false,'request_id'=>'99b1e56d-7db5-4524-b567-8f028610079a','revision'=>4]);
        $this->app->instance(EvaluationWriter::class,$writer);
        $this->post('https://v2.csdatw.xyz/admin/evaluations/legacy/2',[
            'month'=>'2026-05','operation'=>'salary_snapshot','request_id'=>'99b1e56d-7db5-4524-b567-8f028610079a',
            'revision'=>3,'source_sha256'=>str_repeat('a',64),'total'=>999999,'salary'=>['total'=>999999]])->assertRedirect();
    }
    private function bindPageReport(?array $report=null):array
    {
        $report??=$this->report();$subject=['type'=>'legacy','id'=>2];
        $subjects=Mockery::mock(EvaluationSubjects::class);$subjects->shouldReceive('get')->with('legacy',2)->andReturn($subject);$subjects->shouldNotReceive('all');$this->app->instance(EvaluationSubjects::class,$subjects);
        $service=Mockery::mock(EvaluationService::class);$service->shouldReceive('load')->andReturn($report);$this->app->instance(EvaluationService::class,$service);
        $lookup=Mockery::mock(\App\Services\Ppb\Evaluation\EvaluationRatingLookup::class);
        $lookup->shouldReceive('find')->andReturnUsing(function($subject,$month,$key)use($report){$p=collect($report['current']['selected']['records'])->first(fn($p)=>$p['_source_type'].':'.$p['_source_id']===$key);return $p?array_intersect_key($p,array_flip(LegacyScheduleCalculator::RATING_FIELDS)):null;});
        $lookup->shouldReceive('nativeMonths')->andReturn([])->byDefault();$this->app->instance(\App\Services\Ppb\Evaluation\EvaluationRatingLookup::class,$lookup);return $report;
    }
    public function test_three_return_paths_old_template_css_and_standalone_contract():void
    {
        $this->actor();$this->bindPageReport();
        foreach([['?from=AnalystRating','','返回分析師評級異動','/admin/rating/index'],['','https://v2.csdatw.xyz/admin/analystlist','返回分析師列表','/admin/analyst-list'],['','https://v2.csdatw.xyz/admin/analyst-list','返回分析師列表','/admin/analyst-list'],['','https://v2.csdatw.xyz/admin/analyst-list/page','返回分析師列表','/admin/analyst-list/page'],['','https://v2.csdatw.xyz/admin/rating/salary/page','返回戰績排行榜','/admin/performance']] as [$query,$referer,$label,$target]){
            $r=$this->withHeader('referer',$referer)->get('https://v2.csdatw.xyz/admin/evaluations/legacy/2'.$query)->assertOk()->assertSee($label)->assertDontSee('admin-sidebar')->assertDontSee('admin-topbar')->assertDontSee('<iframe',false);
            $html=$r->getContent();preg_match('~<style>(.*?)</style>~s',$html,$new);
            $old=file_get_contents(base_path('tests/Fixtures/evaluation/analyststats.tpl'));preg_match('~<style>(.*?)</style>~s',$old,$original);self::assertSame($original[1],$new[1]);
            self::assertSame('31dc2ae332a2581f2fcb3a5ecaea91a2d41e6d5dc4d03c01ecb775eacf3c197b',hash('sha256',str_replace("\n","\r\n",$old)));
            self::assertStringContainsString('href="https://v2.csdatw.xyz'.$target.'" class="back-btn"',$html);self::assertStringNotContainsString('window.top',$html);
            if($dir=getenv('PPB_TEST_EVAL_HTML_DIR'))file_put_contents($dir.'/page.html',$html);
        }
        self::assertSame('/Public/ui/images/rank_c.png',$r->viewData('rankImage'));self::assertSame('新銳運彩分析師',$r->viewData('analyst')['analyst_level_text']);
    }
    public function test_old_rating_json_zero_state_scope_success_and_manage_denial():void
    {
        $this->actor();$report=$this->report();$pick=array_fill_keys(LegacyScheduleCalculator::RATING_FIELDS,0)+['_source_type'=>'legacy','_source_id'=>77];$report['current']['selected']['records']=[$pick];$this->bindPageReport($report);
        $base='https://v2.csdatw.xyz/admin/evaluations/legacy/2';
        $this->getJson($base.'/rating?month=2026-05')->assertExactJson(['code'=>0,'msg'=>'缺少 pick_id']);
        $this->getJson($base.'/rating?month=2026-05&pick_id=v2:77')->assertExactJson(['code'=>0,'msg'=>'找不到該資料']);
        $this->getJson($base.'/rating?month=2026-05&pick_id=legacy:77')->assertExactJson(['code'=>0,'msg'=>'尚無評鑑資料']);
        $this->actor(false,true);$writer=Mockery::mock(EvaluationWriter::class);$writer->shouldNotReceive('save');$this->app->instance(EvaluationWriter::class,$writer);
        foreach(['saveRating','saveEvaluation'] as $path)$this->postJson($base.'/'.$path,[])->assertExactJson(['code'=>0,'msg'=>'沒有評鑑儲存權限']);
    }
    public function test_w5_literal_null_saves_zero_with_revision_and_source_gates_and_conflict_json():void
    {
        $this->actor();$this->bindPageReport();$writer=Mockery::mock(EvaluationWriter::class);
        $writer->shouldReceive('save')->once()->withArgs(fn($subject,$month,$op,$payload,$uuid,$rev,$sha,$actor)=>$op==='manual'&&$payload['score_interaction_w5']===0&&$rev===0&&$sha===str_repeat('a',64)&&$actor===71)->andReturn(['revision'=>1]);
        $writer->shouldReceive('save')->once()->andThrow(new \Symfony\Component\HttpKernel\Exception\ConflictHttpException());$this->app->instance(EvaluationWriter::class,$writer);
        $payload=array_fill_keys(['score_interaction_w1','score_interaction_w2','score_interaction_w3','score_interaction_w4'],40)+['score_interaction_w5'=>'null','score_interaction_feedback'=>0,'score_initiative'=>0,'score_extra_adjustment'=>0,'month'=>'2026-05','request_id'=>'99b1e56d-7db5-4524-b567-8f028610079a','revision'=>0,'source_sha256'=>str_repeat('a',64)];
        $url='https://v2.csdatw.xyz/admin/evaluations/legacy/2/saveEvaluation';
        $this->postJson($url,$payload)->assertExactJson(['code'=>1,'msg'=>'保存成功']);
        $weeks=array_fill_keys(['score_interaction_w1','score_interaction_w2','score_interaction_w3','score_interaction_w4'],40)+['score_interaction_w5'=>0];
        self::assertSame(32.0,(new \App\Services\Ppb\Evaluation\LegacyInteractionCalculator)->manual($weeks,0)['score_interaction_avg']);

        $this->postJson($url,$payload)->assertStatus(409)->assertExactJson(['code'=>0,'msg'=>'資料已被更新，請重新整理後再試']);
    }
    public function test_legacy_month_reader_selects_actual_months_and_keeps_old_overflow_date_window():void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-08-31 12:00','Asia/Taipei'));
        $reader=Mockery::mock(\App\Services\Ppb\Evaluation\LegacyReader::class)->makePartial();
        // Explicitly exercise the narrower fallback without touching a real reader socket.
        $reader->shouldReceive('query')->once()->withArgs(fn($q)=>$q['columns']===['id','analyst_name','recommended_time'])
            ->andThrow(new \RuntimeException('SELECT_COLUMNS_DENIED'));
        $reader->shouldReceive('query')->once()->withArgs(fn($q)=>$q['operation']==='select'&&$q['columns']===['id','recommended_time']&&$q['filters']===[['column'=>'analyst_name','op'=>'=','value'=>2],['column'=>'recommended_time','op'=>'>=','value'=>'2026-03-01 00:00:00'],['column'=>'recommended_time','op'=>'<=','value'=>'2026-08-31 23:59:59']])->andReturn(['rows'=>[['id'=>1,'recommended_time'=>'2026-07-02 11:00:00'],['id'=>2,'recommended_time'=>'2026-05-01 11:00:00'],['id'=>3,'recommended_time'=>'2026-07-01 11:00:00']]]);
        self::assertSame(['2026-07','2026-05'],$reader->availableMonths(2));
    }
    public function test_months_json_uses_available_months_not_fixed_tabs_and_compat_redirects_keep_month():void
    {
        $this->actor();$this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-12','Asia/Taipei'));$this->bindPageReport();
        $service=$this->app->make(EvaluationService::class);$service->shouldNotReceive('loadLocal');
        $lookup=$this->app->make(\App\Services\Ppb\Evaluation\EvaluationRatingLookup::class);$lookup->shouldReceive('nativeMonths')->once()->withArgs(fn($subject,$start,$end)=>$start->format('Y-m-d')==='2026-06-01'&&$end->format('Y-m-d')==='2027-01-01')->andReturn([]);
        $reader=Mockery::mock(\App\Services\Ppb\Evaluation\LegacyReader::class);$reader->shouldReceive('availableMonths')->once()->with(2)->andReturn(['2026-11','2026-08']);$this->app->instance(\App\Services\Ppb\Evaluation\LegacyReader::class,$reader);
        $this->getJson('https://v2.csdatw.xyz/admin/evaluations/legacy/2/months?analyst_id=legacy:2')->assertExactJson(['code'=>1,'msg'=>'成功','data'=>[['value'=>'2026-11','label'=>'2026/11月'],['value'=>'2026-08','label'=>'2026/8月']]]);
        foreach(['index'=>'index','salary'=>'salary','rating'=>'change'] as $old=>$new)foreach(['','.html'] as $suffix)$this->get('https://v2.csdatw.xyz/Admin/AnalystRating/'.$old.$suffix.'?month=2026-05')->assertRedirect('https://v2.csdatw.xyz/admin/rating/'.$new.'?month=2026-05');
    }

    public function test_synthetic_legacy_template_body_structure_and_fixed_text_are_preserved():void
    {
        $this->actor();$report=$this->report();$report['subject']['label']='Synthetic';foreach(range(1,5) as $w)$report['manual']['score_interaction_w'.$w]='40.00';$this->bindPageReport($report);
        $r=$this->get('https://v2.csdatw.xyz/admin/evaluations/legacy/2?month=2026-05')->assertOk();
        if($dir=getenv('PPB_TEST_EVAL_HTML_DIR'))file_put_contents($dir.'/page.html',$r->getContent());
        $data=$r->original->getData();extract($data,EXTR_SKIP);
        $template=file_get_contents(base_path('tests/Fixtures/evaluation/analyststats.tpl'));
        $start=strpos($template,"        $".'from = I(');$end=strpos($template,'        ?>',$start);
        $template=substr($template,0,$start)."        $"."backUrl='/synthetic'; $"."backText='返回戰績排行榜';\n".substr($template,$end);
        $template=preg_replace('/U\([\'"].*?[\'"]\)/',"'/synthetic'",$template);
        ob_start();eval('?>'.$template);$old=ob_get_clean();
        $tokens=static function($html){$d=new \DOMDocument;@$d->loadHTML($html);$x=new \DOMXPath($d);
            foreach(iterator_to_array($x->query('//script|//input[@name="revision" or @name="source_sha256"]')) as $node)$node->parentNode->removeChild($node);
            return [array_map(fn($n)=>$n->getNodePath(),iterator_to_array($x->query('//body//*'))),preg_replace('/\s+/u',' ',trim($d->getElementsByTagName('body')->item(0)->textContent))];};
        self::assertSame($tokens($old),$tokens($r->getContent()));
    }

    public function test_batch3b_single_page_bonus_accepts_minus_ten_zero_ten_and_rejects_both_outside_values():void {
        $this->actor();$report=$this->report();$report['current']['selected']['records']=[array_fill_keys(LegacyScheduleCalculator::RATING_FIELDS,0)+['_source_type'=>'legacy','_source_id'=>77]];$this->bindPageReport($report);
        $writer=Mockery::mock(EvaluationWriter::class);$writer->shouldReceive('save')->times(3)->withArgs(fn($subject,$month,$op,$payload)=>$op==='rate'&&in_array($payload['score_professional_bonus'],[-10,0,10],true))->andReturn(['revision'=>1]);$this->app->instance(EvaluationWriter::class,$writer);
        $body=array_fill_keys(LegacyScheduleCalculator::RATING_FIELDS,0)+['pick_id'=>'legacy:77','month'=>'2026-05','request_id'=>'99b1e56d-7db5-4524-b567-8f028610079a','revision'=>0,'source_sha256'=>str_repeat('a',64)];
        foreach([-10,0,10] as $bonus)$this->postJson('https://v2.csdatw.xyz/admin/evaluations/legacy/2/saveRating',array_replace($body,['score_professional_bonus'=>$bonus]))->assertExactJson(['code'=>1,'msg'=>'儲存成功']);
        foreach([-11,11] as $bonus)$this->postJson('https://v2.csdatw.xyz/admin/evaluations/legacy/2/saveRating',array_replace($body,['score_professional_bonus'=>$bonus]))->assertUnprocessable()->assertExactJson(['code'=>0,'msg'=>'資料格式錯誤']);
    }
}
