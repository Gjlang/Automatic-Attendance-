<?php

namespace App\Http\Controllers\Admin;

use App\Exports\ReportExport;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\Loan;
use App\Models\LoanRequest;
use App\Models\User;
use App\Services\ActivityLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;

/** Route group: can:approve-loans. Asset dashboard, full loan history, export. */
class LoanController extends Controller
{
    public const FILTER_STATUSES = ['pending', 'approved', 'borrowed', 'overdue', 'returned', 'late', 'rejected', 'cancelled'];

    public function dashboard()
    {
        // shortcut: statuses are worked out in PHP over all assets; fine for hundreds, move to SQL if stock reaches thousands.
        $statuses = Asset::active()->with('approvedLoans')->get()->map->status()->countBy();

        return view('admin.loans.dashboard', [
            'cards' => [
                'Total' => $statuses->sum(),
                'Available' => $statuses['available'] ?? 0,
                'Borrowed' => $statuses['borrowed'] ?? 0,
                'Overdue' => $statuses['overdue'] ?? 0,
            ],
            'overdue' => Loan::with(['asset', 'user'])->where('status', 'approved')->whereDate('expected_return', '<', today())->orderBy('expected_return')->get(),
            'recent' => Loan::with(['asset', 'user'])->latest()->limit(10)->get(),
            'pendingRequests' => LoanRequest::where('status', 'pending')->count(),
        ]);
    }

    public function index(Request $request)
    {
        $filters = $this->filters($request);

        return view('admin.loans.index', [
            'loans' => $this->query($filters)->paginate(25)->withQueryString(),
            'filters' => $filters,
            'users' => User::whereHas('loans')->orderBy('name')->get(['id', 'name']),
            'assets' => Asset::orderBy('code')->get(['id', 'code', 'name']),
        ]);
    }

    public function export(Request $request)
    {
        $filters = $this->filters($request);
        $format = $request->validate(['format' => ['required', 'in:xlsx,csv']])['format'];
        $loans = $this->query($filters)->get();

        ActivityLogger::access('loans', null, 'exported');

        return Excel::download(new ReportExport([
            'title' => 'Asset loans',
            'generated_at' => now()->format('d M Y H:i'),
            'filters' => array_filter($filters),
            'columns' => ['Request', 'Code', 'Asset', 'Borrower', 'Date out', 'Expected return', 'Returned on', 'Status', 'Days late'],
            'rows' => $loans->map(fn (Loan $l) => [
                $l->loan_request_id, $l->asset->code, $l->asset->name, $l->user->name,
                $l->date_out->toDateString(), $l->expected_return->toDateString(), $l->returned_on?->toDateString(),
                $l->displayStatus(), $l->isOverdue() || $l->isLate() ? $l->daysLate() : '',
            ]),
            'totals' => ['Loans' => $loans->count()],
        ]), 'asset-loans-'.now()->format('Ymd-His').'.'.$format, $format === 'csv' ? ExcelFormat::CSV : ExcelFormat::XLSX);
    }

    private function filters(Request $request): array
    {
        return $request->validate([
            'user_id' => ['nullable', 'integer'],
            'asset_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(self::FILTER_STATUSES)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
    }

    /** from/to: loans whose dates overlap that range. */
    private function query(array $f): Builder
    {
        $today = today()->toDateString();

        return Loan::with(['asset', 'user'])
            ->when($f['user_id'] ?? null, fn ($q, $v) => $q->where('user_id', $v))
            ->when($f['asset_id'] ?? null, fn ($q, $v) => $q->where('asset_id', $v))
            ->when($f['from'] ?? null, fn ($q, $v) => $q->whereDate('expected_return', '>=', $v))
            ->when($f['to'] ?? null, fn ($q, $v) => $q->whereDate('date_out', '<=', $v))
            ->when($f['status'] ?? null, fn ($q, $v) => match ($v) {
                'borrowed' => $q->where('status', 'approved')->whereDate('date_out', '<=', $today)->whereDate('expected_return', '>=', $today),
                'overdue' => $q->where('status', 'approved')->whereDate('expected_return', '<', $today),
                'late' => $q->where('status', 'returned')->whereColumn('returned_on', '>', 'expected_return'),
                default => $q->where('status', $v),
            })
            ->latest('date_out')->latest('id');
    }
}
