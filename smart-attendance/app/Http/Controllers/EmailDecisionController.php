<?php

namespace App\Http\Controllers;

use App\Models\Loan;
use App\Models\LoanRequest;
use App\Models\Setting;
use App\Models\User;
use App\Services\LoanService;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Approve / reject a borrow request straight from the email, without logging in. The link is personal (signed over
 * request id + recipient address), expires (loan_review_link_days) and only works while:
 *   - the switch loan_email_approval_enabled is on,
 *   - the address is still one that gets the request email (Settings), and
 *   - the request is still pending (so a link works once).
 * Opening the link (GET) only shows the request: mail scanners that open links cannot approve. The button POSTs.
 */
class EmailDecisionController extends Controller
{
    public function show(Request $request, LoanRequest $loanRequest, LoanService $loans)
    {
        $email = $this->recipient($request, $loans);
        $loanRequest->load(['user.department', 'loans.asset.category', 'decider']);

        return view('loans.email-decision', [
            'req' => $loanRequest,
            'email' => $email,
            'stock' => $loanRequest->status === 'pending' ? $loans->stock($loanRequest) : [],
        ]);
    }

    public function decide(Request $request, LoanRequest $loanRequest, LoanService $loans)
    {
        $email = $this->recipient($request, $loans);
        $data = $request->validate([
            'decision' => ['required', 'in:approve,reject'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        // Recorded as decided_by when the address belongs to an active approver; always kept in the audit log.
        $user = User::whereRaw('lower(email) = ?', [$email])->active()->first();
        $approver = $user?->can('approve-loans') ? $user : null;

        try {
            $data['decision'] === 'approve'
                ? $loans->approve($loanRequest, $approver, $email)
                : $loans->reject($loanRequest, $approver, $data['reason'] ?? null, $email);
        } catch (ValidationException $e) {
            return redirect()->to($request->fullUrl())->withErrors($e->errors());
        }

        return redirect()->to($request->fullUrl())
            ->with('status', "Request #{$loanRequest->id} ".($data['decision'] === 'approve' ? 'approved' : 'rejected').'. The borrower gets an email.');
    }

    /** A return the borrower reported: the approver checks the item and confirms (or declines). Opening changes nothing. */
    public function showReturn(Request $request, Loan $loan, LoanService $loans)
    {
        $email = $this->recipient($request, $loans);
        $loan->load(['asset.category', 'user.department']);

        return view('loans.email-return', ['loan' => $loan, 'email' => $email]);
    }

    public function decideReturn(Request $request, Loan $loan, LoanService $loans)
    {
        $email = $this->recipient($request, $loans);
        $data = $request->validate(['decision' => ['required', 'in:confirm,decline']]);
        $user = User::whereRaw('lower(email) = ?', [$email])->active()->first();
        $approver = $user?->can('approve-loans') ? $user : null;

        try {
            $data['decision'] === 'confirm'
                ? $loans->return($loan, null, $approver, $email)
                : $loans->declineReturn($loan, $approver, $email);
        } catch (ValidationException $e) {
            return redirect()->to($request->fullUrl())->withErrors($e->errors());
        }

        return redirect()->to($request->fullUrl())->with('status', $data['decision'] === 'confirm'
            ? 'Return confirmed. The borrower gets an email.'
            : 'Return declined: the item stays on loan. The borrower gets an email.');
    }

    private function recipient(Request $request, LoanService $loans): string
    {
        abort_unless($request->hasValidRelativeSignature(), 403, 'This link is invalid or has expired. Log in and open Assets & Loans instead.');
        abort_unless((bool) Setting::get('loan_email_approval_enabled'), 403, 'Approving from the email is switched off. Log in and open Assets & Loans instead.');
        $email = Str::lower((string) $request->query('email'));
        abort_unless(array_key_exists($email, $loans->approvalMailTo()), 403, 'This address can no longer approve from the email. Log in instead.');

        return $email;
    }
}
