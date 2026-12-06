<?php
namespace App\Http\Middleware;

use App\Services\Ppb\Line\{LineSession, LineAuthException};
use Closure;
use Illuminate\Http\Request;

class PpbLineAnalyst
{
    public function handle(Request $request, Closure $next)
    {
        try { $analyst = app(LineSession::class)->analyst($request); }
        catch (LineAuthException $e) {
            $request->session()->forget('ppb_line_identity');
            return response('請重新登入分析師身分。', 403)->header('X-Ppb-Line-Reason', $e->getMessage());
        }
        $request->attributes->set('ppb_line_analyst', $analyst);
        return $next($request);
    }
}
