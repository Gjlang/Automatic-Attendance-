<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\LoanRequest;
use App\Services\LoanService;
use Illuminate\Http\Request;

/** Route group: can:approve-loans. */
class LoanRequestController extends Controller
{
    public function index()
    {
        return view('admin.loans.requests', [
            'requests' => LoanRequest::with(['user', 'loans.asset'])->where('status', 'pending')->oldest()->get(),
        ]);
    }

    /**
     * One request with live stock. Read only: approving / rejecting are the POST routes below. The email link is signed
     * and expires (loan_review_link_days); a link with a bad or expired signature is refused. Login + approve-loans are
     * still required either way (route group), so the signature only proves the link came from us.
     */
    public function show(Request $request, LoanRequest $loanRequest, LoanService $loans)
    {
        if ($request->has('signature') && ! $request->hasValidRelativeSignature()) {
            abort(403, 'This review link is invalid or has expired. Open the request from Borrow requests.');
        }
        $loanRequest->load(['user.department', 'loans.asset.category', 'decider']);
        $stock = $loanRequest->status === 'pending' ? $loans->stock($loanRequest) : [];

        return view('admin.loans.show', [
            'req' => $loanRequest,
            'stock' => $stock,
            'stockProblem' => LoanService::stockHasProblem($stock),
        ]);
    }

    public function approve(Request $request, LoanRequest $loanRequest, LoanService $loans)
    {
        $loans->approve($loanRequest, $request->user());

        return back()->with('status', "Request #{$loanRequest->id} approved.");
    }

    public function reject(Request $request, LoanRequest $loanRequest, LoanService $loans)
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        $loans->reject($loanRequest, $request->user(), $data['reason'] ?? null);

        return back()->with('status', "Request #{$loanRequest->id} rejected.");
    }
}
