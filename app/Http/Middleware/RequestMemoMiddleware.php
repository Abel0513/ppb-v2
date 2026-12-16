<?php
declare(strict_types=1);
namespace App\Http\Middleware;

use App\Support\Ppb\RequestMemo;
use Closure;
use Illuminate\Http\Request;

/** Enables the per-request read memo for the duration of one HTTP request only. */
final class RequestMemoMiddleware
{
    public function handle(Request $request, Closure $next): mixed
    {
        RequestMemo::begin();
        try {
            return $next($request);
        } finally {
            RequestMemo::end();
        }
    }
}
