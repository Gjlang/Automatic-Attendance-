<?php

namespace App\Http\Controllers;

use App\Models\CorrectionRequest;
use App\Services\CorrectionService;
use Illuminate\Http\Request;

/** Employee side: ask HR to fix a check-in / check-out, see decisions. */
class CorrectionController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        abort_unless($user->can('use-attendance'), 403);
        $user->unreadNotifications()->update(['read_at' => now()]);

        return view('corrections.index', [
            'requests' => CorrectionRequest::where('user_id', $user->id)->latest()->limit(30)->get(),
            'date' => $request->query('date', today()->toDateString()),
        ]);
    }

    public function store(Request $request, CorrectionService $service)
    {
        abort_unless($request->user()->can('use-attendance'), 403);
        $cfg = config('attendance.corrections');
        $data = $request->validate([
            'work_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today', 'after_or_equal:'.today()->subDays($cfg['max_days_back'])->toDateString()],
            'check_in' => ['nullable', 'date_format:H:i', 'required_without:check_out'],
            'check_out' => ['nullable', 'date_format:H:i'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'attachment' => ['nullable', 'file', 'mimes:'.$cfg['attachment_mimes'], 'max:'.$cfg['attachment_max_kb']],
        ], ['check_in.required_without' => 'Give the check-in time, the check-out time, or both.']);

        $service->submit($request->user(), $data, $request->file('attachment'));

        return redirect()->route('corrections.index')->with('status', 'Request sent to HR.');
    }
}
