<?php
namespace App\Services\Ppb\Line;

use App\Models\PpbAnalyst;
use Illuminate\Support\Facades\DB;

class LineBindings
{
    public function __construct(private LinePolicy $policy) {}

    public function resolve(string $userId): ?PpbAnalyst
    {
        if (!$this->policy->ready() || !preg_match('/^U[0-9a-f]{32}$/D', $userId)) return null;
        if (config('ppb_line.mode') === 'production') {
            // Only the explicitly pinned production realm may read the original binding.
            // Never copy, normalize, update, or delete production line_id values.
            if (!$this->policy->ready()) return null;
            $matches = PpbAnalyst::query()->whereRaw('BINARY line_id = BINARY ?', [$userId])->limit(2)->get();
            if ($matches->count() !== 1) return null; // Ambiguous identity must fail closed.
            $analyst = $matches->first();
        } else {
            $id = DB::table('ppb_line_bindings')->where('provider_id', config('ppb_line.provider_id'))
                ->where('channel_id', config('ppb_line.channel_id'))
                ->where('user_hash', $this->policy->userHash($userId))->value('analyst_id');
            $analyst = $id ? PpbAnalyst::find($id) : null;
        }
        return $analyst && $analyst->status === 'active' && $this->policy->allowed((int) $analyst->id)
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
