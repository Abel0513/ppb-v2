<?php
namespace App\Http\Middleware;

use App\Services\Ppb\Line\LinePolicy;
use Closure;
use Illuminate\Http\Request;

class PpbLineEnabled
{
    public function handle(Request $request, Closure $next)
    {
        abort_unless(config('ppb_line.enabled'), 404);
        abort_unless(PpbRequireSecureHost::eligible($request), 403);
        abort_unless(app(LinePolicy::class)->ready(), 503, 'LINE 登入設定尚未完成。');
        // StartSession attaches its cookie after route middleware returns.
        config(['session.secure' => true, 'session.http_only' => true, 'session.same_site' => 'lax']);
        return $next($request)->header('Cache-Control', 'private, no-store')
            ->header('Referrer-Policy', 'no-referrer')->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
