<?php
namespace App\Services\Ppb\Line;

use App\Models\PpbAnalyst;
use Illuminate\Support\Facades\{Crypt,DB,Schema};

/** Admin preparation while login/webhook/effect flags stay off. Test bindings only. */
class LinePendingContacts
{
    public function __construct(private LinePolicy $policy,private LineBindings $bindings,private LineWebhook $webhook){}
    public function ready(): bool
    {
        $channel=(string)config('ppb_line.messaging_channel_id');$production=(string)config('ppb_line.production_messaging_channel_id');
        return config('ppb_line.mode')==='test' && $this->policy->ready()
            && preg_match('/^[0-9]+$/D',$channel) && preg_match('/^[0-9]+$/D',$production) && $channel!==$production
            && preg_match('/^U[0-9a-f]{32}$/D',(string)config('ppb_line.webhook_destination'))
            && Schema::hasTable('ppb_line_pending_contacts') && Schema::hasTable('ppb_line_bindings');
    }
    private function unboundQuery()
    {
        return DB::table('ppb_line_pending_contacts as p')->where('p.realm_hash',$this->webhook->realm())->where('p.status','pending')
            ->whereNotExists(fn($q)=>$q->selectRaw('1')->from('ppb_line_bindings as b')->where('b.provider_id',config('ppb_line.provider_id'))
                ->where('b.channel_id',config('ppb_line.channel_id'))->whereColumn('b.user_hash','p.user_hash'));
    }
    private function identity(object $row): ?string
    {
        try{$id=Crypt::decryptString($row->line_user_id_encrypted);}catch(\Throwable $e){return null;}
        return preg_match('/^U[0-9a-f]{32}$/D',$id) && hash_equals($row->user_hash,$this->policy->userHash($id))?$id:null;
    }
    public function version(object $row): string
    {
        return hash_hmac('sha256',json_encode([$row,$this->policy->context(),$this->webhook->realm()],JSON_THROW_ON_ERROR),(string)config('app.key'));
    }
    public function listing(): array
    {
        if(!$this->ready())return ['available'=>false,'contacts'=>null,'targets'=>[]];
        $contacts=$this->unboundQuery()->select('p.*')->orderByDesc('p.id')->paginate(20,['*'],'pending_page')->withQueryString();
        $contacts->setCollection($contacts->getCollection()->map(function($row){
            $id=$this->identity($row);$name=null;
            try{if($row->line_display_name_encrypted!==null)$name=Crypt::decryptString($row->line_display_name_encrypted);}catch(\Throwable $e){/* ID remains usable; never expose a decryption exception. */}
            return ['id'=>(int)$row->id,'user_id'=>$id,'name'=>$name,'version'=>$id!==null?$this->version($row):null];
        }));
        $targets=PpbAnalyst::query()->where('status','active')->whereIn('id',config('ppb_line.test_analyst_ids',[]))
            ->whereNotIn('id',DB::table('ppb_line_bindings')->where('provider_id',config('ppb_line.provider_id'))->where('channel_id',config('ppb_line.channel_id'))->select('analyst_id'))
            ->orderBy('id')->get(['id','name','display_name']);
        return ['available'=>true,'contacts'=>$contacts,'targets'=>$targets];
    }
    public function bind(int $contactId,int $analystId,string $version,?string $formalName,int $actor): void
    {
        abort_unless($this->ready(),409,'LINE_PENDING_TEST_REALM_REQUIRED');
        try{
            DB::transaction(function()use($contactId,$analystId,$version,$formalName,$actor){
                // Serialize two contacts competing for one analyst, then competing claims of one contact.
                $analyst=PpbAnalyst::whereKey($analystId)->lockForUpdate()->first();
                abort_unless($analyst && $analyst->status==='active' && $this->policy->allowed($analystId),422,'LINE_PENDING_TARGET_DENIED');
                $row=DB::table('ppb_line_pending_contacts')->where('id',$contactId)->where('realm_hash',$this->webhook->realm())->lockForUpdate()->first();
                abort_unless($row && $row->status==='pending',409,'LINE_PENDING_STALE');
                abort_unless(hash_equals($this->version($row),$version),409,'LINE_PENDING_STALE');
                $user=$this->identity($row);abort_unless($user!==null,409,'LINE_PENDING_IDENTITY_UNREADABLE');
                $existing=DB::table('ppb_line_bindings')->where('provider_id',config('ppb_line.provider_id'))->where('channel_id',config('ppb_line.channel_id'))
                    ->where(fn($q)=>$q->where('user_hash',$row->user_hash)->orWhere('analyst_id',$analystId))->lockForUpdate()->exists();
                abort_if($existing,409,'LINE_PENDING_BIND_CONFLICT');
                $temporary=config('ppb_line.temporary_names',[]);$changes=[];
                foreach(['name','display_name'] as $field)if(in_array($analyst->$field,$temporary,true)){
                    abort_unless(is_string($formalName) && trim($formalName)!=='' && !in_array(trim($formalName),$temporary,true),422,'LINE_PENDING_FORMAL_NAME_REQUIRED');
                    $changes[$field]=trim($formalName);
                }
                if($changes)$analyst->update($changes); // Never mass-assign LINE fields or other master data.
                $this->bindings->bindTest($analystId,$user);
                DB::table('ppb_line_pending_contacts')->where('id',$row->id)->update(['status'=>'resolved','updated_at'=>now()]);
                DB::table('ppb_auth_audits')->insert(['account_id'=>$actor,'event'=>'line#'.$row->id.':'.$analystId,'ip'=>null,'user_agent'=>null,'created_at'=>now()]);
            },3);
        }catch(\Illuminate\Database\QueryException $e){
            // No chained QueryException: its bindings can contain decrypted identity or names.
            if(in_array((int)($e->errorInfo[1]??0),[19,1062],true))abort(409,'LINE_PENDING_BIND_CONFLICT');
            throw new \RuntimeException('LINE_PENDING_WRITE_FAILED');
        }
    }
}
