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
        $errors = $response->exception instanceof ValidationException
            ? $response->exception->errors() : [];
        $message = match ($status) {
            401, 403, 404 => '請重新登入並確認稿件指派。',
            409 => $response->exception?->getMessage() === 'LINE_PUBLICATION_IN_PROGRESS'
                ? '稿件正在發布或已排程，暫時無法儲存。' : '稿件已變更，請重新整理後再試。',
            422 => $errors['kickoff'][0] ?? ($errors ? '請確認稿件欄位與版本，重新整理後再試。' : '此場賽事尚未開放上稿或已截稿。'),
            423 => '已曠職，上稿已鎖定。',
            default => '暫時無法儲存，請稍後再試。',
        };

        $response = response()->json(compact('message', 'errors'), $status)
            ->header('Cache-Control', 'private, no-store');

        return $response;
    }
}
