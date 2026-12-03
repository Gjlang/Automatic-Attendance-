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

    public function approve(Request $request, LoanRequest $loanRequest, LoanService $loans)
    {
        $loans->approve($loanRequest, $request->user());

        return back()->with('status', "Request #{$loanRequest->id} approved.");
    }

    public function reject(Request $request, LoanRequest $loanRequest, LoanService $loans)
    {
        $loans->reject($loanRequest, $request->user());

        return back()->with('status', "Request #{$loanRequest->id} rejected.");
    }
}
