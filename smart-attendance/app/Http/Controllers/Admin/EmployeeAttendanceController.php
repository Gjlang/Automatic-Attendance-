<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\EmployeeProfileService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

class EmployeeAttendanceController extends Controller
{
    public function show(Request $request, User $employee, EmployeeProfileService $profiles)
    {
        abort_unless($request->user()->can('view-all-attendance'), 403);
        $request->validate(['tab' => ['nullable', 'in:daily,weekly,monthly']]);

        $details = $request->user()->can('view-verification-details');
        $data = $profiles->build($employee, $details);

        // Signed, short-lived photo links only for viewers with view-attendance-photos; each view is logged.
        $photoUrls = collect();
        if ($request->user()->can('view-attendance-photos')) {
            $photoUrls = $data['attempts']->flatMap->faceVerifications->filter(fn ($f) => $f->selfie_path)
                ->mapWithKeys(fn ($f) => [$f->id => URL::temporarySignedRoute('admin.face-photos.show',
                    now()->addMinutes((int) config('attendance.face.photo_link_minutes')), ['verification' => $f->id])]);
        }

        ActivityLogger::access('employee_profile', $employee->id, 'viewed');

        return view('admin.attendance.profile', $data + [
            'employee' => $employee->load('department'),
            'tab' => $request->query('tab', 'daily'),
            'showDetails' => $details,
            'photoUrls' => $photoUrls,
        ]);
    }
}
