<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\DailyInspectionController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DataExportController;
use App\Http\Controllers\DepartmentController;
use App\Http\Controllers\HazardAuditController;
use App\Http\Controllers\HazardPhotoController;
use App\Http\Controllers\HazardReportController;
use App\Http\Controllers\HazardResolutionController;
use App\Http\Controllers\InspectionFindingController;
use App\Http\Controllers\InspectionPhotoController;
use App\Http\Controllers\InspectionQuestionController;
use App\Http\Controllers\InspectionReviewController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\PenggunaController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RegisterController;
use App\Http\Controllers\RewardNonHseController;
use App\Http\Controllers\SafetyTalkController;
use App\Http\Controllers\SafetyTalkManagementController;
use App\Http\Controllers\SapController;
use App\Http\Controllers\ShiftController;
use App\Http\Controllers\TargetHseController;
use App\Http\Controllers\UserRoleController;
use App\Http\Controllers\WorkAreaController;
use App\Http\Middleware\RequireAdminActionIdentity;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
*/

// PUBLIK: autentikasi dan pengalihan awal.
Route::get('/', function () {
    if (! Auth::check()) {
        return redirect()->route('login');
    }

    return redirect()->route('dashboard');
});

// Shortcut administrasi mengikuti identitas dan izin akun yang sedang login.
Route::get('/dev-login', function () {
    return redirect()->route('admin.departments.index');
})->middleware(['auth', 'active', 'admin'])->name('dev.login');

// Guest Authentication Routes (UC-01 Registrasi, UC-02 Login)
Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLoginForm'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->name('login.submit');
    Route::get('/register', [RegisterController::class, 'create'])->name('register');
    Route::post('/register', [RegisterController::class, 'store'])->middleware('throttle:6,1')->name('register.store');

    // PBI-07: Reset Password via Email (UC-04)
    Route::get('/forgot-password', [PasswordResetController::class, 'create'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'store'])->middleware('throttle:6,1')->name('password.email');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'edit'])->name('password.reset');
    Route::post('/reset-password', [PasswordResetController::class, 'update'])->middleware('throttle:6,1')->name('password.update');
});

// Authenticated Routes (UC-03 Logout & Dashboards)
Route::post('/demo/login/{account}', [AuthController::class, 'demoLogin'])->middleware('throttle:6,1')->name('demo.login');

Route::post('/logout', [AuthController::class, 'logout'])
    ->middleware(['auth', 'active'])->name('logout');

Route::middleware(['auth', 'active', 'can:access-application'])->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::put('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    // PBI-27 Kelola Notifikasi
    Route::get('/notifikasi', [NotificationController::class, 'index'])
        ->name('notifications.index');
    Route::patch('/notifikasi/baca-semua', [NotificationController::class, 'markAllAsRead'])
        ->name('notifications.read-all');
    Route::patch('/notifikasi/{notification}/baca', [NotificationController::class, 'markAsRead'])
        ->name('notifications.read');

    Route::get('/pencapaian-sap', [SapController::class, 'mine'])->name('sap.mine');

    // Daily Inspections
    Route::get('/daily-inspections', [DailyInspectionController::class, 'index'])->name('daily-inspections.index');
    Route::middleware('inspection-user')->group(function () {
        Route::get('/daily-inspections/create', [DailyInspectionController::class, 'create'])->name('daily-inspections.create');
        Route::post('/daily-inspections', [DailyInspectionController::class, 'store'])->name('daily-inspections.store');
    });
    Route::get('/work-areas/{workArea}/active-questions', [InspectionQuestionController::class, 'index'])
        ->name('work-areas.active-questions');

    // Review dan tindak lanjut temuan inspeksi di menu Inspeksi Harian (PBI-25, UC-20 dan UC-21).
    Route::get('/daily-inspections/{dailyInspection}', [InspectionReviewController::class, 'show'])
        ->whereNumber('dailyInspection')->name('daily-inspections.show');
    Route::patch('/daily-inspections/{dailyInspection}/review', [InspectionReviewController::class, 'update'])
        ->whereNumber('dailyInspection')->middleware('admin')->name('daily-inspections.review.update');
    Route::post('/daily-inspections/{dailyInspection}/findings/{finding}/follow-up', [InspectionFindingController::class, 'followUp'])
        ->whereNumber(['dailyInspection', 'finding'])->name('daily-inspections.findings.follow-up');
    Route::get('/daily-inspections/{dailyInspection}/foto/{photoId}', [InspectionPhotoController::class, 'finding'])
        ->whereNumber(['dailyInspection', 'photoId'])->name('daily-inspections.photos.show');
    Route::get('/daily-inspections/{dailyInspection}/findings/{finding}/foto/{photoId}', [InspectionPhotoController::class, 'resolution'])
        ->whereNumber(['dailyInspection', 'finding', 'photoId'])->name('daily-inspections.findings.photos.show');

    // Laporan bahaya dan pengajuan penyelesaian.
    Route::get('/laporan-saya', [HazardReportController::class, 'mine'])->name('hazards.mine');
    Route::get('/laporan-bahaya', [HazardReportController::class, 'index'])->name('hazards.index');

    Route::get('/laporan-bahaya/create', [HazardReportController::class, 'create'])->name('hazards.create');
    Route::post('/laporan-bahaya', [HazardReportController::class, 'store'])->name('hazards.store');
    Route::get('/laporan-bahaya/{hazardReport}', [HazardReportController::class, 'show'])
        ->withTrashed()->name('hazards.show');
    Route::patch('/laporan-bahaya/{hazardReport}/status', [HazardReportController::class, 'updateStatus'])
        ->name('hazards.status.update');
    Route::get('/laporan-bahaya/{hazardReport}/penyelesaian', [HazardResolutionController::class, 'create'])
        ->name('hazards.resolutions.create');
    Route::post('/laporan-bahaya/{hazardReport}/penyelesaian', [HazardResolutionController::class, 'store'])
        ->name('hazards.resolutions.store');
    Route::patch('/laporan-bahaya/{hazardReport}/penyelesaian/{resolution}/verifikasi', [HazardResolutionController::class, 'verify'])
        ->scopeBindings()->name('hazards.resolutions.verify');
    Route::get('/laporan-bahaya/{hazardReport}/foto/{photo}', [HazardPhotoController::class, 'hazard'])
        ->withTrashed()->name('hazards.photos.show');
    Route::get('/laporan-bahaya/{hazardReport}/bukti/{photo}', [HazardPhotoController::class, 'resolution'])
        ->withTrashed()->name('hazards.resolution-photos.show');

    // ---- PBI-20: Pencatatan Safety Talk (route statis SEBELUM {safetyTalk}) ----
    Route::get('/safety-talk', [SafetyTalkController::class, 'index'])->name('safety-talks.index');
    Route::get('/safety-talk/create', [SafetyTalkController::class, 'create'])->name('safety-talks.create');
    Route::post('/safety-talk', [SafetyTalkController::class, 'store'])->name('safety-talks.store');
    Route::get('/safety-talk/{safetyTalk}', [SafetyTalkController::class, 'show'])
        ->withTrashed()->name('safety-talks.show');

    // Admin & Super Admin Only Routes
    Route::middleware('admin')->group(function () {
        // ---- PBI-21: Verifikasi dan Kelola Safety Talk ----
        Route::post('/safety-talk/{safetyTalk}/verifikasi', [SafetyTalkManagementController::class, 'verify'])
            ->name('safety-talks.verify');
        Route::delete('/safety-talk/{safetyTalk}', [SafetyTalkManagementController::class, 'archive'])
            ->name('safety-talks.archive');
        Route::post('/safety-talk/{safetyTalk}/pulihkan', [SafetyTalkManagementController::class, 'restore'])
            ->withTrashed()->name('safety-talks.restore');

        Route::get('/jejak-audit', [HazardAuditController::class, 'index'])->name('audit.index');
        Route::get('/jejak-audit/{id}', [HazardAuditController::class, 'show'])->whereNumber('id')->name('audit.show');

        Route::get('/sap', [SapController::class, 'index'])->name('sap.index');
        // PBI-23: Perhitungan ulang SAP khusus admin
        Route::post('/sap/recalculate', [SapController::class, 'recalculate'])
            ->name('sap.recalculate');

        Route::prefix('sap/aturan-konversi')->name('sap.aturan-konversi.')->group(function () {
            Route::view('/', 'sap.aturan-konversi.index')->name('index');
            Route::apiResource('reward', RewardNonHseController::class)
                ->where(['reward' => '[0-9]+']);
            Route::apiResource('target-hse', TargetHseController::class)
                ->parameters(['target-hse' => 'targetHse'])
                ->where(['targetHse' => '[0-9]+']);
        });

        // PBI-16 Penghapusan dan pemulihan laporan bahaya.
        Route::delete('/laporan-bahaya/{hazardReport}', [HazardReportController::class, 'destroy'])
            ->name('hazards.destroy');
        Route::patch('/laporan-bahaya/{hazardReport}/pulihkan', [HazardReportController::class, 'restore'])
            ->withTrashed()
            ->name('hazards.restore');
        Route::get('/data-master', [ShiftController::class, 'index'])->name('admin.data-master');
        // Kelola Shift Kerja (PBI-02) di bawah prefix /admin; nama route shifts.* tetap.
        Route::prefix('admin')->group(function () {
            Route::get('shifts', [ShiftController::class, 'index'])->name('shifts.index');

            Route::middleware(RequireAdminActionIdentity::class)->group(function () {
                Route::post('shifts', [ShiftController::class, 'store'])->name('shifts.store');
                Route::put('shifts/{shift}', [ShiftController::class, 'update'])->name('shifts.update');
                Route::patch('shifts/{shift}/toggle-status', [ShiftController::class, 'toggleStatus'])
                    ->name('shifts.toggle-status');
            });
        });

        Route::prefix('admin')->name('admin.')->group(function () {
            Route::middleware('can:manage-user-roles')->group(function () {
                Route::get('role-pengguna', [UserRoleController::class, 'index'])->name('user-roles.index');
                Route::patch('role-pengguna/{user}', [UserRoleController::class, 'update'])->name('user-roles.update');
            });

            // Pengguna Management
            Route::get('pengguna', [PenggunaController::class, 'index'])->name('pengguna.index');
            Route::post('pengguna', [PenggunaController::class, 'store'])->name('pengguna.store');
            Route::get('pengguna/export/all', [PenggunaController::class, 'exportAll'])->name('pengguna.export.all');
            Route::post('pengguna/export/selected', [PenggunaController::class, 'exportSelected'])->name('pengguna.export.selected');
            Route::post('pengguna/import/preview', [PenggunaController::class, 'previewImport'])->name('pengguna.import.preview');
            Route::post('pengguna/import/confirm', [PenggunaController::class, 'confirmImport'])->name('pengguna.import.confirm');
            Route::delete('pengguna/import', [PenggunaController::class, 'cancelImport'])->name('pengguna.import.cancel');
            Route::patch('pengguna/{pengguna}/status', [PenggunaController::class, 'status'])->name('pengguna.status');
            Route::put('pengguna/{pengguna}', [PenggunaController::class, 'update'])->name('pengguna.update');
            Route::post('pengguna/{pengguna}/reset-password', [PenggunaController::class, 'resetPassword'])->name('pengguna.reset-password');

            // PBI-28: Export Data ke Excel (.xlsx)
            Route::get('exports', [DataExportController::class, 'index'])->name('exports.index');
            Route::post('exports/download', [DataExportController::class, 'download'])->name('exports.download');
        });

        // Departemen, Area Kerja & Pertanyaan Inspeksi: tanpa form identitas/alasan admin, audit memakai akun Admin yang login.
        Route::prefix('admin')->name('admin.')->group(function () {
            Route::resource('departments', DepartmentController::class)->only(['index', 'store', 'update']);
            Route::patch('departments/{department}/toggle-status', [DepartmentController::class, 'toggleStatus'])
                ->name('departments.toggle-status');
        });

        // Area Kerja & Pertanyaan Inspeksi: konfirmasi tanpa isian, audit memakai akun Admin yang login.
        Route::prefix('admin')->name('admin.')->group(function () {
            Route::resource('work-areas', WorkAreaController::class)->only(['index', 'store', 'show', 'update']);
            Route::patch('work-areas/{workArea}/toggle-status', [WorkAreaController::class, 'toggleStatus'])
                ->name('work-areas.toggle-status');
            Route::post('work-areas/{workArea}/questions', [InspectionQuestionController::class, 'store'])
                ->name('work-areas.questions.store');
            Route::put('work-areas/{workArea}/questions/{question}', [InspectionQuestionController::class, 'update'])
                ->name('work-areas.questions.update');
            Route::patch('work-areas/{workArea}/questions/{question}/toggle-status', [InspectionQuestionController::class, 'toggleStatus'])
                ->name('work-areas.questions.toggle-status');
        });
    });
});
