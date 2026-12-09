<?php
namespace App\Services\Ppb\Line;

use App\Models\PpbAnalyst;
use Illuminate\Support\Facades\DB;

class LineBindings
{
    public function __construct(private LinePolicy $policy) {}

    /** Binding existence is independent of activation / pilot admission. Never create contacts from a denied login. */
    public function lookup(string $userId): array
    {
        if (!$this->policy->ready() || !preg_match('/^U[0-9a-f]{32}$/D', $userId)) return ['state'=>'unavailable','analyst'=>null];
        if (config('ppb_line.mode') === 'production') {
            // Read the pinned formal binding only. No copy, normalize, update or delete.
            $matches = PpbAnalyst::query()->whereRaw('BINARY line_id = BINARY ?', [$userId])->limit(2)->get();
            if ($matches->isEmpty()) return ['state'=>'unbound','analyst'=>null];
            if ($matches->count() !== 1) return ['state'=>'ambiguous','analyst'=>null];
            return ['state'=>'bound','analyst'=>$matches->first()];
        }
        $matches = DB::table('ppb_line_bindings')->where('provider_id', config('ppb_line.provider_id'))
            ->where('channel_id', config('ppb_line.channel_id'))->where('user_hash', $this->policy->userHash($userId))->limit(2)->get();
        if ($matches->isEmpty()) return ['state'=>'unbound','analyst'=>null];
        if ($matches->count() !== 1) return ['state'=>'ambiguous','analyst'=>null];
        // A dangling binding is still a binding, not a new LINE identity.
        return ['state'=>'bound','analyst'=>PpbAnalyst::find($matches->first()->analyst_id)];
    }

    public function resolve(string $userId): ?PpbAnalyst
    {
        $binding = $this->lookup($userId); $analyst = $binding['analyst'];
        return $binding['state'] === 'bound' && $analyst && $analyst->status === 'active' && $this->policy->allowed((int) $analyst->id)
            ? $analyst : null;
    }

    public function bindTest(int $id, string $userId): void
    {
        if (!$this->policy->ready() || config('ppb_line.mode') !== 'test' || !$this->policy->allowed($id)
            || !preg_match('/^U[0-9a-f]{32}$/D', $userId)
            || !PpbAnalyst::whereKey($id)->where('status', 'active')->exists()) {
            throw new \RuntimeException('LINE_TEST_BINDING_DENIED');
        }
        // Insert-only: unique realm+user and realm+analyst indexes reject reassignment.
        // The only write in this service targets the NEW V2 table.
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
        return DB::table('ppb_line_bindings')->where('provider_id', config('ppb_line.provider_id'))
            ->where('channel_id', config('ppb_line.channel_id'))->where('analyst_id', $id)
            ->where('user_hash', $hash)->exists() ? $analyst : null;
    }
}
