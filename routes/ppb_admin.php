<?php

use App\Http\Controllers\Ppb\AttendanceDeleteController;
use App\Http\Controllers\Ppb\AdminController;
use App\Http\Controllers\Ppb\StaffPayrollController;
use App\Http\Controllers\Ppb\StaffDocumentController;
use App\Http\Controllers\Ppb\AccountController;
use App\Http\Controllers\Ppb\RoleController;
use App\Http\Controllers\Ppb\AnalystController;
use App\Http\Controllers\Ppb\GameController;
use App\Http\Controllers\Ppb\LegacyAdminController;
use App\Http\Controllers\Ppb\AssignmentController;
use App\Http\Controllers\Ppb\ManuscriptController;
use App\Http\Middleware\PpbCan;
use App\Http\Middleware\PpbEnsureActive;
use App\Http\Middleware\PpbRequireSecureHost;
use Illuminate\Support\Facades\Route;

// PPB_V2_ROUTE_GATE_20261104
// Public previews are retired; preserve named routes.
Route::redirect('/admin/preview', '/admin', 302)->name('ppb.preview');
Route::redirect('/admin/preview/accounts', '/admin/accounts', 302)->name('ppb.preview.accounts');
Route::redirect('/admin/preview/operations', '/admin/games', 302)->name('ppb.preview.operations');
// Public, read-only 賽事排班總覽 (owner request 2026-11-26), same content as the old
// public eveonline_AdminSchedule_scheduleOverview page. No session, cookies or forms with CSRF.
Route::get('/schedule-overview', [GameController::class, 'index'])
    ->middleware(['throttle:60,1', 'cache.headers:public;max_age=60;etag'])
    ->withoutMiddleware([
        \Illuminate\Session\Middleware\StartSession::class,
        \Illuminate\View\Middleware\ShareErrorsFromSession::class,
        \Illuminate\Cookie\Middleware\EncryptCookies::class,
        \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
        \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
        \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class,
    ])
    ->name('ppb.public.overview');
// Public, read-only 分析文排班 (owner request 2026-11-27), old analysisScheduleOverview equivalent.
Route::get('/analysis-schedule', [LegacyAdminController::class, 'articles'])
    ->middleware(['throttle:60,1', 'cache.headers:public;max_age=60;etag'])
    ->withoutMiddleware([
        \Illuminate\Session\Middleware\StartSession::class,
        \Illuminate\View\Middleware\ShareErrorsFromSession::class,
        \Illuminate\Cookie\Middleware\EncryptCookies::class,
        \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
        \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
        \Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class,
    ])
    ->name('ppb.public.articles');
Route::get('/admin/login', [AdminController::class, 'loginForm'])->name('login');
Route::post('/admin/login', [AdminController::class, 'login'])
    ->middleware([PpbRequireSecureHost::class, 'throttle:6,1'])
    ->name('ppb.login');

// Public bearer-link exchange: no backend login, same-origin CSRF and private response headers.
Route::prefix('labor-salary')->middleware([PpbRequireSecureHost::class])->group(function () {
    Route::get('/', [\App\Http\Controllers\Ppb\SalaryDocumentController::class, 'show'])->name('ppb.labor-salary.show');
    Route::post('/open', [\App\Http\Controllers\Ppb\SalaryDocumentController::class, 'open'])->middleware('throttle:30,1')->name('ppb.labor-salary.open');
    Route::get('/document', [\App\Http\Controllers\Ppb\SalaryDocumentController::class, 'document'])->name('ppb.labor-salary.document');
});

// Separate read-only bearer exchange: it never establishes a signing grant.
Route::prefix('labor-report')->middleware([PpbRequireSecureHost::class])->group(function () {
    Route::get('/', [\App\Http\Controllers\Ppb\LaborReportViewController::class, 'show'])->name('ppb.labor-report.show');
    Route::post('/open', [\App\Http\Controllers\Ppb\LaborReportViewController::class, 'open'])->middleware('throttle:30,1')->name('ppb.labor-report.open');
    Route::get('/document', [\App\Http\Controllers\Ppb\LaborReportViewController::class, 'document'])->name('ppb.labor-report.document');
});

Route::prefix('labor-report/staff')->middleware([PpbRequireSecureHost::class,'throttle:30,1,staff-doc'])->group(function () {
    Route::view('/', 'ppb.labor.staff-link')->name('ppb.staff-doc.link');
    Route::post('/open', [StaffDocumentController::class,'open'])->name('ppb.staff-doc.open');
    Route::get('/{link}/{kind}', [StaffDocumentController::class,'show'])->where('link','m?[0-9]+')
        ->whereIn('kind',['reward','labor','sign'])->name('ppb.staff-doc.show');
    Route::match(['get','post'], '/{link}/profile/{side?}', [StaffDocumentController::class,'profile'])
        ->where('link','[ms]?[0-9]+')->whereIn('side',['front','back'])->name('ppb.staff-doc.profile');
    Route::post('/{link}/sign', [StaffDocumentController::class,'sign'])->where('link','m?[0-9]+')->middleware('throttle:10,1,staff-sign')->name('ppb.staff-doc.sign');
});

Route::prefix('labor-sign')->middleware([PpbRequireSecureHost::class])->group(function () {
    Route::get('/', [\App\Http\Controllers\Ppb\LaborSignController::class, 'show'])->name('ppb.labor-sign.show');
    // Direct navigation to the legacy exchange URL must never grant access.
    Route::get('/open', [\App\Http\Controllers\Ppb\LaborSignController::class, 'show']);
    Route::post('/open', [\App\Http\Controllers\Ppb\LaborSignController::class, 'open'])->middleware('throttle:30,1')->name('ppb.labor-sign.open');
    Route::get('/document', [\App\Http\Controllers\Ppb\LaborSignController::class, 'document'])->name('ppb.labor-sign.document');
    Route::post('/submit', [\App\Http\Controllers\Ppb\LaborSignController::class, 'submit'])->middleware('throttle:10,1')->name('ppb.labor-sign.submit');
});

Route::prefix('admin')->middleware([
    PpbRequireSecureHost::class,
    'auth:ppb',
    PpbEnsureActive::class,
])->group(function () {
    Route::get('/', [AdminController::class, 'dashboard'])->name('ppb.dashboard');
    Route::prefix('labor-reports')->middleware([\App\Http\Middleware\PpbLaborOwner::class])->group(function () {
        Route::post('/staff/{staff}/issue', [StaffDocumentController::class,'issue'])
            ->whereNumber('staff')->middleware('throttle:10,1,staff-issue')->name('ppb.labor.staff.issue');
        Route::get('/staff/{staff}/{kind}/{action}', [StaffPayrollController::class,'savedDocument'])
            ->whereNumber('staff')->whereIn('kind',['labor','reward'])->whereIn('action',['preview','download'])
            ->middleware('throttle:30,1')->name('ppb.labor.staff.document');
        Route::post('/salary', [\App\Http\Controllers\Ppb\SalaryDocumentController::class, 'create'])->middleware('throttle:20,1,salary-create')->name('ppb.labor.salary.create');
        Route::post('/salary/create-all', [\App\Http\Controllers\Ppb\SalaryDocumentController::class, 'createAll'])->middleware('throttle:2,1,salary-create-all')->name('ppb.labor.salary.create-all');
        Route::post('/salary/send-all', [\App\Http\Controllers\Ppb\SalaryDocumentController::class, 'sendAll'])->middleware('throttle:2,1,salary-send-all')->name('ppb.labor.salary.send-all');
        Route::post('/salary/{document}/send', [\App\Http\Controllers\Ppb\SalaryDocumentController::class, 'send'])->whereNumber('document')->middleware('throttle:10,1,salary-send')->name('ppb.labor.salary.send');
        Route::get('/salary/{document}/preview', [\App\Http\Controllers\Ppb\SalaryDocumentController::class, 'preview'])->whereNumber('document')->name('ppb.labor.salary.preview');
        Route::get('/salary/{document}/download', [\App\Http\Controllers\Ppb\SalaryDocumentController::class, 'download'])->whereNumber('document')->name('ppb.labor.salary.download');
        Route::get('/bundle', [\App\Http\Controllers\Ppb\LaborController::class, 'bundle'])->name('ppb.labor.bundle');
        Route::get('/', [\App\Http\Controllers\Ppb\LaborController::class, 'index'])->name('ppb.labor.index');
        Route::post('/', [\App\Http\Controllers\Ppb\LaborController::class, 'create'])->middleware('throttle:20,1')->name('ppb.labor.create');
        Route::post('/{report}/send', [\App\Http\Controllers\Ppb\LaborController::class, 'send'])->whereNumber('report')->middleware('throttle:10,1')->name('ppb.labor.send');
        Route::get('/{report}/signatures', \App\Http\Controllers\Ppb\LaborSignatureHistoryController::class)->whereNumber('report')->name('ppb.labor.signatures');
        Route::get('/{report}/preview', [\App\Http\Controllers\Ppb\LaborController::class, 'preview'])->whereNumber('report')->name('ppb.labor.preview');
        Route::get('/{report}/download', [\App\Http\Controllers\Ppb\LaborController::class, 'download'])->whereNumber('report')->name('ppb.labor.download');
    });

    // A2 account and permission administration; all endpoints inherit HTTPS + auth middleware.
    Route::get('/accounts', [AccountController::class, 'index'])->middleware(PpbCan::class.':accounts.view')->name('ppb.accounts.index');
    Route::get('/accounts/create', [AccountController::class, 'create'])->middleware(PpbCan::class.':accounts.manage')->name('ppb.accounts.create');
    Route::post('/accounts', [AccountController::class, 'store'])->middleware([PpbCan::class.':accounts.manage', 'throttle:20,1'])->name('ppb.accounts.store');
    Route::get('/accounts/{account}/edit', [AccountController::class, 'edit'])->middleware(PpbCan::class.':accounts.manage')->name('ppb.accounts.edit');
    Route::put('/accounts/{account}', [AccountController::class, 'update'])->middleware([PpbCan::class.':accounts.manage', 'throttle:30,1'])->name('ppb.accounts.update');

    Route::get('/roles', [RoleController::class, 'index'])->middleware(PpbCan::class.':roles.manage')->name('ppb.roles.index');
    Route::get('/roles/{role}/edit', [RoleController::class, 'edit'])->middleware(PpbCan::class.':roles.manage')->name('ppb.roles.edit');
    Route::put('/roles/{role}', [RoleController::class, 'update'])->middleware([PpbCan::class.':roles.manage', 'throttle:20,1'])->name('ppb.roles.update');


    // Owner-only LINE administration: no reveal or deletion route (D2/D3).
    Route::get('/line-analysts',[\App\Http\Controllers\Ppb\LineAnalystController::class,'index'])->middleware('cache.headers:private;no_store')->name('ppb.line-analysts.index');
    Route::post('/line-analysts/contacts/{contact}/bind',[\App\Http\Controllers\Ppb\LineAnalystController::class,'bind'])->whereNumber('contact')->middleware('throttle:20,1')->name('ppb.line-analysts.bind');
    Route::post('/line-analysts/{analyst}/unbind',[\App\Http\Controllers\Ppb\LineAnalystController::class,'unbind'])->whereNumber('analyst')->middleware('throttle:20,1')->name('ppb.line-analysts.unbind');
    Route::post('/line-analysts/{analyst}/swap',[\App\Http\Controllers\Ppb\LineAnalystController::class,'swap'])->whereNumber('analyst')->middleware('throttle:20,1')->name('ppb.line-analysts.swap');

    Route::post('/line-staff/{staff}/{action}', [\App\Http\Controllers\Ppb\LineAnalystController::class,'staff'])
        ->whereNumber('staff')->whereIn('action',['bind','swap','unbind'])->middleware('throttle:20,1,staff-bind')->name('ppb.staff.line');

    // A3 | 2026-11-03 | Operational modules: all actual data stays behind HTTPS + auth.
    Route::post('/analysts/staff/{staff?}', [StaffPayrollController::class, 'person'])->whereNumber('staff')
        ->middleware([PpbCan::class.':schedules.view',PpbCan::class.':schedules.manage'])->name('ppb.staff.save');
    Route::delete('/analysts/staff/{staff}', [StaffPayrollController::class, 'destroy'])->whereNumber('staff')
        ->middleware([PpbCan::class.':schedules.view',PpbCan::class.':schedules.manage'])->name('ppb.staff.destroy');
    Route::get('/analysts', [AnalystController::class, 'index'])->middleware([PpbCan::class.':schedules.view','cache.headers:private;no_store'])->name('ppb.analysts.index');
    Route::get('/analysts/create', [AnalystController::class, 'create'])->middleware(PpbCan::class.':schedules.manage')->name('ppb.analysts.create');
    Route::post('/analysts', [AnalystController::class, 'store'])->middleware([PpbCan::class.':schedules.manage','throttle:20,1'])->name('ppb.analysts.store');
    Route::prefix('analysts/{analyst}/labor-details')->where(['analyst'=>'[0-9]+'])->middleware([\App\Http\Middleware\PpbLaborOwner::class,'cache.headers:private;no_store'])->group(function () {
        Route::get('/', [\App\Http\Controllers\Ppb\AnalystLaborController::class,'show'])->name('ppb.analysts.labor.show');
        Route::post('/', [\App\Http\Controllers\Ppb\AnalystLaborController::class,'save'])->middleware('throttle:20,1')->name('ppb.analysts.labor.save');
        Route::get('/images/{side}', [\App\Http\Controllers\Ppb\AnalystLaborController::class,'image'])->where('side','front|back')->name('ppb.analysts.labor.image');
        Route::post('/images/{side}', [\App\Http\Controllers\Ppb\AnalystLaborController::class,'upload'])->where('side','front|back')->middleware('throttle:20,1')->name('ppb.analysts.labor.upload');
    });
    Route::prefix('analysts/staff/{staff}/labor-details')->where(['staff'=>'[0-9]+'])->middleware([\App\Http\Middleware\PpbLaborOwner::class,'cache.headers:private;no_store'])->group(function () {
        Route::get('/', [\App\Http\Controllers\Ppb\AnalystLaborController::class,'show'])->name('ppb.staff.labor.show');
        Route::post('/', [\App\Http\Controllers\Ppb\AnalystLaborController::class,'save'])->middleware('throttle:20,1')->name('ppb.staff.labor.save');
        Route::get('/images/{side}', [\App\Http\Controllers\Ppb\AnalystLaborController::class,'image'])->where('side','front|back')->name('ppb.staff.labor.image');
        Route::post('/images/{side}', [\App\Http\Controllers\Ppb\AnalystLaborController::class,'upload'])->where('side','front|back')->middleware('throttle:20,1')->name('ppb.staff.labor.upload');
    });
    Route::get('/analysts/{analyst}/edit', [AnalystController::class, 'edit'])->middleware(PpbCan::class.':schedules.manage')->name('ppb.analysts.edit');
    Route::patch('/analysts/{analyst}/schedule-visibility', [AnalystController::class, 'scheduleVisibility'])
        ->middleware(PpbCan::class.':schedules.manage')->name('ppb.analysts.schedule-visibility');
    Route::put('/analysts/{analyst}', [AnalystController::class, 'update'])->middleware([PpbCan::class.':schedules.manage','throttle:20,1'])->name('ppb.analysts.update');

    Route::prefix('fixture-aliases')->middleware(PpbCan::class.':schedules.manage')->controller(\App\Http\Controllers\Ppb\FixtureAliasController::class)->group(function () {
        Route::get('/', 'index')->name('ppb.aliases.index');
        Route::post('/', 'save')->name('ppb.aliases.save');
        Route::delete('/{id}', 'delete')->whereNumber('id')->name('ppb.aliases.delete');
    });
    Route::get('/games', [GameController::class, 'index'])->middleware(PpbCan::class.':schedules.view')->name('ppb.games.index');
    Route::middleware(PpbCan::class.':schedules.view')->group(function () {
        Route::get('/games/readonly', [GameController::class, 'index'])->name('ppb.games.readonly');
        Route::get('/schedule/overview', [GameController::class, 'index'])->name('ppb.schedule.overview');
        Route::get('/schedule/articles', [LegacyAdminController::class, 'articles'])->name('ppb.schedule.articles');
        Route::get('/schedule/videos', [\App\Http\Controllers\Ppb\VideoScheduleController::class, 'page'])->defaults('standalone',false)->name('ppb.schedule.videos');
        Route::get('/schedule/videos/page', [\App\Http\Controllers\Ppb\VideoScheduleController::class, 'page'])->defaults('standalone',true)->name('ppb.schedule.videos.page');
        Route::get('/schedule/videos/page/get', [\App\Http\Controllers\Ppb\VideoScheduleController::class, 'get'])->name('ppb.schedule.videos.get');
        foreach(['add'=>false,'edit'=>true] as $action=>$edit)Route::any('/schedule/videos/page/'.$action,[\App\Http\Controllers\Ppb\VideoScheduleController::class,'save'])->defaults('edit',$edit)->middleware(PpbCan::class.':evaluations.manage')->name('ppb.schedule.videos.'.$action);
        Route::any('/schedule/videos/page/delete',[\App\Http\Controllers\Ppb\VideoScheduleController::class,'delete'])->middleware(PpbCan::class.':evaluations.manage')->name('ppb.schedule.videos.delete');
        Route::get('/schedule/attendance', [LegacyAdminController::class, 'attendance'])->defaults('standalone',false)->name('ppb.schedule.attendance');
        Route::get('/schedule/attendance/page', [LegacyAdminController::class, 'attendance'])->defaults('standalone',true)->name('ppb.schedule.attendance.page');
        Route::get('/analyst-list', [LegacyAdminController::class, 'report'])->defaults('kind', 'analyst-list')->defaults('standalone',false)->name('ppb.analyst-list');
        Route::get('/analyst-list/page',[LegacyAdminController::class,'report'])->defaults('kind','analyst-list')->defaults('standalone',true)->name('ppb.analyst-list.page');
        Route::get('/performance/page',[\App\Http\Controllers\Ppb\PublicAnalystController::class,'ranking'])->name('ppb.performance.page');
        Route::get('/performance', [LegacyAdminController::class, 'report'])->defaults('kind', 'performance')->name('ppb.performance');
        Route::get('/performance/data', [LegacyAdminController::class, 'performanceRows'])->defaults('kind','schedule')->name('ppb.performance.rows');
        Route::get('/performance/summary/{type}/{id}', [LegacyAdminController::class, 'summary'])
            ->whereIn('type', ['legacy', 'v2'])->whereNumber('id')->defaults('kind', 'schedule')->name('ppb.performance.summary');
    });
    Route::post('/rating/rebuild-monthly', \App\Http\Controllers\Ppb\MonthlyRatingController::class)->middleware([PpbCan::class.':evaluations.view',PpbCan::class.':evaluations.manage','throttle:10,1'])->name('ppb.rating.rebuild');
    Route::post('/schedule/attendance/delete', AttendanceDeleteController::class)
        ->middleware([PpbCan::class.':evaluations.view', PpbCan::class.':evaluations.manage', 'throttle:30,1'])
        ->name('ppb.schedule.attendance.delete');

    Route::prefix('rating')->middleware(PpbCan::class.':evaluations.view')->group(function () {
        foreach (['index' => 'rating-salary', 'salary' => 'salary', 'change' => 'rating'] as $path => $kind) {
            Route::get('/'.$path, [LegacyAdminController::class, 'report'])->defaults('kind', $kind)->defaults('standalone',false)->defaults('rating_path',$path)->name('ppb.rating.'.$path);
            Route::get('/'.$path.'/page', [LegacyAdminController::class, 'report'])->defaults('kind',$kind)->defaults('standalone',true)->defaults('rating_path',$path)->name('ppb.rating.'.$path.'.page');
        }
        Route::prefix('payroll')->middleware(PpbCan::class.':evaluations.manage')->group(function () {
            Route::post('/staff', [StaffPayrollController::class,'person'])->name('ppb.payroll.create');
            Route::post('/columns', [StaffPayrollController::class,'column'])->name('ppb.payroll.column');
            Route::post('/staff/{staff}', [StaffPayrollController::class,'save'])->whereNumber('staff')->name('ppb.payroll.save');
        });
        Route::get('/payroll/staff/{staff}/{kind}', [StaffPayrollController::class,'document'])
            ->whereNumber('staff')->whereIn('kind',['labor','reward'])->middleware([\App\Http\Middleware\PpbLaborOwner::class,'throttle:30,1'])
            ->name('ppb.payroll.document');
        Route::prefix('other-fees/{type}/{id}')->whereIn('type',['legacy','v2'])->whereNumber('id')->group(function(){
            Route::get('/',[\App\Http\Controllers\Ppb\SalaryOtherFeeController::class,'index'])->name('ppb.rating.other.index');
            Route::post('/',[\App\Http\Controllers\Ppb\SalaryOtherFeeController::class,'store'])->middleware(PpbCan::class.':evaluations.manage')->name('ppb.rating.other.store');
            Route::patch('/{fee}',[\App\Http\Controllers\Ppb\SalaryOtherFeeController::class,'update'])->whereNumber('fee')->middleware(PpbCan::class.':evaluations.manage')->name('ppb.rating.other.update');
            Route::delete('/{fee}',[\App\Http\Controllers\Ppb\SalaryOtherFeeController::class,'destroy'])->whereNumber('fee')->middleware(PpbCan::class.':evaluations.manage')->name('ppb.rating.other.destroy');
        });
        foreach(['short','long','video','absence'] as $detail){
            Route::get('/details/'.$detail, \App\Http\Controllers\Ppb\RatingDetailController::class)->defaults('kind','rating')->defaults('detail_kind',$detail)->middleware('throttle:30,1')->name('ppb.rating.detail.'.$detail);
        }
        Route::get('/summary/{type}/{id}', [LegacyAdminController::class, 'summary'])
            ->whereIn('type', ['legacy', 'v2'])->whereNumber('id')->defaults('kind', 'rating')->name('ppb.rating.summary');
    });
    Route::get('/games/unsettled-count', [GameController::class, 'unsettledCount'])
        ->middleware(PpbCan::class.':schedules.view')->name('ppb.games.unsettled-count');
    Route::get('/games/anchors', [GameController::class, 'anchors'])->middleware(PpbCan::class.':schedules.view')->name('ppb.games.anchors');
    Route::get('/games/{game}/assignments/{assignment}/rating', [\App\Http\Controllers\Ppb\EvaluationController::class, 'scheduleRating'])
        ->middleware(PpbCan::class.':schedules.view')->name('ppb.games.assignment-rating');
    // ADM:2113-2140 toggleWin; shift.tpl renders the click only for admins ($isAdmin, ADM:343).
    Route::post('/games/{game}/assignments/{assignment}/result', [\App\Http\Controllers\Ppb\PickResultController::class, 'assignment'])
        ->whereNumber('game')->whereNumber('assignment')
        ->middleware([PpbCan::class.':schedules.manage', 'throttle:120,1'])->name('ppb.games.pick-result');
    Route::post('/games/{game}/legacy-picks/{sourcePick}/result', [\App\Http\Controllers\Ppb\PickResultController::class, 'legacy'])
        ->whereNumber('game')->whereNumber('sourcePick')
        ->middleware([PpbCan::class.':schedules.manage', 'throttle:120,1'])->name('ppb.games.legacy-pick-result');
    Route::get('/schedule/videos/receipt/{type}/{id}', [\App\Http\Controllers\Ppb\EvaluationController::class, 'videoReceipt'])
        ->whereIn('type', ['legacy', 'v2'])->whereNumber('id')
        ->middleware([PpbCan::class.':schedules.view', PpbCan::class.':evaluations.view', PpbCan::class.':evaluations.manage'])
        ->name('ppb.schedule.videos.receipt');
    Route::get('/games/jbot-suggestion', [\App\Http\Controllers\Ppb\ScheduleSyncController::class,'suggestion'])->middleware([PpbCan::class.':schedules.manage','throttle:30,1'])->name('ppb.games.jbot-suggestion');
    Route::get('/games/form-options', [GameController::class, 'formOptions'])->middleware(PpbCan::class.':schedules.manage')->name('ppb.games.form-options');
    Route::get('/games/create', [GameController::class, 'create'])->middleware(PpbCan::class.':schedules.manage')->name('ppb.games.create');
    Route::post('/games', [GameController::class, 'store'])->middleware([PpbCan::class.':schedules.manage','throttle:20,1'])->name('ppb.games.store');
    Route::get('/games/{game}', [GameController::class, 'show'])->middleware(PpbCan::class.':schedules.view')->name('ppb.games.show');
    Route::get('/games/{game}/edit', [GameController::class, 'edit'])->middleware(PpbCan::class.':schedules.manage')->name('ppb.games.edit');
    Route::put('/games/{game}', [GameController::class, 'update'])->middleware([PpbCan::class.':schedules.manage','throttle:20,1'])->name('ppb.games.update');
    // B1: Slot assignments are managed only through the validated game form.
    Route::delete('/games/{game}', [GameController::class, 'destroy'])->middleware([PpbCan::class.':schedules.manage','throttle:12,1'])->name('ppb.games.destroy');
    Route::post('/assignments/{assignment}/substitute', [AssignmentController::class, 'substitute'])->middleware([PpbCan::class.':schedules.manage','throttle:20,1'])->name('ppb.assignments.substitute');
    Route::post('/assignments/{assignment}/status', [AssignmentController::class, 'status'])->middleware([PpbCan::class.':schedules.manage','throttle:20,1'])->name('ppb.assignments.status');

    Route::middleware([PpbCan::class.':schedules.manage', \App\Http\Middleware\PpbLineAdminEnabled::class, 'throttle:20,1'])->group(function () {
        Route::post('/assignments/{assignment}/line-offer', [\App\Http\Controllers\Ppb\LineOperationsController::class, 'offer'])->name('ppb.assignments.line-offer');
        Route::post('/assignments/{assignment}/line-reconcile', [\App\Http\Controllers\Ppb\LineOperationsController::class, 'reconcile'])->name('ppb.assignments.line-reconcile');
    });

    // PPB W2 | 2026-11-06 | Authenticated editorial workflow.
    // Backend management only; account_id never delegates analyst LINE/LIFF authority.
    Route::get('/manuscripts', [ManuscriptController::class, 'index'])->middleware(PpbCan::class.':schedules.manage')->name('ppb.manuscripts.index');
    Route::get('/manuscripts/{type}/{id}', [ManuscriptController::class, 'show'])
        ->whereIn('type', ['assignment', 'standalone', 'submission'])->whereNumber('id')
        ->middleware(PpbCan::class.':schedules.manage')->name('ppb.manuscripts.show');
    Route::post('/manuscripts/assignments/{assignment}/save', [ManuscriptController::class, 'save'])
        ->middleware([PpbCan::class.':schedules.manage','throttle:30,1'])->name('ppb.manuscripts.save');
    Route::post('/manuscripts/submissions/{submission}/review', [ManuscriptController::class, 'review'])
        ->whereNumber('submission')->middleware([PpbCan::class.':schedules.manage','throttle:30,1'])->name('ppb.manuscripts.review');

    foreach(['months','rating'] as $action)Route::get('/evaluations/{type}/{id}/'.$action,[\App\Http\Controllers\Ppb\EvaluationLegacyController::class,$action])->whereIn('type',['legacy','v2'])->whereNumber('id')->middleware(PpbCan::class.':evaluations.view')->name('ppb.evaluations.'.$action);
    foreach(['saveRating','saveEvaluation'] as $action)Route::post('/evaluations/{type}/{id}/'.$action,[\App\Http\Controllers\Ppb\EvaluationLegacyController::class,$action])->whereIn('type',['legacy','v2'])->whereNumber('id')->middleware('throttle:30,1')->name('ppb.evaluations.'.$action);

    // Evaluations remain an administrative workflow, not analyst authentication.
    Route::get('/evaluations/{type}/{id}', [\App\Http\Controllers\Ppb\EvaluationController::class,'show'])->whereIn('type',['legacy','v2'])->whereNumber('id')->middleware(PpbCan::class.':evaluations.view')->name('ppb.evaluations.show');
    Route::post('/evaluations/{type}/{id}', [\App\Http\Controllers\Ppb\EvaluationController::class,'save'])->whereIn('type',['legacy','v2'])->whereNumber('id')->middleware([PpbCan::class.':evaluations.manage','throttle:30,1'])->name('ppb.evaluations.save');

    Route::post('/logout', [AdminController::class, 'logout'])
        ->middleware('throttle:10,1')
        ->name('ppb.logout');
});

// Compatibility applies only to this Laravel V2 host; old server routes are unchanged.
Route::middleware([PpbRequireSecureHost::class,'auth:ppb',PpbEnsureActive::class,PpbCan::class.':evaluations.view'])->group(function(){
    foreach(['/Admin/AnalystRating/index'=>'ppb.rating.index','/Admin/AnalystRating/salary'=>'ppb.rating.salary','/Admin/AnalystRating/rating'=>'ppb.rating.change'] as $legacyEntry=>$destination){
        foreach([$legacyEntry,$legacyEntry.'.html'] as $entry)Route::get($entry,fn(\Illuminate\Http\Request $request)=>redirect()->route($destination,['month'=>$request->query('month')]));
    }
});
