<?php
use App\Http\Controllers\Ppb\LineLoginController;
use App\Http\Controllers\Ppb\LinePortalController;
use App\Http\Middleware\PpbLineAnalyst;
use App\Http\Middleware\PpbLineEnabled;
use Illuminate\Support\Facades\Route;

// Separate analyst session. Never calls auth:ppb login or grants backend permissions.
Route::middleware([PpbLineEnabled::class, 'throttle:20,1'])->group(function () {
    Route::get('/auth/line', [LineLoginController::class, 'start'])->name('ppb.line.start');
    Route::get('/auth/line/callback', [LineLoginController::class, 'callback'])->name('ppb.line.callback');
    foreach (['analyst', 'schedule', 'upload', 'longtext', 'stats'] as $page) {
        Route::get('/liff/'.$page, [LineLoginController::class, 'liff'])->defaults('page', $page)->name('ppb.line.liff.'.$page);
    }
    Route::post('/auth/line/liff', [LineLoginController::class, 'liffVerify'])->name('ppb.line.liff.verify');
    Route::get('/analyst', [LineLoginController::class, 'home'])->name('ppb.line.home');
    Route::post('/auth/line/logout', [LineLoginController::class, 'logout'])->name('ppb.line.logout');
    Route::middleware(PpbLineAnalyst::class)->group(function () {
        Route::post('/liff/upload', [LinePortalController::class, 'submit'])->defaults('kind', 'short')->name('ppb.line.upload');
        Route::post('/liff/longtext', [LinePortalController::class, 'submit'])->defaults('kind', 'long')->name('ppb.line.longtext');
        Route::get('/liff/longtext/content/{assignment}', [LinePortalController::class, 'content'])->whereNumber('assignment')->name('ppb.line.content');
    });
});
