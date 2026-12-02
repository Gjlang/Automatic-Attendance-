<?php

use App\Http\Controllers\Admin\AttendanceDashboardController;
use App\Http\Controllers\Admin\CorrectionAdminController;
use App\Http\Controllers\Admin\DepartmentController;
use App\Http\Controllers\Admin\EmployeeAttendanceController;
use App\Http\Controllers\Admin\EmployeeController;
use App\Http\Controllers\Admin\EmployeeImportController;
use App\Http\Controllers\Admin\FaceAdminController;
use App\Http\Controllers\Admin\GpsCalibrationController;
use App\Http\Controllers\Admin\HolidayController;
use App\Http\Controllers\Admin\LeaveController;
use App\Http\Controllers\Admin\LogController;
use App\Http\Controllers\Admin\LivenessLabController;
use App\Http\Controllers\Admin\PrivacyAdminController;
use App\Http\Controllers\Admin\QrController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\ReviewController;
use App\Http\Controllers\Admin\ScheduleController;
use App\Http\Controllers\Admin\SettingController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\CorrectionController;
use App\Http\Controllers\FaceController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\PrivacyController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\TwoFactorController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect()->route('dashboard'));

// Health check for monitoring (no secrets, no details beyond ok / failing per check).
Route::get('/health', HealthController::class)->middleware('throttle:60,1')->name('health');

// PWA manifest (a route, not a static file, so the name follows config('app.name')).
Route::get('/manifest.webmanifest', fn () => response()->json([
    'name' => config('app.name'),
    'short_name' => config('app.name'),
    'start_url' => '/attendance',
    'scope' => '/',
    'display' => 'standalone',
    'background_color' => '#f3f4f6',
    'theme_color' => '#4f46e5',
    'icons' => [
        ['src' => '/icons/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png'],
        ['src' => '/icons/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any maskable'],
    ],
], 200, ['Content-Type' => 'application/manifest+json']))->name('manifest');

Route::middleware('auth')->group(function () {
    Route::get('/dashboard', fn () => view('dashboard'))->name('dashboard');

    // Two-factor authentication (required for admin roles, see AccountSecurity middleware).
    Route::get('/two-factor/setup', [TwoFactorController::class, 'setup'])->name('two-factor.setup');
    Route::post('/two-factor/setup', [TwoFactorController::class, 'confirm'])->middleware('throttle:10,1')->name('two-factor.confirm');
    Route::get('/two-factor/challenge', [TwoFactorController::class, 'challenge'])->name('two-factor.challenge');
    Route::post('/two-factor/challenge', [TwoFactorController::class, 'verify'])->middleware('throttle:5,1')->name('two-factor.verify');

    // The permanent office QR points here.
    Route::get('/attendance', [AttendanceController::class, 'show'])->name('attendance.show');
    Route::post('/attendance', [AttendanceController::class, 'store'])
        ->middleware('throttle:attendance') // per user + per IP, see AppServiceProvider
        ->name('attendance.store');
    Route::post('/attendance/break', [AttendanceController::class, 'toggleBreak'])
        ->middleware('throttle:attendance')
        ->name('attendance.break');
    Route::get('/my-attendance', [AttendanceController::class, 'mine'])->name('attendance.mine');
    Route::get('/privacy', [PrivacyController::class, 'show'])->name('privacy.show');
    Route::get('/privacy/my-data', [PrivacyController::class, 'download'])->middleware('throttle:5,1')->name('privacy.download');
    Route::post('/privacy/requests', [PrivacyController::class, 'store'])->middleware('throttle:5,1')->name('privacy.requests.store');

    Route::get('/corrections', [CorrectionController::class, 'index'])->name('corrections.index');
    Route::post('/corrections', [CorrectionController::class, 'store'])->middleware('throttle:10,1')->name('corrections.store');
    Route::get('/attendance/attempts/{attempt}/status', [AttendanceController::class, 'attemptStatus'])
        ->middleware('throttle:60,1')->name('attendance.attempt-status');

    // One-time privacy notice and face registration.
    Route::get('/face/consent', [FaceController::class, 'consent'])->name('face.consent');
    Route::post('/face/consent', [FaceController::class, 'acceptConsent'])->name('face.consent.accept');
    Route::get('/face/register', [FaceController::class, 'create'])->name('face.register');
    Route::post('/face/register', [FaceController::class, 'store'])->middleware('throttle:10,1')->name('face.register.store');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');

    Route::prefix('admin')->name('admin.')->middleware('throttle:admin')->group(function () {
        Route::get('privacy', [PrivacyAdminController::class, 'index'])->name('privacy.index');
        Route::post('privacy/requests/{privacyRequest}/respond', [PrivacyAdminController::class, 'updateRequest'])->name('privacy.requests.respond');
        Route::post('privacy/legal-hold', [PrivacyAdminController::class, 'legalHold'])->name('privacy.legal-hold');
        Route::post('privacy/biometrics/erase', [PrivacyAdminController::class, 'deleteBiometrics'])->name('privacy.biometrics.erase');
        Route::get('access-matrix', [PrivacyAdminController::class, 'matrix'])->name('access-matrix');

        // Import routes before the resource so "import" is not read as an {employee} id.
        Route::get('employees/import', [EmployeeImportController::class, 'create'])->name('employees.import');
        Route::post('employees/import/preview', [EmployeeImportController::class, 'preview'])->name('employees.import.preview');
        Route::post('employees/import', [EmployeeImportController::class, 'store'])->name('employees.import.store');
        // No destroy: employees are deactivated, never deleted.
        Route::resource('employees', EmployeeController::class)->except(['show', 'destroy']);
        Route::post('employees/{employee}/devices/{device}/revoke', [EmployeeController::class, 'revokeDevice'])->name('employees.devices.revoke');
        Route::post('employees/{employee}/schedules', [EmployeeController::class, 'assignSchedule'])->name('employees.schedules.store');
        Route::post('employees/{employee}/face/reset', [FaceAdminController::class, 'reset'])->name('employees.face.reset');

        // Selfies: signed + short-lived + permission-checked + access-logged.
        Route::get('face-photos/{verification}', [FaceAdminController::class, 'selfie'])->middleware('signed')->name('face-photos.show');
        Route::get('face-test', [FaceAdminController::class, 'testForm'])->name('face-test');
        Route::post('face-test', [FaceAdminController::class, 'test'])->name('face-test.run');
        Route::get('liveness-lab', [LivenessLabController::class, 'index'])->name('liveness-lab');
        Route::post('liveness-lab', [LivenessLabController::class, 'run'])->name('liveness-lab.run');

        Route::get('holidays', [HolidayController::class, 'index'])->name('holidays.index');
        Route::post('holidays', [HolidayController::class, 'store'])->name('holidays.store');
        Route::put('holidays/{holiday}', [HolidayController::class, 'update'])->name('holidays.update');
        Route::delete('holidays/{holiday}', [HolidayController::class, 'destroy'])->name('holidays.destroy');

        Route::get('leaves', [LeaveController::class, 'index'])->name('leaves.index');
        Route::post('leaves', [LeaveController::class, 'store'])->name('leaves.store');
        Route::post('leaves/{leave}/{action}', [LeaveController::class, 'transition'])
            ->whereIn('action', ['approve', 'reject', 'cancel'])->name('leaves.transition');

        // Phase 1 audit viewer now lives in the Logs section.
        Route::get('audit-logs', fn () => redirect('/admin/logs/audit'))->name('audit-logs.index');

        // Logs (read-only: no update/delete routes exist for any log) and exports.
        Route::get('logs', [LogController::class, 'index'])->name('logs.index');
        Route::post('logs/export', [LogController::class, 'export'])->middleware('throttle:20,1')->name('logs.export');
        Route::get('logs/{type}', [LogController::class, 'show'])->name('logs.show');
        Route::get('exports', [LogController::class, 'exports'])->name('exports.index');
        Route::get('exports/{export}/download', [LogController::class, 'download'])->name('exports.download');

        Route::get('reports', [ReportController::class, 'index'])->name('reports.index');
        Route::get('reports/export', [ReportController::class, 'export'])->middleware('throttle:20,1')->name('reports.export');

        Route::get('corrections', [CorrectionAdminController::class, 'index'])->name('corrections.index');
        Route::post('corrections/absence', [CorrectionAdminController::class, 'absence'])->name('corrections.absence');
        Route::post('corrections/{correction}/{decision}', [CorrectionAdminController::class, 'decide'])
            ->whereIn('decision', ['approve', 'reject'])->name('corrections.decide');
        Route::get('corrections/{correction}/attachment', [CorrectionAdminController::class, 'attachment'])->name('corrections.attachment');
        Route::get('days/{day}', [CorrectionAdminController::class, 'day'])->name('days.show');
        Route::post('days/{day}/correct', [CorrectionAdminController::class, 'correct'])->name('days.correct');

        Route::get('attendance', [AttendanceDashboardController::class, 'index'])->name('attendance.index');
        Route::get('attendance/overview', [AttendanceDashboardController::class, 'overview'])->name('attendance.overview');
        Route::get('employees/{employee}/attendance', [EmployeeAttendanceController::class, 'show'])->name('employees.attendance');
        Route::get('review', [ReviewController::class, 'index'])->name('review.index');
        Route::post('review/bulk', [ReviewController::class, 'bulk'])->name('review.bulk');
        Route::post('review/{record}/{decision}', [ReviewController::class, 'decide'])
            ->whereIn('decision', ['approve', 'reject', 'retake'])->name('review.decide');
        Route::get('departments', [DepartmentController::class, 'index'])->name('departments.index');
        Route::post('departments', [DepartmentController::class, 'store'])->name('departments.store');
        Route::get('schedules', [ScheduleController::class, 'index'])->name('schedules.index');
        Route::post('schedules', [ScheduleController::class, 'store'])->name('schedules.store');
        Route::put('schedules/{schedule}', [ScheduleController::class, 'update'])->name('schedules.update');
        Route::get('settings', [SettingController::class, 'edit'])->name('settings.edit');
        Route::put('settings', [SettingController::class, 'update'])->name('settings.update');
        Route::get('qr', [QrController::class, 'show'])->name('qr');
        Route::get('qr/print', [QrController::class, 'print'])->name('qr.print');

        Route::get('gps-calibration', [GpsCalibrationController::class, 'index'])->name('gps-calibration');
        Route::post('gps-calibration/analyze', [GpsCalibrationController::class, 'analyze'])->name('gps-calibration.analyze');
        Route::post('gps-calibration/apply', [GpsCalibrationController::class, 'apply'])->name('gps-calibration.apply');
        Route::post('gps-calibration/office', [GpsCalibrationController::class, 'setOffice'])->name('gps-calibration.office');
    });
});

require __DIR__.'/auth.php';
