<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PrivacyRequest;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\RetentionService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/** Privacy officer tools (Super Admin): requests, legal holds, biometric deletion, purge preview, access matrix. */
class PrivacyAdminController extends Controller
{
    public const PERMISSION_HELP = [
        'use-attendance' => 'Check in / out and see own attendance',
        'view-all-attendance' => 'Dashboard and every employee profile (summaries)',
        'view-verification-details' => 'Raw evidence: GPS coordinates and distances, face and liveness scores',
        'review-attendance' => 'Review queue: approve / reject / request retake',
        'correct-attendance' => 'Correction requests, direct corrections, authorised absences',
        'view-attendance-photos' => 'Open attendance selfies (every view logged)',
        'view-face-data' => 'Face test tool, liveness lab, delete biometric data (never the template itself)',
        'export-logs' => 'Logs section: attendance, verification, GPS, correction logs (view + export)',
        'export-sensitive-logs' => 'Audit, access, login/security and export logs (view + export)',
        'manage-settings' => 'Settings, office location, QR code, privacy officer tools',
        'manage-employees' => 'Employees, departments, schedules, holidays, leave, face reset',
        'view-reports' => 'Reports and report export',
        'approve-loans' => 'Asset loans: approve / reject requests, return for others, loan history, asset dashboard',
        'manage-assets' => 'Asset loans: assets, categories, CSV import',
    ];

    public function index(Request $request, RetentionService $retention)
    {
        $this->allow($request);

        return view('admin.privacy.index', [
            'requests' => PrivacyRequest::with(['user', 'handler'])->orderByRaw("CASE WHEN status IN ('open','in_progress') THEN 0 ELSE 1 END")
                ->orderBy('due_date')->paginate(25),
            'held' => User::where('legal_hold', true)->orderBy('name')->get(),
            'pendingDeletion' => User::whereNotNull('biometric_delete_after')->whereNull('biometric_deleted_at')->orderBy('biometric_delete_after')->get(),
            'employees' => User::orderBy('name')->get(['id', 'name', 'employee_id']),
            'preview' => $retention->purge(dryRun: true),
        ]);
    }

    public function updateRequest(Request $request, PrivacyRequest $privacyRequest)
    {
        $this->allow($request);
        $data = $request->validate([
            'status' => ['required', Rule::in(PrivacyRequest::STATUSES)],
            'response' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        $old = $privacyRequest->only(['status', 'response']);
        $privacyRequest->update($data + [
            'handled_by' => $request->user()->id,
            'closed_at' => in_array($data['status'], ['completed', 'rejected'], true) ? now() : null,
        ]);
        ActivityLogger::audit('privacy.request_updated', $privacyRequest, $old, $privacyRequest->only(['status', 'response']), $data['response']);

        return back()->with('status', 'Request updated.');
    }

    public function legalHold(Request $request, RetentionService $retention)
    {
        $this->allow($request);
        $data = $request->validate([
            'user_id' => ['required', 'exists:users,id'],
            'hold' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ]);
        $retention->setLegalHold(User::findOrFail($data['user_id']), (bool) $data['hold'], $data['reason']);

        return back()->with('status', 'Legal hold updated.');
    }

    public function deleteBiometrics(Request $request, RetentionService $retention)
    {
        abort_unless($request->user()->can('view-face-data'), 403);
        $data = $request->validate([
            'user_id' => ['required', 'exists:users,id'],
            'reason' => ['required', 'string', 'min:5', 'max:500'],
            'confirm' => ['accepted'],
        ], ['confirm.accepted' => 'Tick the box to confirm. This cannot be undone.']);

        $retention->deleteBiometricsNow(User::findOrFail($data['user_id']), $data['reason']);

        return back()->with('status', 'Face data deleted. The employee must register again before the next scan.');
    }

    /** "Who can see what": every role x permission, straight from the database. */
    public function matrix(Request $request)
    {
        $this->allow($request);

        return view('admin.privacy.matrix', [
            'roles' => Role::with('permissions')->orderBy('id')->get(),
            'permissions' => Permission::orderBy('id')->pluck('name'),
            'help' => self::PERMISSION_HELP,
        ]);
    }

    private function allow(Request $request): void
    {
        abort_unless($request->user()->can('manage-settings'), 403);
    }
}
