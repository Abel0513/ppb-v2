<?php
namespace App\Services\Ppb\Line;

use App\Models\PpbAnalyst;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\{Crypt,DB,Schema};

/** Owner administration while login/webhook/effect flags stay off; writes use mode-specific gates. */
class LinePendingContacts
{
    public function __construct(private LinePolicy $policy,private LineBindings $bindings,private LineWebhook $webhook){}
    public function ready(): bool
    {
        $channel=(string)config('ppb_line.messaging_channel_id');$production=(string)config('ppb_line.production_messaging_channel_id');
        return in_array(config('ppb_line.mode'),['test','production'],true) && $this->policy->readyForBindingAdmin()
            && preg_match('/^[0-9]+$/D',$channel) && preg_match('/^[0-9]+$/D',$production) && (config('ppb_line.mode')==='test'?$channel!==$production:$channel===$production)
            && preg_match('/^U[0-9a-f]{32}$/D',(string)config('ppb_line.webhook_destination'))
            && Schema::hasTable('ppb_line_pending_contacts') && Schema::hasTable('ppb_line_bindings');
    }
    private function unboundQuery()
    {
        $q=DB::table('ppb_line_pending_contacts as p')->where('p.realm_hash',$this->webhook->realm())->where('p.status','pending');
        if(config('ppb_line.mode')==='test')$q->whereNotExists(function($b){
            $b->selectRaw('1')->from('ppb_line_bindings as b')->where('b.provider_id',config('ppb_line.provider_id'))->where('b.channel_id',config('ppb_line.channel_id'))->whereColumn('b.user_hash','p.user_hash');
            if(Schema::hasColumn('ppb_line_bindings','revocation_key'))$b->where('b.revocation_key',0);
        });
        return $q;
    }
    public function identity(object $row): ?string
    {
        try{$id=Crypt::decryptString($row->line_user_id_encrypted);}catch(\Throwable $e){return null;}
        return preg_match('/^U[0-9a-f]{32}$/D',$id) && hash_equals($row->user_hash,$this->policy->userHash($id))?$id:null;
    }
    public function version(object $row): string
    {
        return hash_hmac('sha256',json_encode([array_diff_key((array) $row, array_flip(['created_at','updated_at','last_seen_at'])),$this->policy->context(),$this->webhook->realm()],JSON_THROW_ON_ERROR),(string)config('app.key'));
    }
    public function listing(): array
    {
        if (!$this->ready()) return ['available'=>false, 'contacts'=>null, 'targets'=>[], 'choices'=>[]];

        // The dialog spans all pages. Check exact LINE IDs in one lookup rather than one query per contact.
        $bound = config('ppb_line.mode') === 'production'
            ? PpbAnalyst::whereNotNull('line_id')->pluck('line_id')->flip()
            : collect();
        $rows = $this->unboundQuery()->select('p.*')->orderByDesc('p.id')->cursor()->map(function ($row) use ($bound) {
            $id=$this->identity($row);$name=null;
            try{if($row->line_display_name_encrypted!==null)$name=Crypt::decryptString($row->line_display_name_encrypted);}catch(\Throwable $e){/* ID remains usable; never expose a decryption exception. */}
            return ['id'=>(int)$row->id,'masked_id'=>\App\Support\Ppb\MaskedLineId::mask($id??''),'name'=>\App\Support\Ppb\MaskedLineId::redact($name),'created_at'=>$row->created_at,'bound'=>$id!==null && $bound->has($id),'version'=>$id!==null?$this->version($row):null];
        })->collect();
        $page = LengthAwarePaginator::resolveCurrentPage('pending_page');
        $contacts = (new LengthAwarePaginator($rows->forPage($page, 20)->values(), $rows->count(), 20, $page, [
            'path' => LengthAwarePaginator::resolveCurrentPath(), 'pageName' => 'pending_page',
        ]))->withQueryString();
        $choices = $rows->filter(fn ($row) => $row['version'] && !$row['bound']);
        $targets=PpbAnalyst::query()->where('status','active');
        if(config('ppb_line.mode')==='test')$targets->whereNotIn('id',$this->bindings->testQuery()->select('analyst_id'));
        $targets->where(fn($q)=>$q->whereNull('line_id')->orWhere('line_id',''));
        $targets=$targets->orderBy('id')->get(['id','name','display_name'])->filter(fn($a)=>config('ppb_line.mode')==='test'||$this->policy->allowed((int)$a->id))->map(function($a){$a->name=\App\Support\Ppb\MaskedLineId::redact($a->name);$a->display_name=\App\Support\Ppb\MaskedLineId::redact($a->display_name);return $a;});
        return ['available'=>true,'contacts'=>$contacts,'targets'=>$targets,'choices'=>$choices];
    }
    public function bind(int $contactId,int $analystId,string $version,?string $formalName,int $actor):void
    {
        app(LineBindingAdmin::class)->bind($contactId,$analystId,$version,$formalName,$actor);
    }
    public function bindProduction(int $contactId,int $analystId,string $version,?string $formalName,int $actor):void
    {
        abort_unless(config('ppb_line.mode')==='production',409,'LINE_PENDING_REALM_REQUIRED');
        $this->bind($contactId,$analystId,$version,$formalName,$actor);
    }
}
