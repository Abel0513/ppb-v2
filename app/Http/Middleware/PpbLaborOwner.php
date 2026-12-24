<?php
namespace App\Http\Middleware;
use App\Services\Ppb\Labor\LaborAccess;
use Closure;
use Illuminate\Http\Request;

final class PpbLaborOwner
{
    public function handle(Request $request, Closure $next)
    {
        abort_unless(app(LaborAccess::class)->allowed($request->user('ppb')), 403);
        return $next($request);
    }
}
