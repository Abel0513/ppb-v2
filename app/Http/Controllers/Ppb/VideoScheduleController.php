<?php
namespace App\Http\Controllers\Ppb;
use App\Http\Controllers\Controller;
use App\Models\PpbAnalyst;
use App\Services\Ppb\Evaluation\{EvaluationSubjects,EvaluationService,EvaluationWriter,EvaluationWriteLock,LocalEvaluationData,VideoOrigins};
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
final class VideoScheduleController extends Controller {
 const WEEKS=[1=>'第一周',2=>'第二周',3=>'第三周',4=>'第四周',5=>'第五周'];
 public function people():array {
  $reverse=array_flip(app(EvaluationSubjects::class)->mappings());$people=[];
  foreach(PpbAnalyst::orderBy('id')->get(['id','name','display_name','user_type','color','background']) as $a){$id=$reverse[$a->id]??null;$people[]=['analyst_name'=>$a->display_name?:$a->name,'key'=>$id===null?'v2:'.$a->id:'legacy:'.$id,'type'=>$a->user_type===null?null:(int)$a->user_type,'colors'=>$a->scheduleColors(config('ppb_legacy_colors.'.$id))];}return $people;
 }
 public function page(Request $r) {
  if(!$r->route()->defaults['standalone'])return response()->view('ppb.legacy-admin.frame',['frameTitle'=>'影音班表','frameUrl'=>route('ppb.schedule.videos.page')]);
  $people=$this->people();$byKey=array_column($people,'analyst_name','key');$styles=[];foreach($people as $p)$styles[$p['analyst_name']]=$p['colors']??[];
  $grouped=[];
  foreach(DB::table('ppb_evaluation_videos')->orderBy('scheduled_at')->orderBy('id')->get() as $v){$date=CarbonImmutable::parse($v->scheduled_at,'UTC')->setTimezone('Asia/Taipei');$m=$date->format('Y-m');
   $item=['id'=>$v->id,'matchup'=>$v->sport_label??'','display_date'=>$date->format('n/j'),'schedule_week'=>self::WEEKS[$v->week_no]??'','host_name'=>$v->host_name??'','editor_name'=>$v->editor_name??''];
   foreach(range(1,3) as $i)$item['guest_'.$i.'_name']=$byKey[$v->{'guest_'.$i}]??'';$grouped[$m][]=$item;
  }krsort($grouped);$grouped=array_slice($grouped,0,6,true);$monthsList=$groupedList=[];
  foreach($grouped as $m=>$items){$monthsList[]=['yearMonth'=>$m,'label'=>substr($m,0,4).'/'.(int)substr($m,5).'月'];$groupedList[]=['yearMonth'=>$m,'items'=>$items];}
  return response()->view('ppb.legacy-admin.videos',['monthsList'=>$monthsList,'groupedList'=>$groupedList,'firstMonth'=>array_key_first($grouped),'analystStyles'=>$styles,'hosts'=>array_values(array_filter($people,fn($p)=>$p['type']===3)),'guests'=>array_values(array_filter($people,fn($p)=>in_array($p['type'],[0,1],true))),'editors'=>array_values(array_filter($people,fn($p)=>in_array($p['type'],[1,2],true))),'canManageVideos'=>$r->user('ppb')->hasPpbPermission('evaluations.manage'),'receiptUrls'=>collect($people)->mapWithKeys(fn($p)=>[$p['key']=>route('ppb.schedule.videos.receipt',explode(':',$p['key']),false)])->all(),'people'=>$people,'videoRevisions'=>DB::table('ppb_evaluation_videos')->pluck('revision','id')->all()])->header('Cache-Control','private, no-store');
 }
 /** V2 receipt fields are invisible adaptations; keep the old endpoint response envelope. */
 private function receipt(Request $r,array $rules,string $failure):array {
  try{return $r->validate($rules);}catch(\Illuminate\Validation\ValidationException){throw new \Illuminate\Http\Exceptions\HttpResponseException($this->json(0,$failure));}
 }
 private function json(int $status,string $msg,array $extra=[]){return response()->json(['status'=>$status,'msg'=>$msg]+$extra);}
 public function get(Request $r){
  if(!$r->integer('id'))return $this->json(0,'缺少必要參數');$v=DB::table('ppb_evaluation_videos')->find($r->integer('id'));if(!$v)return $this->json(0,'資料不存在');
  $names=array_column($this->people(),'analyst_name','key');$d=['video_revision'=>$v->revision,'receipt_url'=>route('ppb.schedule.videos.receipt',explode(':',$v->guest_1),false).'?month='.CarbonImmutable::parse($v->scheduled_at,'UTC')->timezone('Asia/Taipei')->format('Y-m'),'id'=>$v->id,'schedule_date'=>CarbonImmutable::parse($v->scheduled_at,'UTC')->timezone('Asia/Taipei')->format('Y-m-d'),'schedule_week'=>self::WEEKS[$v->week_no]??'','matchup'=>$v->sport_label,'host_name'=>$v->host_name,'editor_name'=>$v->editor_name];
  foreach(range(1,3) as $i)$d['guest_'.$i.'_name']=$names[$v->{'guest_'.$i}]??'';
  return $this->json(1,'',['data'=>$d]);
 }
 public function save(Request $r,EvaluationWriter $writer,LocalEvaluationData $data){
  if(!$r->isMethod('post'))return $this->json(0,'非法請求');$edit=$r->route()->defaults['edit'];
  if($edit&&!$r->integer('id'))return $this->json(0,'缺少必要參數');$old=$edit?DB::table('ppb_evaluation_videos')->find($r->integer('id')):null;if($edit&&!$old)return $this->json(0,'資料不存在');
  if(\Illuminate\Support\Facades\Validator::make($r->all(),array_fill_keys(['matchup','host_name','guest_1_name','guest_2_name','guest_3_name','editor_name','schedule_date','schedule_week'],'nullable|string'))->fails())return $this->json(0,'請填寫所有必填欄位');
  foreach($edit?['matchup','host_name']:['schedule_date','schedule_week','matchup','host_name'] as $field)if(!trim((string)$r->input($field)))return $this->json(0,'請填寫所有必填欄位');
  try{$date=$edit?CarbonImmutable::parse($old->scheduled_at,'UTC')->timezone('Asia/Taipei'):CarbonImmutable::createFromFormat('!Y-m-d',$r->input('schedule_date'),'Asia/Taipei');if(!$edit&&$date->format('Y-m-d')!==$r->input('schedule_date'))throw new \RuntimeException;}catch(\Throwable){return $this->json(0,'日期格式錯誤');}
  $week=$edit?(int)$old->week_no:array_search($r->input('schedule_week'),self::WEEKS,true);if(!$week)return $this->json(0,'請填寫所有必填欄位');
  $people=$this->people();$guests=[];foreach(range(1,3) as $i){$name=$r->input('guest_'.$i.'_name');$matches=array_values(array_filter($people,fn($p)=>$p['analyst_name']===$name&&in_array($p['type'],[0,1],true)));if($name&&count($matches)!==1)return $this->json(0,'請填寫所有必填欄位');$guests[]=$matches[0]['key']??null;}
  if(!$guests[0])return $this->json(0,'請填寫所有必填欄位');
  foreach(['host_name'=>[3],'editor_name'=>[1,2]] as $f=>$types){$name=$r->input($f);if($name&&!collect($people)->contains(fn($p)=>$p['analyst_name']===$name&&in_array($p['type'],$types,true)))return $this->json(0,'請填寫所有必填欄位');}
  $base=$this->receipt($r,['request_id'=>'required|uuid','revision'=>'required|integer|min:0','source_sha256'=>'required|regex:/^[a-f0-9]{64}$/D','video_revision'=>'required_with:id|integer|min:1'],$edit?'修改失敗，請稍後再試':'新增失敗，請稍後再試');
  $key=$edit?$old->guest_1:$guests[0];$subject=$data->roster()[$key]??abort(422);$month=$date->format('Y-m');
  $payload=['input_kind'=>'video','legacy_video_form'=>true,'video_id'=>$old?->id,'scheduled_at'=>$date->format('Y-m-d\TH:i'),'week_no'=>$week,'guest_1'=>$guests[0],'guest_2'=>$guests[1],'guest_3'=>$guests[2],'host_name'=>$r->input('host_name'),'editor_name'=>$r->input('editor_name'),'sport_label'=>$r->input('matchup'),'cancelled'=>(bool)($old->cancelled??false)]+array_intersect_key($base,['video_revision'=>true]);
  try{$writer->save($subject,$month,'input',$payload,$base['request_id'],(int)$base['revision'],$base['source_sha256'],(int)$r->user('ppb')->id,true);return $this->json(1,$edit?'修改成功':'新增成功');}
  catch(HttpExceptionInterface $e){return $this->json(0,$e->getMessage()?:($edit?'修改失敗，請稍後再試':'新增失敗，請稍後再試'));}catch(\Throwable){return $this->json(0,$edit?'修改失敗，請稍後再試':'新增失敗，請稍後再試');}
 }
 public function delete(Request $r){
  if(!$r->isMethod('post'))return $this->json(0,'非法請求');if(!$r->integer('id'))return $this->json(0,'缺少必要參數');$id=$r->integer('id');
  $old=DB::table('ppb_evaluation_videos')->find($id);if(!$old&&!$r->input('request_id'))return $this->json(0,'資料不存在');if($old&&VideoOrigins::legacy($old))return $this->json(0,'舊資料轉入後才能刪除');
  $base=$this->receipt($r,['request_id'=>'required|uuid','video_revision'=>'required|integer|min:1'],'缺少必要參數');$actor=(int)$r->user('ppb')->id;
  try{(new EvaluationWriteLock)->run(fn($held)=>DB::transaction(function()use($held,$id,$base,$actor){$held();
   foreach(DB::table('ppb_schedule_events')->where('game_id',0)->where('event','video.deleted')->get() as $event){$d=json_decode($event->detail_json,true);if(($d['request_id']??null)===$base['request_id']){abort_unless((int)$d['id']===$id&&(int)$event->actor_id===$actor,409,'此請求編號已使用。');return [];}}
   $row=DB::table('ppb_evaluation_videos')->where('id',$id)->lockForUpdate()->first();abort_unless($row,404,'資料不存在');abort_if(VideoOrigins::legacy($row),409,'舊資料轉入後才能刪除');abort_unless((int)$row->revision===(int)$base['video_revision'],409,'影片已由其他評鑑更新，請重新讀取。');
   DB::table('ppb_evaluation_videos')->where('id',$id)->delete();DB::table('ppb_schedule_events')->insert(['game_id'=>0,'event'=>'video.deleted','actor_id'=>$actor,'detail_json'=>json_encode(['id'=>$id,'request_id'=>$base['request_id']],JSON_THROW_ON_ERROR),'created_at'=>now()]);return [];
  }));return $this->json(1,'刪除成功');}catch(HttpExceptionInterface $e){return $this->json(0,in_array($e->getStatusCode(),[404,409])?$e->getMessage():'刪除失敗，請稍後再試');}catch(\Throwable){return $this->json(0,'刪除失敗，請稍後再試');}
 }
}
