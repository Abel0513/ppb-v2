<?php
namespace App\Http\Middleware;

use Closure;
use Illuminate\Support\Facades\Schema;

class PpbLineAdminEnabled
{
    public function handle($request, Closure $next)
    {
        abort_unless(config('ppb_line.enabled'), 404);
        abort_unless(Schema::hasTable('ppb_line_manuscript_states'), 503, 'LINE_MIGRATION_GATED');
        return $next($request);
    }
}
