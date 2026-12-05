<?php
use App\Http\Controllers\Ppb\LineLoginController;
use App\Http\Middleware\PpbLineEnabled;
use Illuminate\Support\Facades\Route;

// Separate analyst session. Never calls auth:ppb login or grants backend permissions.
Route::middleware([PpbLineEnabled::class, 'throttle:20,1'])->group(function () {
    Route::get('/auth/line', [LineLoginController::class, 'start'])->name('ppb.line.start');
    Route::get('/auth/line/callback', [LineLoginController::class, 'callback'])->name('ppb.line.callback');
    Route::get('/liff/analyst', [LineLoginController::class, 'liff'])->name('ppb.line.liff');
    Route::post('/auth/line/liff', [LineLoginController::class, 'liffVerify'])->name('ppb.line.liff.verify');
    Route::get('/analyst', [LineLoginController::class, 'home'])->name('ppb.line.home');
    Route::post('/auth/line/logout', [LineLoginController::class, 'logout'])->name('ppb.line.logout');
});
