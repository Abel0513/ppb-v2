<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

final class PpbLongUploadResponse
{
    public function handle(Request $request, Closure $next)
    {
        $response = $next($request);
        if ($request->expectsJson() || $request->ajax() || ! $response->isClientError() && ! $response->isServerError()) {
            return $response;
        }

        $message = match ($response->getStatusCode()) {
            400 => '檔案格式不支援，請選擇 docx、odt、txt 或 pdf。',
            403, 404 => '請確認您的長文上傳權限與指派。',
            409 => '稿件狀態已變更，請確認最新內容後再試。',
            422 => '請確認上稿時間、上傳方式與稿件內容。',
            423 => '已曠職，上稿已鎖定。',
            default => '長文上傳未完成，請檢查檔案及稿件狀態後再試。',
        };
        $params = $request->routeIs('ppb.line.longtext.standalone') ? ['mode' => 'standalone'] : [];

        return redirect()->route('ppb.line.liff.longtext', $params)->withErrors(['file' => $message]);
    }
}
