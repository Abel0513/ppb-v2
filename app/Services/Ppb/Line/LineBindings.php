<?php
namespace App\Services\Ppb\Line;

use App\Models\PpbAnalyst;
use Illuminate\Support\Facades\{DB,Schema};

class LineBindings
{
    public function __construct(private LinePolicy $policy) {}

    /** Binding existence is independent of activation / pilot admission. Never create contacts from a denied login. */
    public function lookup(string $userId): array
    {
        if (!$this->policy->ready() || !preg_match('/^U[0-9a-f]{32}$/D', $userId)) return ['state'=>'unavailable','analyst'=>null];
        if (config('ppb_line.mode') === 'production') {
            // Lookup is read-only. Owner-gated bindProduction is the controlled formal write path.
            $matches = $this->productionQuery($userId)->limit(2)->get();
            if ($matches->isEmpty()) return ['state'=>'unbound','analyst'=>null];
            if ($matches->count() !== 1) return ['state'=>'ambiguous','analyst'=>null];
            return ['state'=>'bound','analyst'=>$matches->first()];
        }
        $matches = $this->testQuery()->where('user_hash', $this->policy->userHash($userId))->limit(2)->get();
        if ($matches->isEmpty()) return ['state'=>'unbound','analyst'=>null];
        if ($matches->count() !== 1) return ['state'=>'ambiguous','analyst'=>null];
        // A dangling binding is still a binding, not a new LINE identity.
        return ['state'=>'bound','analyst'=>PpbAnalyst::find($matches->first()->analyst_id)];
    }

    public function testQuery()
    {
        return DB::table('ppb_line_bindings')->where('provider_id',config('ppb_line.provider_id'))->where('channel_id',config('ppb_line.channel_id'))
            ->when(Schema::hasColumn('ppb_line_bindings','revocation_key'),fn($q)=>$q->where('revocation_key',0));
    }
    public function productionQuery(string $user)
    {
        return PpbAnalyst::query()->when(DB::connection()->getDriverName()==='mysql',fn($q)=>$q->whereRaw('BINARY line_id = BINARY ?',[$user]),fn($q)=>$q->where('line_id',$user));
    }
    public function bindProduction(int $id,string $user,?string $name):void
    {
        if(config('ppb_line.mode')!=='production'||!$this->policy->ready()||!config('ppb_line.admin_production_bind_enabled')||!$this->policy->allowed($id)||!preg_match('/^U[0-9a-f]{32}$/D',$user))throw new \RuntimeException('LINE_PROD_BINDING_DENIED');
        abort_unless(Schema::hasIndex('ppb_analysts','ppb_analysts_line_id_uq'),409,'LINE_UNIQUE_INDEX_REQUIRED');
        $analyst=PpbAnalyst::whereKey($id)->lockForUpdate()->first();
        abort_unless($analyst&&$analyst->status==='active',422,'LINE_PENDING_TARGET_DENIED');
        abort_if($analyst->line_id!==null&&$analyst->line_id!=='',409,'LINE_PENDING_BIND_CONFLICT');
        abort_if($this->productionQuery($user)->lockForUpdate()->exists(),409,'LINE_PENDING_BIND_CONFLICT');
        $changes=['line_id'=>$user];if(($analyst->line_name===null||$analyst->line_name==='')&&$name!==null)$changes['line_name']=$name;
        DB::table('ppb_analysts')->where('id',$id)->update($changes);
    }
    public function resolve(string $userId): ?PpbAnalyst
    {
        $binding = $this->lookup($userId); $analyst = $binding['analyst'];
        return $binding['state'] === 'bound' && $analyst && $analyst->status === 'active' && $this->policy->allowed((int) $analyst->id)
            ? $analyst : null;
    }

    public function bindTest(int $id, string $userId): void
    {
        if (!$this->policy->allowed($id)) throw new \RuntimeException('LINE_TEST_BINDING_DENIED');
        $this->bindTestForOwner($id, $userId);
    }

    public function bindTestForOwner(int $id, string $userId): void
    {
        if (!$this->policy->readyForBindingAdmin() || config('ppb_line.mode') !== 'test'
            || !preg_match('/^U[0-9a-f]{32}$/D', $userId)
            || !PpbAnalyst::whereKey($id)->where('status', 'active')->exists()) {
            throw new \RuntimeException('LINE_TEST_BINDING_DENIED');
        }
        // Insert-only: unique realm+user and realm+analyst indexes reject reassignment.
        // This test-only write targets the separate V2 binding table; formal IDs stay untouched.
        DB::table('ppb_line_bindings')->insert([
            'provider_id' => config('ppb_line.provider_id'), 'channel_id' => config('ppb_line.channel_id'),
            'user_hash' => $this->policy->userHash($userId), 'analyst_id' => $id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function sessionAnalyst(int $id, string $hash): ?PpbAnalyst
    {
        $analyst = PpbAnalyst::find($id);
        if (!$analyst || $analyst->status !== 'active' || !$this->policy->allowed($id)) return null;
        if (config('ppb_line.mode') === 'production') {
            return is_string($analyst->line_id) && hash_equals($hash, $this->policy->userHash($analyst->line_id))
                && $this->resolve($analyst->line_id)?->id === $analyst->id ? $analyst : null;
        }
        return $this->testQuery()->where('analyst_id', $id)
            ->where('user_hash', $hash)->exists() ? $analyst : null;
    }
}
