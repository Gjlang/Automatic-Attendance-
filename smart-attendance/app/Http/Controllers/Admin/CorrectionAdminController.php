<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AttendanceDay;
use App\Models\AuditLog;
use App\Models\CorrectionRequest;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\CorrectionService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/** HR side: correction request queue, direct corrections on the day page, authorised absences. */
class CorrectionAdminController extends Controller
{
    public function index(Request $request)
    {
        $this->allow($request);

        return view('admin.corrections.index', [
            'pending' => CorrectionRequest::with(['user.department', 'record.attempt'])->where('status', 'pending')->oldest()->paginate(25),
            'decided' => CorrectionRequest::with(['user', 'decider'])->where('status', '!=', 'pending')->latest('decided_at')->limit(10)->get(),
            'employees' => User::active()->orderBy('name')->get(['id', 'name', 'employee_id']),
        ]);
    }

    public function decide(Request $request, CorrectionRequest $correction, string $decision, CorrectionService $service)
    {
        $this->allow($request);
        $reason = $request->validate(['decision_reason' => ['required', 'string', 'min:3', 'max:1000']])['decision_reason'];

        $decision === 'approve'
            ? $service->approve($correction, $reason, $request->user())
            : $service->reject($correction, $reason, $request->user());

        return back()->with('status', 'Request '.($decision === 'approve' ? 'approved' : 'rejected').'. The employee was notified.');
    }

    public function attachment(Request $request, CorrectionRequest $correction)
    {
        $this->allow($request);
        $disk = Storage::disk(config('attendance.face.disk'));
        abort_unless($correction->attachment_path && $disk->exists($correction->attachment_path), 404);
        ActivityLogger::access('correction_attachment', $correction->id, 'viewed');

        return $disk->download($correction->attachment_path, 'correction-'.$correction->id.'.'.pathinfo($correction->attachment_path, PATHINFO_EXTENSION));
    }

    public function absence(Request $request, CorrectionService $service)
    {
        $this->allow($request);
        $data = $request->validate([
            'user_id' => ['required', 'exists:users,id'],
            'work_date' => ['required', 'date_format:Y-m-d'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'evidence_note' => ['nullable', 'string', 'max:1000'],
        ]);

        $request->user()->refuseOwn($data['user_id'], 'user_id', 'record an absence');
        $service->recordAuthorizedAbsence(User::findOrFail($data['user_id']), Carbon::parse($data['work_date']), $data['reason'], $data['evidence_note'] ?? null);

        return back()->with('status', 'Authorised absence recorded.');
    }

    /** Day page: every record (including superseded ones), change history, direct correction. */
    public function day(Request $request, AttendanceDay $day)
    {
        $this->allow($request);
        $day->load(['user', 'records.attempt', 'records.reviewer']);
        $recordIds = $day->records->pluck('id');
        $requestIds = CorrectionRequest::where('user_id', $day->user_id)->whereDate('work_date', $day->work_date)->pluck('id');

        $history = AuditLog::with('actor')
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('subject_type', AttendanceDay::class)->where('subject_id', $day->id))
                ->orWhere(fn ($w) => $w->where('subject_type', \App\Models\AttendanceRecord::class)->whereIn('subject_id', $recordIds))
                ->orWhere(fn ($w) => $w->where('subject_type', CorrectionRequest::class)->whereIn('subject_id', $requestIds)))
            ->latest('id')->get();

        return view('admin.corrections.day', compact('day', 'history'));
    }

    public function correct(Request $request, AttendanceDay $day, CorrectionService $service)
    {
        $this->allow($request);
        $data = $request->validate([
            'check_in' => ['nullable', 'date_format:H:i', 'required_without:check_out'],
            'check_out' => ['nullable', 'date_format:H:i'],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        $request->user()->refuseOwn($day->user_id, 'reason', 'correct attendance');
        $service->apply($day->user, $day->work_date, $data['check_in'] ?? null, $data['check_out'] ?? null, $data['reason']);

        return back()->with('status', 'Record corrected. The old values are kept in the history.');
    }

    /** Super Admin / HR: change any employee's status for a date, from the dashboard row or the day page. */
    public function status(Request $request, CorrectionService $service)
    {
        $this->allow($request);
        $data = $request->validate([
            'user_id' => ['required', 'exists:users,id'],
            'work_date' => ['required', 'date_format:Y-m-d'],
            'status' => ['required', Rule::in(CorrectionService::MANUAL_STATUSES)],
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
        ]);

        $request->user()->refuseOwn($data['user_id'], 'reason', 'change attendance status');
        $service->setStatus(User::findOrFail($data['user_id']), Carbon::parse($data['work_date']), $data['status'], $data['reason']);

        return back()->with('status', 'Status changed to '.str_replace('_', ' ', $data['status']).'. The change is in the history.');
    }

    private function allow(Request $request): void
    {
        abort_unless($request->user()->can('correct-attendance'), 403);
    }
}
