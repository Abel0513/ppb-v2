<?php
namespace App\Services\Ppb\Line;
use App\Models\PpbAnalyst;
use App\Support\Ppb\MaskedLineId;
use Illuminate\Support\Facades\{DB,Schema,Crypt};
use Illuminate\Pagination\LengthAwarePaginator;

/** Owner-requested D1–D5 lifecycle. All operations are V2-only; never contact LINE or legacy DB. */
class LineBindingAdmin
{
    public function __construct(private LinePolicy $policy,private LineBindings $bindings,private LinePendingContacts $pending,private LineWebhook $webhook){}
    public const MANUAL_ERRORS=[
        'LINE_PROD_BIND_DISABLED'=>'目前不是正式模式或正式綁定尚未開放，這個欄位暫時不能使用；請到『分析師資料管理』處理。',
        'LINE_UNIQUE_INDEX_REQUIRED'=>'目前無法確認 LINE 帳號是否重複綁定，請聯繫管理員。',
        'LINE_BINDING_HISTORY_REQUIRED'=>'目前無法記錄綁定異動，請聯繫管理員。',
        'LINE_PENDING_BIND_CONFLICT'=>'這個 LINE 已綁定給其他分析師。',
        'LINE_PROD_BINDING_DENIED'=>'LINE ID 格式不正確。',
        'LINE_PENDING_TARGET_DENIED'=>'這位分析師目前不能綁定（停用或不在正式名單）。',
        'LINE_OWNER_REQUIRED'=>'僅系統管理員可修改 LINE 綁定。',
        'LINE_PENDING_REALM_REQUIRED'=>'LINE 頻道設定尚未就緒。',
    ];
    public function manualBlocked():?string{return config('ppb_line.mode')!=='production'?'LINE_PROD_BIND_DISABLED':$this->blocked();}
    /** Read-only form preflight; transactional manual() still rechecks every write gate. */
    public function manualProblem(?PpbAnalyst $analyst,mixed $user,string $status):?string
    {
        if($code=$this->manualBlocked())return $code;
        if(!is_string($user)||!preg_match('/^U[0-9a-f]{32}$/D',$user))return 'LINE_PROD_BINDING_DENIED';
        if($status!=='active'||($analyst&&($analyst->status!=='active'||!$this->policy->allowed((int)$analyst->id))))return 'LINE_PENDING_TARGET_DENIED';
        if (Schema::hasColumn('ppb_line_pending_contacts','staff_id') && DB::table('ppb_line_pending_contacts')
            ->where('realm_hash',$this->webhook->realm())->where('user_hash',$this->policy->userHash($user))
            ->whereNotNull('staff_id')->exists()) return 'LINE_PENDING_BIND_CONFLICT';
        try{if($this->bindings->productionQuery($user)->when($analyst,fn($q)=>$q->whereKeyNot($analyst->id))->exists())return 'LINE_PENDING_BIND_CONFLICT';}
        catch(\Illuminate\Database\QueryException $e){throw new \RuntimeException('LINE_ADMIN_READ_FAILED');}
        return null;
    }
    public function blocked(bool $binding=true):?string
    {
        if(config('ppb_line.mode')==='production'){
            if(!config('ppb_line.admin_production_bind_enabled'))return 'LINE_PROD_BIND_DISABLED';
            if($binding&&!Schema::hasIndex('ppb_analysts','ppb_analysts_line_id_uq'))return 'LINE_UNIQUE_INDEX_REQUIRED';
        }
        if(!$this->pending->ready())return 'LINE_PENDING_REALM_REQUIRED';
        if(!Schema::hasTable('ppb_line_binding_history')||!Schema::hasColumn('ppb_line_bindings','revocation_key'))return 'LINE_BINDING_HISTORY_REQUIRED';
        return null;
    }
    private function guard(bool $binding=true):void{if($code=$this->blocked($binding))abort(409,$code);}
    private function write(callable $work,bool $binding=true):void
    {
        try{$this->guard($binding);DB::transaction($work,3);}
        catch(\Illuminate\Database\QueryException $e){
            if(in_array((int)($e->errorInfo[1]??0),[19,1062],true))abort(409,'LINE_PENDING_BIND_CONFLICT');
            throw new \RuntimeException('LINE_PENDING_WRITE_FAILED');
        }
    }
    private function history(int $id,int $actor,string $action,?string $old,?string $new,?string $event=null):void
    {
        \App\Services\Ppb\Labor\PayrollMonths::revoke('analyst',$id);
        DB::table('ppb_line_binding_history')->insert(['analyst_id'=>$id,'actor_id'=>$actor,'action'=>$action,'mode'=>config('ppb_line.mode'),
            'realm_hash'=>$this->webhook->realm(),'old_user_hash'=>$old,'new_user_hash'=>$new,'created_at'=>now()]);
        DB::table('ppb_auth_audits')->insert(['account_id'=>$actor,'event'=>$event??'line-admin:'.$action.'#'.$id,'ip'=>null,'user_agent'=>null,'created_at'=>now()]);
    }
    private function active(int $id):?object
    {
        return config('ppb_line.mode')==='test'?$this->bindings->testQuery()->where('analyst_id',$id)->lockForUpdate()->first():null;
    }
    private function contact(int $id,string $version):array
    {
        $row=DB::table('ppb_line_pending_contacts')->where('id',$id)->where('realm_hash',$this->webhook->realm())->lockForUpdate()->first();
        abort_unless($row&&empty($row->staff_id)&&$row->status==='pending'&&hash_equals($this->pending->version($row),$version),409,'LINE_PENDING_STALE');
        $user=$this->pending->identity($row);abort_unless($user!==null,409,'LINE_PENDING_IDENTITY_UNREADABLE');
        return [$row,$user];
    }
    private function target(int $id):PpbAnalyst
    {
        $a=PpbAnalyst::whereKey($id)->lockForUpdate()->first();
        abort_unless($a&&$a->status==='active'&&(config('ppb_line.mode')==='test'||$this->policy->allowed($id)),422,'LINE_PENDING_TARGET_DENIED');return $a;
    }
    private function formalName(PpbAnalyst $a,?string $name):void
    {
        if (trim((string) $name) === '') return;
        $changes=[];foreach(['name','display_name'] as $field)if(in_array($a->$field,config('ppb_line.temporary_names',[]),true)){
            abort_unless(!in_array(trim($name),config('ppb_line.temporary_names',[]),true),422,'LINE_PENDING_FORMAL_NAME_REQUIRED');$changes[$field]=trim($name);
        }
        if($changes)DB::table('ppb_analysts')->where('id',$a->id)->update($changes);
    }
    private function install(PpbAnalyst $a,object $row,string $user):void
    {
        if(config('ppb_line.mode')==='test'){
            abort_if($a->line_id!==null&&$a->line_id!=='',409,'LINE_PENDING_BIND_CONFLICT');
            abort_if($this->bindings->testQuery()->where(fn($q)=>$q->where('user_hash',$row->user_hash)->orWhere('analyst_id',$a->id))->lockForUpdate()->exists(),409,'LINE_PENDING_BIND_CONFLICT');
            $this->bindings->bindTestForOwner($a->id,$user);
        }else{
            $name=null;try{if($row->line_display_name_encrypted!==null)$name=Crypt::decryptString($row->line_display_name_encrypted);}catch(\Throwable $e){}
            $this->bindings->bindProduction($a->id,$user,$name);
        }
        DB::table('ppb_line_pending_contacts')->where('id',$row->id)->update(['status'=>'resolved','updated_at'=>now()]);
    }
    public function bind(int $contact,int $id,string $version,?string $name,int $actor):void
    {
        $this->write(function()use($contact,$id,$version,$name,$actor){
            $a=$this->target($id);[$row,$user]=$this->contact($contact,$version);
            $this->formalName($a,$name);$this->install($a,$row,$user);$this->history($id,$actor,'bind',null,$row->user_hash,'line#'.$row->id.':'.$id.(config('ppb_line.mode')==='production'?':prod':''));
        });
    }
    public function revision(PpbAnalyst $a):string
    {
        $binding=config('ppb_line.mode')==='test'?(Schema::hasTable('ppb_line_bindings')?$this->bindings->testQuery()->where('analyst_id',$a->id)->orderBy('id')->get(['id','analyst_id','user_hash'])->toArray():[]):$a->line_id;
        return hash_hmac('sha256',serialize([$a->only(['id','name','display_name','status','line_id','user_type']),$binding,$this->policy->context(),$this->webhook->realm()]),(string)config('app.key'));
    }
    private function release(PpbAnalyst $a,?object $old=null):array
    {
        $user=null;$name=null;$hash=null;
        if($old){
            $hash=$old->user_hash;
            $saved=DB::table('ppb_line_pending_contacts')->where('realm_hash',$this->webhook->realm())->where('user_hash',$hash)->first();
            if($saved){$user=$this->pending->identity($saved);$name=$saved->line_display_name_encrypted;}
            DB::table('ppb_line_bindings')->where('id',$old->id)->update(['revocation_key'=>$old->id,'revoked_at'=>now(),'updated_at'=>now()]);
        }else{
            abort_unless(is_string($a->line_id)&&$a->line_id!=='',409,'LINE_BINDING_STALE');
            $user=$a->line_id;$hash=$this->policy->userHash($user);$name=$a->line_name!==null?Crypt::encryptString($a->line_name):null;
            DB::table('ppb_analysts')->where('id',$a->id)->update(['line_id'=>null]);
        }
        $key=['realm_hash'=>$this->webhook->realm(),'user_hash'=>$hash];
        $old=DB::table('ppb_line_pending_contacts')->where($key)->lockForUpdate()->first();
        $values=['status'=>'pending','updated_at'=>now()];
        if(!$old&&$user!==null)$values+=['created_at'=>now(),'line_user_id_encrypted'=>Crypt::encryptString($user),'line_display_name_encrypted'=>$name];
        if($old)DB::table('ppb_line_pending_contacts')->where('id',$old->id)->update($values);elseif($user!==null)DB::table('ppb_line_pending_contacts')->insert($key+$values);
        return ['hash'=>$hash,'recoverable'=>$user!==null];
    }
    public function change(int $id,string $revision,int $actor,?int $contact=null,?string $contactRevision=null,?string $formalName=null):bool
    {
        $recoverable=true;
        $this->write(function()use($id,$revision,$actor,$contact,$contactRevision,$formalName,&$recoverable){
            $a=PpbAnalyst::whereKey($id)->lockForUpdate()->first();abort_unless($a&&hash_equals($this->revision($a),$revision),409,'LINE_BINDING_STALE');
            $next=$contact!==null?$this->contact($contact,(string)$contactRevision):null;
            if($next)$this->target($id);
            $test=$this->active($id);
            $old=$this->release($a,$test);
            $recoverable=$old['recoverable'];
            if($test && $a->line_id!==null && $a->line_id!==''){
                $this->history($id,$actor,'unbind',$old['hash'],null);
                $old=$this->release($a);
            }
            if($next){$a->refresh();$this->formalName($a,$formalName);$this->install($a,$next[0],$next[1]);}
            $this->history($id,$actor,$next?'swap':'unbind',$old['hash'],$next?$next[0]->user_hash:null);
        },$contact!==null);
        return $recoverable;
    }
    /** D5 hand-paste remains possible, but cannot bypass owner/production/index/conflict/history gates. */
    public function manual(int $id,string $user,?string $name,int $actor):void
    {
        abort_unless(config('ppb_line.mode')==='production',409,'LINE_PROD_BIND_DISABLED');
        $this->write(function()use($id,$user,$name,$actor){
            $a=$this->target($id);if($a->line_id===$user)return;
            abort_unless(preg_match('/^U[0-9a-f]{32}$/D',$user),422,'LINE_PROD_BINDING_DENIED');
            $contact = DB::table('ppb_line_pending_contacts')->where('realm_hash',$this->webhook->realm())
                ->where('user_hash',$this->policy->userHash($user))->lockForUpdate()->first();
            abort_if(!empty($contact->staff_id),409,'LINE_PENDING_BIND_CONFLICT');
            $old=$a->line_id!==null&&$a->line_id!==''?$this->release($a)['hash']:null;
            $this->bindings->bindProduction($id,$user,$name);
            $hash=$this->policy->userHash($user);
            DB::table('ppb_line_pending_contacts')->where('realm_hash',$this->webhook->realm())->where('user_hash',$hash)->update(['status'=>'resolved','updated_at'=>now()]);
            $this->history($id,$actor,$old?'manual_swap':'manual_bind',$old,$hash);
        });
    }
    public function staffOverview($people): array
    {
        $available = Schema::hasColumn('ppb_line_pending_contacts', 'staff_id');
        $blocked = $available ? $this->blocked() : 'LINE_STAFF_SCHEMA_REQUIRED';
        $unbindBlocked = $available ? $this->blocked(false) : $blocked;
        $linePending = $blocked ? ['choices'=>[]] : $this->pending->listing();
        $contacts = $available ? DB::table('ppb_line_pending_contacts')
            ->where('realm_hash', $this->webhook->realm())->whereIn('staff_id', $people->pluck('id'))->get()->keyBy('staff_id') : collect();
        $bindings = [];
        foreach ($people as $person) {
            $row = $contacts->get($person->id);
            $name = '';
            if ($row?->line_display_name_encrypted) {
                try {
                    $name = MaskedLineId::redact(Crypt::decryptString($row->line_display_name_encrypted));
                } catch (\Illuminate\Contracts\Encryption\DecryptException) {
                    $name = '名稱未取得';
                }
            }
            $bindings[$person->id] = ['name'=>$name, 'revision'=>$row ? $this->pending->version($row) : null];
        }

        return compact('bindings','linePending','blocked','unbindBlocked');
    }

    public function changeStaff(int $id, string $category, string $action, array $data, int $actor): void
    {
        abort_unless(Schema::hasColumn('ppb_line_pending_contacts','staff_id'), 409, 'LINE_STAFF_SCHEMA_REQUIRED');
        $this->write(function () use ($id, $category, $action, $data, $actor) {
            $person = DB::table('ppb_staff')->where('id',$id)->where('category',$category)->lockForUpdate()->first();
            abort_unless($person, 404);
            $contacts = DB::table('ppb_line_pending_contacts')->where('realm_hash',$this->webhook->realm());
            $old = (clone $contacts)->where('staff_id',$id)->lockForUpdate()->first();
            if ($action === 'bind') {
                abort_if($old, 409, 'LINE_PENDING_BIND_CONFLICT');
            } else {
                abort_unless($old && hash_equals($this->pending->version($old),$data['revision_token']),409,'LINE_BINDING_STALE');
                (clone $contacts)->where('id',$old->id)->update(['staff_id'=>null,'status'=>'pending','updated_at'=>now()]);
            }
            if ($action !== 'unbind') {
                [$row,$user] = $this->contact($data['contact_id'],$data['contact_revision']);
                $analysts = config('ppb_line.mode') === 'test'
                    ? $this->bindings->testQuery()->where('user_hash',$row->user_hash)
                    : $this->bindings->productionQuery($user);
                abort_if($analysts->lockForUpdate()->exists() || $row->id === ($old?->id),409,'LINE_PENDING_BIND_CONFLICT');
                (clone $contacts)->where('id',$row->id)->update(['staff_id'=>$id,'status'=>'resolved','updated_at'=>now()]);
            }
            \App\Services\Ppb\Labor\PayrollMonths::revoke('staff',$id);
            DB::table('ppb_staff_document_links')->where('staff_id',$id)->update(['token_hash'=>null]);
            DB::table('ppb_auth_audits')->insert(['account_id'=>$actor,'event'=>"staff-line:$action#$id",
                'ip'=>null,'user_agent'=>null,'created_at'=>now()]);
        }, $action !== 'unbind');
    }

    public function overview(string $keyword,string $filter,int $page,string $path):LengthAwarePaginator
    {
        $formal=DB::table('ppb_analysts')->whereNotNull('line_id')->where('line_id','!=','')->pluck('line_id')->countBy();
        $test=Schema::hasTable('ppb_line_bindings')?$this->bindings->testQuery()->get()->groupBy('analyst_id'):collect();
        $rows=PpbAnalyst::query()->with('account:id,username')->when($keyword!=='',function($q)use($keyword){$like='%'.addcslashes($keyword,'%_\\').'%';$q->where(fn($s)=>$s->where('name','like',$like)->orWhere('display_name','like',$like));})->orderByDesc('id')->get()->map(function($a)use($formal,$test){
            $value=$a->line_id;$count=0;$masked='••••';
            if(config('ppb_line.mode')==='production'){$count=$value!==null&&$value!==''?($formal[$value]??0):0;$masked=MaskedLineId::mask($value??'');}
            else{$bindings=$test[$a->id]??collect();$count=$bindings->count();$contact=$count===1?DB::table('ppb_line_pending_contacts')->where('realm_hash',$this->webhook->realm())->where('user_hash',$bindings[0]->user_hash)->first():null;$masked=MaskedLineId::mask($contact?($this->pending->identity($contact)??''):'');}
            if(config('ppb_line.mode')==='test' && $count===0 && $value!==null && $value!==''){
                $count=1;
                $masked=MaskedLineId::mask($value);
            }
            return ['username'=>MaskedLineId::redact($a->account?->username),'id'=>$a->id,'name'=>MaskedLineId::redact($a->name),'display_name'=>MaskedLineId::redact($a->display_name),'line_name'=>MaskedLineId::redact($a->line_name),'user_type'=>$a->user_type,'status'=>$a->status,'count'=>$count,'masked_id'=>$masked,'formal'=>$value!==null&&$value!=='','revision'=>$this->revision($a)];
        })->filter(fn($a)=>match($filter){'unbound'=>$a['count']===0,'bound'=>$a['count']===1,'anomaly'=>$a['count']>1,'inactive'=>$a['status']!=='active',default=>true})->values();
        return (new LengthAwarePaginator($rows->forPage($page,20)->values(),$rows->count(),20,$page,['path'=>$path]))->withQueryString();
    }
}
