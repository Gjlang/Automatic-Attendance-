<?php

namespace App\Http\Controllers;

use App\Http\Requests\Loans\BorrowRequest;
use App\Http\Requests\Loans\ReturnLoanRequest;
use App\Models\Asset;
use App\Models\Loan;
use App\Services\LoanService;
use Illuminate\Http\Request;

/** Staff side: borrow form, my loans, return and cancel (approvers use return/cancel on behalf of staff). */
class LoanController extends Controller
{
    public function create(Request $request)
    {
        return view('loans.borrow', [
            'assets' => Asset::active()->with(['category', 'approvedLoans'])->orderBy('code')->get()->groupBy('category.name'),
            'selected' => array_map('intval', (array) $request->query('asset', [])),
            'max' => (int) config('loans.max_items_per_user'),
        ]);
    }

    public function store(BorrowRequest $request, LoanService $loans)
    {
        $loans->borrow($request->user(), $request->validated('asset_ids'), $request->validated('date_out'), $request->validated('expected_return'));

        return redirect()->route('loans.mine')->with('status', 'Request sent. You will get an email when it is approved.');
    }

    public function mine(Request $request)
    {
        $base = Loan::with(['asset', 'loanRequest'])->where('user_id', $request->user()->id);

        return view('loans.mine', [
            'active' => (clone $base)->whereIn('status', Loan::ACTIVE)->orderBy('date_out')->get(),
            'history' => (clone $base)->whereNotIn('status', Loan::ACTIVE)->latest('updated_at')->paginate(20),
        ]);
    }

    public function return(ReturnLoanRequest $request, Loan $loan, LoanService $loans)
    {
        $loan = $loans->return($loan, $request->validated('returned_on'));

        return back()->with('status', "{$loan->asset->code} returned".($loan->isLate() ? " ({$loan->daysLate()} day(s) late)." : '.'));
    }

    public function cancel(Request $request, Loan $loan, LoanService $loans)
    {
        abort_unless($request->user()->can('cancel', $loan), 403);
        $loans->cancel($loan);

        return back()->with('status', 'Booking cancelled.');
    }
}
