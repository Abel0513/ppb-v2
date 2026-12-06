<?php
namespace App\Services\Ppb\Line;

use App\Models\PpbAnalyst;
use Illuminate\Http\Request;

class LineSession
{
    public function __construct(private LinePolicy $policy, private LineBindings $bindings) {}

    public function analyst(Request $request): PpbAnalyst
    {
        $identity = $request->session()->get('ppb_line_identity');
        if (!is_array($identity)) throw new LineAuthException('LINE_SESSION_MISSING');
        if (($identity['context'] ?? null) !== $this->policy->context()) throw new LineAuthException('LINE_SESSION_CONTEXT');
        if (!is_int($identity['expires'] ?? null) || $identity['expires'] <= time()) throw new LineAuthException('LINE_SESSION_EXPIRED');
        if (!is_int($identity['analyst_id'] ?? null) || !is_string($identity['user_hash'] ?? null)) throw new LineAuthException('LINE_SESSION_INVALID');
        $analyst = $this->bindings->sessionAnalyst($identity['analyst_id'], $identity['user_hash']);
        if (!$analyst) throw new LineAuthException('LINE_SESSION_REVOKED');
        return $analyst;
    }
}
