<?php

namespace App\Http\Controllers;

use App\Exports\MyDataExport;
use App\Models\ExportLog;
use App\Models\PrivacyRequest;
use App\Models\Setting;
use App\Services\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;

/** Employee privacy page: what is collected, retention, who sees it, own-data download, privacy requests. */
class PrivacyController extends Controller
{
    public function show(Request $request)
    {
        return view('privacy.show', [
            'retention' => [
                'Daily selfies' => Setting::get('retention_selfie_days'),
                'GPS readings' => Setting::get('retention_gps_days'),
                'Verification attempts (results and scores)' => Setting::get('retention_attempt_days'),
                'Attendance records (times, status)' => Setting::get('retention_attendance_days'),
                'Audit log of changes' => Setting::get('retention_audit_days'),
                'Face template and registration photo after you leave' => Setting::get('leaver_biometric_days'),
            ],
            'requests' => $request->user()->privacyRequests()->latest()->get(),
        ]);
    }

    public function download(Request $request)
    {
        $user = $request->user();
        ExportLog::create(['user_id' => $user->id, 'kind' => 'self', 'log_types' => ['my_data'], 'format' => 'xlsx', 'row_count' => 0, 'created_at' => now()]);
        ActivityLogger::access('own_data', $user->id, 'downloaded');

        return Excel::download(new MyDataExport($user), Str::slug(config('app.name')).'-my-data-'.now()->format('Ymd').'.xlsx');
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(PrivacyRequest::TYPES)],
            'details' => ['required', 'string', 'min:10', 'max:2000'],
        ]);

        $privacyRequest = $request->user()->privacyRequests()->create($data + [
            'status' => 'open',
            'due_date' => today()->addDays(21), // PDPA s.31: comply with an access request within 21 days
        ]);
        ActivityLogger::audit('privacy.request_created', $privacyRequest, null, ['type' => $data['type']]);

        return back()->with('status', 'Request sent. You will get an answer by '.$privacyRequest->due_date->format('d M Y').'.');
    }
}
