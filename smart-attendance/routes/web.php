<?php

use App\Http\Controllers\Admin\AssetController;
use App\Http\Controllers\Admin\AttendanceDashboardController;
use App\Http\Controllers\Admin\CategoryController;
use App\Http\Controllers\Admin\CorrectionAdminController;
use App\Http\Controllers\Admin\DepartmentController;
use App\Http\Controllers\Admin\EmployeeAttendanceController;
use App\Http\Controllers\Admin\EmployeeController;
use App\Http\Controllers\Admin\EmployeeImportController;
use App\Http\Controllers\Admin\FaceAdminController;
use App\Http\Controllers\Admin\GpsCalibrationController;
use App\Http\Controllers\Admin\HolidayController;
use App\Http\Controllers\Admin\LeaveBoardController;
use App\Http\Controllers\Admin\LeaveController;
use App\Http\Controllers\Admin\LeaveReportController;
use App\Http\Controllers\Admin\SopVideoAdminController;
use App\Http\Controllers\Admin\LivenessLabController;
use App\Http\Controllers\Admin\LoanController as AdminLoanController;
use App\Http\Controllers\Admin\LoanRequestController;
use App\Http\Controllers\Admin\LogController;
use App\Http\Controllers\Admin\PayrollController;
use App\Http\Controllers\Admin\PrivacyAdminController;
use App\Http\Controllers\Admin\QrController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\ReviewController;
use App\Http\Controllers\Admin\ScheduleController;
use App\Http\Controllers\Admin\SettingController;
use App\Http\Controllers\AssetCatalogController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\CorrectionController;
use App\Http\Controllers\EmailDecisionController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\LoanController;
use App\Http\Controllers\MyLeaveController;
use App\Http\Controllers\LeaveApprovalController;
use App\Http\Controllers\LeaveFormController;
use App\Http\Controllers\LeaveProofController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PrivacyController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\SopVideoController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect()->route('dashboard'));

// Health check for monitoring (no secrets, no details beyond ok / failing per check).
Route::get('/health', HealthController::class)->middleware('throttle:60,1')->name('health');

// PWA manifest (a route, not a static file, so the name follows config('app.name')).
Route::get('/manifest.webmanifest', fn () => response()->json([
    'name' => config('app.name'),
    'short_name' => 'BASS', // under the home-screen icon: the full name is too long
    'start_url' => '/attendance',
    'scope' => '/',
    'display' => 'standalone',
    'background_color' => '#ffffff',
    'theme_color' => '#4f46e5',
    'icons' => [
        ['src' => '/icons/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png'],
        ['src' => '/icons/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any maskable'],
    ],
], 200, ['Content-Type' => 'application/manifest+json']))->name('manifest');

// Approve / reject a borrow request from the email, no login: personal signed link, checked in the controller.
Route::middleware('throttle:30,1')->whereNumber('loanRequest')->group(function () {
    Route::get('/loan-requests/{loanRequest}/email-decision', [EmailDecisionController::class, 'show'])->name('loan-requests.email-decision');
    Route::post('/loan-requests/{loanRequest}/email-decision', [EmailDecisionController::class, 'decide'])->name('loan-requests.email-decision.store');
});
// Confirm (or decline) a return the borrower reported, from the email, no login: same rules as above.
Route::middleware('throttle:30,1')->whereNumber('loan')->group(function () {
    Route::get('/loans/{loan}/email-return', [EmailDecisionController::class, 'showReturn'])->name('loans.email-return');
    Route::post('/loans/{loan}/email-return', [EmailDecisionController::class, 'decideReturn'])->name('loans.email-return.store');
});

// R15 "Review and sign" from the HOD / MANAGEMENT APPROVAL leave emails, no login: random single-use token in a
// signed link (LeaveApprovalController). Per-IP rate limit; the POST is CSRF-protected like every web form.
Route::middleware('throttle:30,1')->where(['token' => '[A-Za-z0-9]{40,64}'])->group(function () {
    Route::get('/leave-approval/{token}', [LeaveApprovalController::class, 'show'])->name('leave-approval.show');
    Route::post('/leave-approval/{token}', [LeaveApprovalController::class, 'decide'])->name('leave-approval.decide');
});

// R27 kiosk check-in: no login, only a paired kiosk device (cookie sent to /kiosk only, KioskDevice middleware).
Route::prefix('kiosk')->name('kiosk.')->middleware(\App\Http\Middleware\KioskDevice::class)->group(function () {
    Route::get('/', [\App\Http\Controllers\KioskController::class, 'show'])->name('show');
    Route::post('/identify', [\App\Http\Controllers\KioskController::class, 'identify'])->name('identify');
    Route::post('/confirm', [\App\Http\Controllers\KioskController::class, 'confirm'])->name('confirm');
});

Route::middleware('auth')->group(function () {
    Route::get('/dashboard', fn () => view('dashboard'))->name('dashboard');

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
    Route::get('/my-leave', [MyLeaveController::class, 'index'])->name('leaves.mine');
    Route::get('/my-leave/preview', [MyLeaveController::class, 'preview'])->middleware('throttle:60,1')->name('leaves.preview');
    Route::post('/my-leave', [MyLeaveController::class, 'store'])->middleware('throttle:10,1')->name('leaves.store');
    Route::post('/my-leave/{leave}/cancel', [MyLeaveController::class, 'cancel'])->middleware('throttle:10,1')->name('leaves.cancel');
    Route::post('/my-leave/{leave}/proofs', [MyLeaveController::class, 'addProofs'])->middleware('throttle:10,1')->name('leaves.proofs');
    // Proof files: owner, HR Admin or Super Admin only (LeaveProofController); private disk, no public URL.
    Route::get('/leave-proofs/{leave}/{index}', [LeaveProofController::class, 'show'])->whereNumber('index')->middleware('throttle:60,1')->name('leaves.proof');
    // The signed leave form (printable) and its signature images: same rule as proofs (owner or HR / Super Admin).
    Route::get('/leaves/{leave}/form', [LeaveFormController::class, 'show'])->name('leaves.form');
    // The same form as one PDF: the letter, then each attachment on its own page(s).
    Route::get('/leaves/{leave}/form.pdf', [LeaveFormController::class, 'pdf'])->middleware('throttle:20,1')->name('leaves.form.pdf');
    // SOP videos: their own page (private disk, signed-in staff only).
    Route::get('/sop', [SopVideoController::class, 'index'])->name('sop.index');
    Route::get('/sop-videos/{video}', [SopVideoController::class, 'show'])->whereNumber('video')->middleware('throttle:120,1')->name('sop.video');
    Route::get('/leaves/{leave}/signature/{who}', [LeaveFormController::class, 'signature'])
        ->whereIn('who', ['applicant', 'approver', 'hod', 'management'])->middleware('throttle:60,1')->name('leaves.signature');
    Route::get('/attendance/attempts/{attempt}/status', [AttendanceController::class, 'attemptStatus'])
        ->middleware('throttle:60,1')->name('attendance.attempt-status');

    Route::get('/notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');

    // Asset loans (staff). Return / cancel are also used by approvers on behalf of staff (LoanPolicy).
    Route::get('/assets', [AssetCatalogController::class, 'index'])->name('assets.index');
    Route::get('/assets/{asset}', [AssetCatalogController::class, 'show'])->name('assets.show');
    Route::get('/borrow', [LoanController::class, 'create'])->name('borrow.create');
    Route::post('/borrow', [LoanController::class, 'store'])->middleware('throttle:10,1')->name('borrow.store');
    Route::get('/my-loans', [LoanController::class, 'mine'])->name('loans.mine');
    Route::post('/loans/{loan}/return', [LoanController::class, 'return'])->name('loans.return');
    Route::post('/loans/{loan}/cancel', [LoanController::class, 'cancel'])->name('loans.cancel');

    Route::prefix('admin')->name('admin.')->middleware('throttle:admin')->group(function () {
        Route::middleware('can:approve-loans')->group(function () {
            // One page for requests, loans, stock and history. The three old pages redirect there (query kept, section opened).
            Route::get('assets-loans', [AdminLoanController::class, 'page'])->name('assets-loans');
            Route::get('asset-dashboard', [AdminLoanController::class, 'legacy'])->defaults('section', 'overview')->name('asset-dashboard');
            Route::get('loan-requests', [AdminLoanController::class, 'legacy'])->defaults('section', 'pending')->name('loan-requests.index');
            Route::post('loan-requests/{loanRequest}/approve', [LoanRequestController::class, 'approve'])->name('loan-requests.approve');
            Route::post('loan-requests/{loanRequest}/reject', [LoanRequestController::class, 'reject'])->name('loan-requests.reject');
            Route::get('loan-requests/{loanRequest}', [LoanRequestController::class, 'show'])->whereNumber('loanRequest')->name('loan-requests.show');
            Route::get('loans', [AdminLoanController::class, 'legacy'])->defaults('section', 'history')->name('loans.index');
            Route::get('loans/export', [AdminLoanController::class, 'export'])->middleware('throttle:20,1')->name('loans.export');
            Route::post('loans/{loan}/return-decline', [LoanController::class, 'declineReturn'])->name('loans.return-decline');
        });
        Route::middleware('can:manage-assets')->group(function () {
            // Import before the resource so "import" is not read as an {asset} id.
            Route::get('assets/import', [AssetController::class, 'importForm'])->name('assets.import');
            Route::post('assets/import', [AssetController::class, 'import'])->name('assets.import.store');
            Route::resource('assets', AssetController::class)->except('show');
            Route::resource('categories', CategoryController::class)->only(['index', 'store', 'update']);
        });

        Route::get('privacy', [PrivacyAdminController::class, 'index'])->name('privacy.index');
        Route::post('privacy/requests/{privacyRequest}/respond', [PrivacyAdminController::class, 'updateRequest'])->name('privacy.requests.respond');
        Route::post('privacy/legal-hold', [PrivacyAdminController::class, 'legalHold'])->name('privacy.legal-hold');
        Route::post('privacy/biometrics/erase', [PrivacyAdminController::class, 'deleteBiometrics'])->name('privacy.biometrics.erase');
        Route::get('access-matrix', [PrivacyAdminController::class, 'matrix'])->name('access-matrix');

        // Import routes before the resource so "import" is not read as an {employee} id.
        Route::get('employees/import', [EmployeeImportController::class, 'create'])->name('employees.import');
        Route::post('employees/import/preview', [EmployeeImportController::class, 'preview'])->name('employees.import.preview');
        Route::post('employees/import', [EmployeeImportController::class, 'store'])->name('employees.import.store');
        // No destroy: employees are deactivated or archived (Super Admin, archived_at), never deleted.
        Route::get('employees/archived', [EmployeeController::class, 'archived'])->name('employees.archived');
        Route::get('employees/export', [EmployeeController::class, 'export'])->middleware('throttle:20,1')->name('employees.export');
        Route::resource('employees', EmployeeController::class)->except(['show', 'destroy']);
        Route::post('employees/{employee}/status', [EmployeeController::class, 'setStatus'])->name('employees.status');
        Route::get('employees/{employee}/archive', [EmployeeController::class, 'confirmArchive'])->name('employees.archive');
        Route::post('employees/{employee}/archive', [EmployeeController::class, 'archive'])->name('employees.archive.store');
        Route::post('employees/{employee}/restore', [EmployeeController::class, 'restore'])->name('employees.restore');
        Route::post('employees/{employee}/devices/{device}/revoke', [EmployeeController::class, 'revokeDevice'])->name('employees.devices.revoke');
        Route::post('employees/{employee}/schedules', [EmployeeController::class, 'assignSchedule'])->name('employees.schedules.store');
        Route::post('employees/{employee}/face/reset', [FaceAdminController::class, 'reset'])->name('employees.face.reset');

        // Selfies: signed + short-lived + permission-checked + access-logged.
        Route::get('face-photos/{verification}', [FaceAdminController::class, 'selfie'])->middleware('signed')->name('face-photos.show');
        Route::get('face-profiles/{profile}/photo', [FaceAdminController::class, 'registrationPhoto'])->middleware('signed')->name('face-profiles.photo');
        // Registered photo next to every selfie of that day, to check the right person scanned.
        Route::get('days/{day}/photos', [FaceAdminController::class, 'compare'])->name('days.photos');
        Route::get('photos', [FaceAdminController::class, 'index'])->name('photos.index');
        Route::post('photos/identify', [FaceAdminController::class, 'identify'])->middleware('throttle:30,1')->name('photos.identify');
        Route::get('face-test', [FaceAdminController::class, 'testForm'])->name('face-test');
        Route::post('face-test', [FaceAdminController::class, 'test'])->name('face-test.run');
        Route::get('liveness-lab', [LivenessLabController::class, 'index'])->name('liveness-lab');
        Route::post('liveness-lab', [LivenessLabController::class, 'run'])->name('liveness-lab.run');

        Route::get('holidays', [HolidayController::class, 'index'])->name('holidays.index');
        Route::post('holidays', [HolidayController::class, 'store'])->name('holidays.store');
        Route::put('holidays/{holiday}', [HolidayController::class, 'update'])->name('holidays.update');
        Route::delete('holidays/{holiday}', [HolidayController::class, 'destroy'])->name('holidays.destroy');

        Route::get('leaves', [LeaveController::class, 'index'])->name('leaves.index');
        Route::get('leaves/export', [LeaveController::class, 'export'])->middleware('throttle:10,1')->name('leaves.export');
        Route::get('leaves/calendar', [LeaveController::class, 'calendar'])->name('leaves.calendar');
        Route::post('leaves', [LeaveController::class, 'store'])->name('leaves.store');
        Route::post('leaves/{leave}/resend-approval', [LeaveController::class, 'resendApproval'])->middleware('throttle:10,1')->name('leaves.resend-approval');
        Route::post('leaves/bulk-delete', [LeaveController::class, 'destroyMany'])->middleware('throttle:10,1')->name('leaves.destroy-many');
        Route::post('leaves/{leave}/delete', [LeaveController::class, 'destroy'])->middleware('throttle:20,1')->name('leaves.destroy');
        Route::post('leaves/{leave}/{action}', [LeaveController::class, 'transition'])
            ->whereIn('action', ['approve', 'reject', 'cancel'])->name('leaves.transition');
        Route::get('leave-types', [LeaveController::class, 'types'])->name('leave-types.index');
        Route::post('leave-types', [LeaveController::class, 'storeType'])->name('leave-types.store');
        Route::post('leave-types/{type}/toggle', [LeaveController::class, 'toggleType'])->name('leave-types.toggle');
        // Admin > Leave tabs (R14): board, whole year, rules + start next year, report emails, SOP videos.
        Route::get('leave-board', [LeaveBoardController::class, 'index'])->name('leave-board.index');
        Route::post('leave-board', [LeaveBoardController::class, 'save'])->name('leave-board.save');
        Route::get('leave-board/year', [LeaveBoardController::class, 'year'])->name('leave-board.year');
        Route::get('leave-board/export', [LeaveBoardController::class, 'export'])->middleware('throttle:20,1')->name('leave-board.export');
        Route::get('leave-board/rules', [LeaveBoardController::class, 'rules'])->name('leave-board.rules');
        Route::post('leave-board/rules', [LeaveBoardController::class, 'saveRules'])->name('leave-board.rules.save');
        Route::post('leave-board/carry', [LeaveBoardController::class, 'carry'])->name('leave-board.carry');
        Route::post('leave-board/unpaid-from', [LeaveBoardController::class, 'saveUnpaidFrom'])->name('leave-board.unpaid-from');
        Route::get('leave-reports', [LeaveReportController::class, 'index'])->name('leave-reports.index');
        Route::post('leave-reports', [LeaveReportController::class, 'save'])->name('leave-reports.save');
        Route::post('leave-reports/send', [LeaveReportController::class, 'send'])->middleware('throttle:6,1')->name('leave-reports.send');
        Route::post('leave-reports/test', [LeaveReportController::class, 'test'])->middleware('throttle:6,1')->name('leave-reports.test');
        Route::get('sop-videos', [SopVideoAdminController::class, 'index'])->name('sop-videos.index');
        Route::post('sop-videos/import', [SopVideoAdminController::class, 'import'])->name('sop-videos.import');
        Route::post('sop-videos/upload', [SopVideoAdminController::class, 'init'])->middleware('throttle:30,1')->name('sop-videos.upload');
        Route::get('sop-videos/upload/{token}', [SopVideoAdminController::class, 'status'])->name('sop-videos.upload.status');
        Route::post('sop-videos/upload/{token}/chunk', [SopVideoAdminController::class, 'chunk'])->middleware('throttle:2000,1')->name('sop-videos.upload.chunk');
        Route::post('sop-videos/upload/{token}/finish', [SopVideoAdminController::class, 'finish'])->name('sop-videos.upload.finish');
        Route::put('sop-videos/{video}', [SopVideoAdminController::class, 'update'])->name('sop-videos.update');
        Route::post('sop-videos/{video}/move/{direction}', [SopVideoAdminController::class, 'move'])->whereIn('direction', ['up', 'down'])->name('sop-videos.move');
        Route::delete('sop-videos/{video}', [SopVideoAdminController::class, 'destroy'])->name('sop-videos.destroy');        Route::get('payroll', [PayrollController::class, 'index'])->name('payroll.index');
        Route::get('payroll/export', [PayrollController::class, 'export'])->middleware('throttle:20,1')->name('payroll.export');
        Route::post('payroll/lock', [PayrollController::class, 'lock'])->name('payroll.lock');
        Route::post('payroll/unlock', [PayrollController::class, 'unlock'])->name('payroll.unlock');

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
        Route::post('attendance/status', [CorrectionAdminController::class, 'status'])->name('attendance.status');

        Route::get('attendance', [AttendanceDashboardController::class, 'index'])->name('attendance.index');
        Route::get('attendance/overview', [AttendanceDashboardController::class, 'overview'])->name('attendance.overview');
        Route::get('attendance/export', [AttendanceDashboardController::class, 'export'])->middleware('throttle:20,1')->name('attendance.export');
        Route::get('attendance/print', [AttendanceDashboardController::class, 'print'])->middleware('throttle:20,1')->name('attendance.print');
        Route::get('attendance/export-month', [AttendanceDashboardController::class, 'exportMonth'])->middleware('throttle:20,1')->name('attendance.export-month');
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
        Route::get('kiosks', [\App\Http\Controllers\Admin\KioskAdminController::class, 'index'])->name('kiosks.index');
        Route::post('kiosks/pair', [\App\Http\Controllers\Admin\KioskAdminController::class, 'pair'])->middleware('throttle:10,1')->name('kiosks.pair');
        Route::post('kiosks/auto-verify', [\App\Http\Controllers\Admin\KioskAdminController::class, 'autoVerify'])->name('kiosks.auto-verify');
        Route::put('kiosks/{kiosk}', [\App\Http\Controllers\Admin\KioskAdminController::class, 'update'])->name('kiosks.update');
        Route::post('kiosks/{kiosk}/revoke', [\App\Http\Controllers\Admin\KioskAdminController::class, 'revoke'])->name('kiosks.revoke');
        Route::get('qr', [QrController::class, 'show'])->name('qr');
        Route::get('qr/print', [QrController::class, 'print'])->name('qr.print');

        Route::get('gps-calibration', [GpsCalibrationController::class, 'index'])->name('gps-calibration');
        Route::post('gps-calibration/analyze', [GpsCalibrationController::class, 'analyze'])->name('gps-calibration.analyze');
        Route::post('gps-calibration/apply', [GpsCalibrationController::class, 'apply'])->name('gps-calibration.apply');
        Route::post('gps-calibration/office', [GpsCalibrationController::class, 'setOffice'])->name('gps-calibration.office');
    });
});

require __DIR__.'/auth.php';
