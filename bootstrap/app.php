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
        $rawFields=[];foreach(['1','2','3','4','5','b'] as $slot){$rawFields[]='recommend_pick'.$slot;$rawFields[]='short_analysis'.$slot;}
        $middleware->trimStrings(except: [...$rawFields,fn (Request $request) => $request->is('liff/longtext', 'liff/longtext/standalone', 'liff/upload', 'liff/upload/draft', 'liff/upload/autosave', 'admin/manuscripts/assignments/*/save')]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['line_id','line_name','id_token','access_token','refresh_token','code','state','challenge','code_verifier','client_secret']);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
