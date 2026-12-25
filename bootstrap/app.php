<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(\App\Http\Middleware\PpbLaborPrivate::class);
        $middleware->prepend(\App\Http\Middleware\LegacyIndexPhpEntry::class);
        $middleware->prepend(\App\Http\Middleware\RequestMemoMiddleware::class);
        $rawFields=[];foreach(['1','2','3','4','5','b'] as $slot){$rawFields[]='recommend_pick'.$slot;$rawFields[]='short_analysis'.$slot;}
        $middleware->trimStrings(except: [...$rawFields,fn (Request $request) => $request->is('analyst/longtext', 'analyst/autosave', 'liff/longtext', 'liff/longtext/standalone', 'liff/upload', 'liff/upload/draft', 'liff/upload/autosave', 'admin/manuscripts/assignments/*/save')]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['document_token','sign_token','strokes','line_id','line_name','id_token','access_token','refresh_token','code','state','challenge','code_verifier','client_secret']);
        // attendanceRecordDelete ADM:604–643: old AJAX messages, retaining HTTP status/guards.
        $exceptions->render(function (\Throwable $error, Request $request) {
            if (!$request->is('admin/schedule/attendance/delete') || (!$request->expectsJson()&&!$request->ajax())) return null;
            $status=$error instanceof \Illuminate\Auth\AuthenticationException?401:($error instanceof \Illuminate\Validation\ValidationException?422:
                ($error instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface?$error->getStatusCode():500));
            $message=match($status){404=>'資料不存在',422=>'缺少參數',default=>'刪除失敗'};
            return response()->json(['status'=>0,'msg'=>$message],$status);
        });
        // toggleWin ADM:2114-2116: a non-POST request to the result routes answers {status:0,msg:'非法請求'}.
        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException $error, Request $request) {
            if (!$request->is('admin/games/*/assignments/*/result', 'admin/games/*/legacy-picks/*/result')) return null;
            return \App\Http\Controllers\Ppb\PickResultController::failure('非法請求', 405);
        });
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
