<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

final class PpbAutosaveResponse
{
    public function handle(Request $request, Closure $next)
    {
        $request->headers->set('Accept', 'application/json');
        $response = $next($request);
        if ($response->isSuccessful()) {
            return $response;
        }

        $status = $response->getStatusCode();
        if ($status === 409 && $response instanceof \Illuminate\Http\JsonResponse
            && isset($response->getData(true)['retry_revision_token'])) {
            return $response->header('Cache-Control', 'private, no-store');
        }
        $errors = $response->exception instanceof ValidationException
            ? $response->exception->errors() : [];
        $message = match ($status) {
            401, 403, 404 => '請重新登入並確認稿件指派。',
            409 => '稿件已變更，請重新整理後再試。',
            422 => '請確認稿件欄位與版本，重新整理後再試。',
            default => '暫時無法儲存，請稍後再試。',
        };

        $response = response()->json(compact('message', 'errors'), $status)
            ->header('Cache-Control', 'private, no-store');

        return $response;
    }
}
