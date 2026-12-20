<?php

namespace App\Http\Middleware;

use App\Services\Ppb\Evaluation\EvaluationSubjects;
use App\Services\Ppb\Evaluation\PublicAnalystIdentity;
use App\Services\Ppb\Line\LineAuthException;
use App\Services\Ppb\Line\LinePolicy;
use App\Services\Ppb\Line\LineSession;
use Closure;
use Illuminate\Http\Request;

final class PpbAnalystStats
{
    public function handle(Request $request, Closure $next)
    {
        $admin = $request->user('ppb');
        if (PpbRequireSecureHost::eligible($request)) {
            if ($admin?->hasPpbPermission('evaluations.view')) {
                return $next($request);
            }
            if (config('ppb_line.enabled') && app(LinePolicy::class)->ready()) {
                try {
                    $analyst = app(LineSession::class)->analyst($request);
                    $subject = app(EvaluationSubjects::class)->forNative((int) $analyst->id);
                    $publicId = app(PublicAnalystIdentity::class)->id($subject);
                    $params = $request->query();
                    $requested = $params['id'] ?? $params['analyst_id'] ?? null;
                    if ($publicId && $requested === (string) $publicId
                        && ($params['id'] ?? $requested) === ($params['analyst_id'] ?? $requested)) {
                        $request->attributes->set('stats_subject', $subject);

                        return $next($request);
                    }
                } catch (LineAuthException) {
                    $request->session()->forget('ppb_line_identity');
                }
            }
        }

        $message = '請重新登入，並確認您有權查看這份績效。';

        return $request->routeIs('ppb.public.analyst_months') || $request->expectsJson()
            ? response()->json(['message' => $message], 403)
            : response($message, 403);
    }
}
