<?php

use Illuminate\Support\Facades\Route;

// PPB_V2_ROUTE_GATE_20261104
Route::redirect('/', '/admin', 302);

// PPB_A1_ROUTES | 2026-11-03
require __DIR__.'/ppb_admin.php';
require __DIR__.'/ppb_line.php';

// Stateless V2 deployment acceptance: no auth, sessions, DB, WP or external calls.
Route::get('/v2/automation-check', \App\Http\Controllers\V2DeploymentCheckController::class)
    ->withoutMiddleware([
        \Illuminate\Session\Middleware\StartSession::class,
        \Illuminate\View\Middleware\ShareErrorsFromSession::class,
        \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
        \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class,
    ])
    ->name('v2.automation-check');

Route::get('/eveonline_AdminSchedule_analyststatsLiff.html',[\App\Http\Controllers\Ppb\PublicAnalystStatsController::class,'show'])->middleware(['throttle:60,1', \App\Http\Middleware\PpbAnalystStats::class])->name('ppb.public.analyst_stats_liff');
Route::get('/eveonline_AdminSchedule_getAnalystAvailableMonths.html',[\App\Http\Controllers\Ppb\PublicAnalystStatsController::class,'months'])->middleware(['throttle:60,1', \App\Http\Middleware\PpbAnalystStats::class])->name('ppb.public.analyst_months');

// Read-only public legacy-parity pages: no admin/LINE authentication or write routes.
Route::get('/analysts/list', [\App\Http\Controllers\Ppb\PublicAnalystController::class, 'directory'])
    ->middleware('throttle:60,1')->name('ppb.public.analysts');
Route::get('/analysts/performance/script', fn () => response()->file(resource_path('js/analyst-performance.js'),
    ['Content-Type' => 'application/javascript; charset=UTF-8']))->name('ppb.public.ranking.script');
Route::get('/analysts/performance',[\App\Http\Controllers\Ppb\PublicAnalystController::class,'ranking'])->middleware('throttle:60,1')->name('ppb.public.ranking');
Route::get('/analysts/rotation',[\App\Http\Controllers\Ppb\PublicAnalystController::class,'rotation'])->middleware('throttle:60,1')->name('ppb.public.rotation');

Route::get('/analysts/performance/months',[\App\Http\Controllers\Ppb\PublicAnalystController::class,'rankingMonths'])->middleware('throttle:60,1')->name('ppb.public.ranking.months');
Route::get('/analysts/performance/data',[\App\Http\Controllers\Ppb\PublicAnalystController::class,'rankingRows'])->middleware('throttle:60,1')->name('ppb.public.ranking.rows');

// Old ppbaos.com entry URLs -> V2 equivalents (owner: old URLs still in use must work on V2). LIFF entries excluded.
foreach (['/csdatw', '/csdatw.html'] as $legacyLogin) Route::get($legacyLogin, [\App\Http\Controllers\Ppb\LegacyEntryRedirectController::class, 'login']);
Route::match(['get', 'post'], '/index.php', [\App\Http\Controllers\Ppb\LegacyEntryRedirectController::class, 'entry']);
Route::match(['get', 'post'], '/eveonline', [\App\Http\Controllers\Ppb\LegacyEntryRedirectController::class, 'entry']);
Route::match(['get', 'post'], '/eveonline_{legacyEntry}', [\App\Http\Controllers\Ppb\LegacyEntryRedirectController::class, 'entry'])->where('legacyEntry', '[A-Za-z]+_[A-Za-z0-9_\-]+(?:\.html)?');
Route::get('/Admin/{legacyController}/{legacyAction}', [\App\Http\Controllers\Ppb\LegacyEntryRedirectController::class, 'adminPath'])->where(['legacyController' => '[A-Za-z]+', 'legacyAction' => '[A-Za-z0-9]+(?:\.html)?']);
