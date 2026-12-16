<?php
namespace App\Http\Middleware;

use App\Http\Controllers\Ppb\LegacyEntryRedirectController;
use App\Services\Ppb\Evaluation\PublicAnalystIdentity;
use Closure;
use Illuminate\Http\Request;

/** Old ThinkPHP compat-mode entry /index.php?s=/Admin/Controller/action. Read-only redirect. */
class LegacyIndexPhpEntry
{
    public function handle(Request $request, Closure $next)
    {
        $path = explode('?', (string) $request->server('REQUEST_URI', '/'), 2)[0];
        if (strcasecmp($path, '/index.php') === 0 && in_array($request->method(), ['GET', 'POST', 'HEAD'], true) && $request->query->has('s')) {
            return app(LegacyEntryRedirectController::class)->entry($request, app(PublicAnalystIdentity::class));
        }
        return $next($request);
    }
}
