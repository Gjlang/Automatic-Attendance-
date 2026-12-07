<?php

namespace App\Http\Controllers\Admin;

use App\Exports\PayrollExport;
use App\Http\Controllers\Controller;
use App\Models\ExportLog;
use App\Models\PayPeriodLock;
use App\Services\ActivityLogger;
use App\Services\PayrollService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;

/** HR only (manage-employees): payroll figures per pay period, export, lock / unlock. */
class PayrollController extends Controller
{
    public function __construct(private PayrollService $payroll) {}

    public function index(Request $request)
    {
        [$start, $end] = $this->period($request);
        $lock = $this->payroll->activeLock($start, $end);

        return view('admin.payroll', [
            'start' => $start,
            'end' => $end,
            'periods' => $this->payroll->recentPeriods(),
            'rows' => $this->payroll->rows($start, $end),
            'lock' => $lock,
            // Attendance corrected after locking: the export still uses the snapshot, HR may unlock and re-lock.
            'changedSinceLock' => $lock && $lock->snapshot != $this->payroll->compute($start, $end),
            'history' => PayPeriodLock::whereDate('period_start', $start)->whereDate('period_end', $end)
                ->with(['locker', 'unlocker'])->latest('id')->get(),
        ]);
    }

    public function export(Request $request)
    {
        [$start, $end] = $this->period($request);
        $format = $request->validate(['format' => ['required', 'in:csv,xlsx']])['format'];
        $rows = $this->payroll->rows($start, $end);
        $period = $this->payroll->label($start, $end);

        // Logged without personal data: period, format and row count only.
        ExportLog::create([
            'user_id' => $request->user()->id, 'kind' => 'payroll', 'log_types' => ['payroll'],
            'filters' => ['period' => $period], 'format' => $format, 'row_count' => count($rows), 'created_at' => now(),
        ]);
        ActivityLogger::access('payroll', null, 'exported:'.$period);

        return $format === 'csv'
            ? response()->streamDownload(fn () => PayrollExport::csv($rows, fopen('php://output', 'w')), "payroll-{$period}.csv", ['Content-Type' => 'text/csv; charset=UTF-8'])
            : Excel::download(new PayrollExport($rows), "payroll-{$period}.xlsx", ExcelFormat::XLSX);
    }

    public function lock(Request $request)
    {
        [$start, $end] = $this->period($request);
        $this->payroll->lock($start, $end, $request->user());

        return back()->with('status', 'Pay period locked. Exports now use the figures as of this moment.');
    }

    public function unlock(Request $request)
    {
        [$start, $end] = $this->period($request);
        $reason = $request->validate(['reason' => ['required', 'string', 'min:5', 'max:500']])['reason'];
        $this->payroll->unlock($start, $end, $reason, $request->user());

        return back()->with('status', 'Pay period unlocked.');
    }

    /** Any date inside the wanted period (default: today's period). */
    private function period(Request $request): array
    {
        abort_unless($request->user()->can('manage-employees'), 403);
        $date = $request->validate(['period' => ['nullable', 'date_format:Y-m-d']])['period'] ?? null;

        return $this->payroll->period($date ? Carbon::createFromFormat('Y-m-d', $date) : null);
    }
}
