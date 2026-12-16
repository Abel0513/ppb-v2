<?php
declare(strict_types=1);
namespace App\Http\Middleware;

use App\Support\Ppb\RequestMemo;
use Closure;
use Illuminate\Http\Request;

/**
 * Enables the per-request read memo for the duration of one read-only (GET/HEAD) HTTP request.
 * Write requests (POST etc., including LINE webhooks and LIFF uploads) never use the memo, so a
 * lookup made after a write in the same request always sees fresh data.
 */
final class RequestMemoMiddleware
{
    public function handle(Request $request, Closure $next): mixed
    {
        if (!$request->isMethodSafe()) {
            return $next($request);
        }
        RequestMemo::begin();
        try {
            return $next($request);
        } finally {
            RequestMemo::end();
        }
    }
}
