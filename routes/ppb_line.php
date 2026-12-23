<?php
use App\Http\Controllers\Ppb\LineLoginController;
use App\Http\Controllers\Ppb\LinePortalController;
use App\Http\Middleware\PpbLineAnalyst;
use App\Http\Middleware\PpbLineEnabled;
use Illuminate\Support\Facades\Route;

// Separate analyst session. Never calls auth:ppb login or grants backend permissions.
Route::middleware([PpbLineEnabled::class])->group(function () {
    Route::middleware('throttle:ppb-line-auth')->group(function () {
        Route::get('/auth/line', [LineLoginController::class, 'start'])->name('ppb.line.start');
        Route::get('/auth/line/callback', [LineLoginController::class, 'callback'])->name('ppb.line.callback');
        Route::post('/auth/line/liff', [LineLoginController::class, 'liffVerify'])->block(30, 15)->name('ppb.line.liff.verify');
        Route::post('/auth/line/logout', [LineLoginController::class, 'logout'])->name('ppb.line.logout');
    });
    Route::middleware('throttle:ppb-line-portal')->group(function () {
        foreach (['analyst', 'schedule', 'upload', 'longtext', 'stats'] as $page) {
            Route::get('/liff/'.$page, [LineLoginController::class, 'liff'])->defaults('page', $page)->block(30, 15)->name('ppb.line.liff.'.$page);
        }
        Route::get('/analyst', [LineLoginController::class, 'home'])->name('ppb.line.home');
        Route::middleware(PpbLineAnalyst::class)->group(function () {
            Route::get('/liff/session-token', [LinePortalController::class, 'sessionToken'])->name('ppb.line.session-token');
            Route::post('/liff/longtext/standalone',[LinePortalController::class,'standalone'])->middleware(\App\Http\Middleware\PpbLongUploadResponse::class)->name('ppb.line.longtext.standalone');
            Route::post('/liff/upload/draft',[LinePortalController::class,'draft'])->withoutMiddleware('throttle:ppb-line-portal')->middleware('throttle:ppb-line-draft')->name('ppb.line.upload.draft');
            Route::post('/liff/upload', [LinePortalController::class, 'submit'])->defaults('kind', 'short')->name('ppb.line.upload');
            Route::post('/liff/longtext', [LinePortalController::class, 'submit'])->defaults('kind', 'long')->middleware(\App\Http\Middleware\PpbLongUploadResponse::class)->name('ppb.line.longtext');
            Route::post('/analyst/longtext', [LinePortalController::class, 'submit'])->defaults('kind', 'long')->middleware(\App\Http\Middleware\PpbLongUploadResponse::class)->name('ppb.workbench.longtext');
            Route::get('/liff/longtext/content/{assignment}', [LinePortalController::class, 'content'])->whereNumber('assignment')->name('ppb.line.content');
        });
    });
});

Route::post('/liff/upload/autosave',[LinePortalController::class,'autosave'])->middleware([\App\Http\Middleware\PpbAutosaveResponse::class, PpbLineEnabled::class, PpbLineAnalyst::class])->middleware('throttle:ppb-line-draft')->name('ppb.line.upload.autosave');
Route::post('/analyst/autosave',[LinePortalController::class,'autosave'])->middleware([\App\Http\Middleware\PpbAutosaveResponse::class, PpbLineEnabled::class, PpbLineAnalyst::class])->middleware('throttle:ppb-line-draft')->name('ppb.workbench.autosave');
