<?php

use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\AgendaController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\AttendanceMediaController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\UnitController;
use App\Http\Controllers\UserController;
use App\Http\Middleware\EnsureAccountIsActive;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes — SIPERAPAT LLDIKTI
|--------------------------------------------------------------------------
*/

// Root redirects to Dashboard
Route::get('/', function () {
    return redirect()->route('dashboard');
});

// Guest Authentication Routes
Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthenticatedSessionController::class, 'create'])->name('login');
    // Coarse IP-level limit in front of the per-identifier limit in LoginRequest.
    // The inner limiter keys on login-value + IP, so an attacker rotating NIPs could
    // otherwise get unlimited attempts per identifier from a single address.
    Route::post('/login', [AuthenticatedSessionController::class, 'store'])
        ->middleware('throttle:45,1')
        ->name('login.attempt');

    // Self-service Password Reset Routes (Brevo Transactional SMTP)
    Route::get('/forgot-password', [PasswordResetLinkController::class, 'create'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetLinkController::class, 'store'])
        ->middleware('throttle:30,1')
        ->name('password.email');
    Route::get('/reset-password/{token}', [NewPasswordController::class, 'create'])->name('password.reset');
    Route::post('/reset-password', [NewPasswordController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('password.update');
});

// Authenticated Routes
Route::middleware(['auth', EnsureAccountIsActive::class])->group(function () {
    Route::post('/logout', [AuthenticatedSessionController::class, 'destroy'])->name('logout');
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    // User Profile Management & Personal Activity Logs
    Route::get('/profil', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::put('/profil', [ProfileController::class, 'update'])->name('profile.update');
    Route::get('/profil/aktivitas', [ProfileController::class, 'logs'])->name('profile.logs');

    // Attendance Portal & Personal History
    Route::get('/presensi', [AttendanceController::class, 'portal'])->name('attendances.portal');
    Route::get('/presensi/riwayat', [AttendanceController::class, 'history'])->name('attendances.history');
    Route::get('/agendas/{agenda}', [AgendaController::class, 'staffShow'])->name('agendas.show');
    Route::get('/agendas/{agenda}/surat-edaran/pdf', [AgendaController::class, 'exportSuratEdaranPdf'])->middleware('throttle:export')->name('agendas.surat-edaran.pdf');
    Route::get('/agendas/{agenda}/surat-edaran/word', [AgendaController::class, 'exportSuratEdaranWord'])->middleware('throttle:export')->name('agendas.surat-edaran.word');
    Route::get('/agendas/{agenda}/presensi', [AttendanceController::class, 'create'])->name('attendances.create');
    Route::post('/agendas/{agenda}/presensi', [AttendanceController::class, 'store'])->middleware('throttle:30,1')->name('attendances.store');
    Route::get('/agendas/{agenda}/presensi/{attendance}/sukses', [AttendanceController::class, 'success'])->name('attendances.success');
    Route::get('/attendances/{attendance}/selfie', [AttendanceMediaController::class, 'selfie'])->name('attendances.selfie');
    Route::get('/attendances/{attendance}/signature', [AttendanceMediaController::class, 'signature'])->name('attendances.signature');

    // Agenda Management & Notulensi
    Route::prefix('admin/agendas')->name('admin.agendas.')->group(function () {
        Route::get('/', [AgendaController::class, 'index'])->name('index');
        Route::get('/create', [AgendaController::class, 'create'])->name('create');
        Route::get('/candidates', [AgendaController::class, 'candidates'])->name('candidates');
        Route::post('/', [AgendaController::class, 'store'])->name('store');
        Route::get('/{agenda}', [AgendaController::class, 'show'])->name('show');
        Route::get('/{agenda}/edit', [AgendaController::class, 'edit'])->name('edit');
        Route::put('/{agenda}', [AgendaController::class, 'update'])->name('update');
        Route::delete('/{agenda}', [AgendaController::class, 'destroy'])->name('destroy');
        Route::patch('/{agenda}/status', [AgendaController::class, 'updateStatus'])->name('update-status');
        Route::patch('/{agenda}/roles', [AgendaController::class, 'updateRoles'])->name('update-roles');
        Route::post('/{agenda}/participants', [AgendaController::class, 'addParticipants'])->name('add-participants');
        Route::get('/{agenda}/notulen', [AgendaController::class, 'notulen'])->name('notulen');
        Route::put('/{agenda}/notulen', [AgendaController::class, 'updateNotulen'])->name('update-notulen');
        Route::post('/{agenda}/notulen/images', [AgendaController::class, 'uploadNotulenImage'])
            ->middleware('throttle:30,1')
            ->name('notulen-images.store');
        Route::delete('/{agenda}/documentations/{documentation}', [AgendaController::class, 'deleteDocumentation'])->name('delete-documentation');
        Route::get('/{agenda}/surat-edaran', [AgendaController::class, 'suratEdaran'])->name('surat-edaran');
        Route::put('/{agenda}/surat-edaran', [AgendaController::class, 'updateSuratEdaran'])->name('update-surat-edaran');
        Route::get('/{agenda}/surat-edaran/export/pdf', [AgendaController::class, 'exportSuratEdaranPdf'])->middleware('throttle:export')->name('export-surat-edaran-pdf');
        Route::get('/{agenda}/surat-edaran/export/word', [AgendaController::class, 'exportSuratEdaranWord'])->middleware('throttle:export')->name('export-surat-edaran-word');
    });

    // Reports, Recap & Official Exports (PDF/Word/CSV)
    Route::prefix('admin/reports')->name('admin.reports.')->group(function () {
        Route::get('/', [ReportController::class, 'index'])->name('index');
        Route::get('/summary/csv', [ReportController::class, 'exportSummaryCsv'])->middleware('throttle:export')->name('summary.csv');
        Route::get('/{agenda}', [ReportController::class, 'show'])->name('show');
        // Export spawns a real LibreOffice process server-side. Throttling keeps a
        // single admin (or a stuck browser loop) from exhausting PHP-FPM workers.
        Route::match(['get', 'post'], '/{agenda}/export/pdf', [ReportController::class, 'exportPdf'])
            ->middleware('throttle:5,1')
            ->name('export.pdf');
        Route::match(['get', 'post'], '/{agenda}/export/word', [ReportController::class, 'exportWord'])
            ->middleware('throttle:5,1')
            ->name('export.word');
        Route::post('/{agenda}/report-config/reset', [ReportController::class, 'resetReportConfig'])->name('report-config.reset');
    });

    // Unit Management (Superadmin)
    Route::prefix('admin/units')->name('admin.units.')->group(function () {
        Route::get('/', [UnitController::class, 'index'])->name('index');
        Route::get('/create', [UnitController::class, 'create'])->name('create');
        Route::post('/', [UnitController::class, 'store'])->name('store');
        Route::get('/{unit}/edit', [UnitController::class, 'edit'])->name('edit');
        Route::put('/{unit}', [UnitController::class, 'update'])->name('update');
        Route::delete('/{unit}', [UnitController::class, 'destroy'])->name('destroy');
        Route::patch('/{unit}/toggle-status', [UnitController::class, 'toggleStatus'])->name('toggle-status');
    });

    // Scoped User Management (Superadmin & Admin Unit)
    Route::prefix('admin/users')->name('admin.users.')->group(function () {
        Route::get('/', [UserController::class, 'index'])->name('index');
        Route::get('/create', [UserController::class, 'create'])->name('create');
        Route::post('/', [UserController::class, 'store'])->name('store');
        Route::get('/{user}/edit', [UserController::class, 'edit'])->name('edit');
        Route::put('/{user}', [UserController::class, 'update'])->name('update');
        Route::delete('/{user}', [UserController::class, 'destroy'])->name('destroy');
        Route::patch('/{user}/toggle-status', [UserController::class, 'toggleStatus'])->name('toggle-status');
    });

    // System Activity Logs (Superadmin Only)
    Route::prefix('admin/logs')->name('admin.logs.')->group(function () {
        Route::get('/', [ActivityLogController::class, 'index'])->name('index');
    });
});
