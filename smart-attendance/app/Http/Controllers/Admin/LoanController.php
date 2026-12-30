<?php

namespace App\Http\Controllers\Admin;

use App\Exports\ReportExport;
use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\Loan;
use App\Models\LoanRequest;
use App\Models\User;
use App\Services\ActivityLogger;
use App\Services\LoanService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;

/** Route group: can:approve-loans. Assets & Loans page (requests, active loans, overdue, stock, history), export. */
class LoanController extends Controller
{
    public const FILTER_STATUSES = ['pending', 'approved', 'borrowed', 'overdue', 'returned', 'late', 'rejected', 'cancelled'];

    /** Everything on one page. History keeps its filters, paging and export; the other sections show every open row. */
    public function page(Request $request, LoanService $service)
    {
        $filters = $this->filters($request);
        $active = Loan::with(['asset', 'user'])->where('status', 'approved')->orderBy('expected_return')->get();
        $overdue = $active->filter->isOverdue()->values();
        $pending = LoanRequest::with(['user', 'loans.asset'])->where('status', 'pending')->oldest()->get();
        $stock = $service->stockTable();

        return view('admin.loans.page', [
            'cards' => [
                'Total items' => $stock->sum('total'),
                'Available' => $stock->sum('available'),
                'On loan' => $stock->sum('on_loan'),
                'Overdue' => $overdue->count(),
                'Pending requests' => $pending->count(),
                'Low stock' => $stock->where('low', true)->count(),
            ],
            'pending' => $pending,
            'active' => $active,
            'overdue' => $overdue,
            'stock' => $stock,
            'loans' => $this->query($filters)->paginate(25)->withQueryString()->fragment('history'),
            'filters' => $filters,
            'users' => User::whereHas('loans')->orderBy('name')->get(['id', 'name']),
            'assets' => Asset::orderBy('code')->get(['id', 'code', 'name']),
        ]);
    }

    /** Old URLs (/admin/asset-dashboard, /admin/loan-requests, /admin/loans): same query string, matching section. */
    public function legacy(Request $request, string $section)
    {
        return redirect()->to(route('admin.assets-loans', $request->query()).'#'.$section);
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
            'plain' => $format === 'csv', // no logo rows in the CSV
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
