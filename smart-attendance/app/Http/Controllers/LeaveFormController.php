<?php

namespace App\Http\Controllers;

use App\Models\Leave;
use App\Models\LeaveType;
use App\Services\ActivityLogger;
use App\Services\LeaveService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * The leave form as on paper (Bluedale "Leave Form", Updated: Jan-2021), filled in and signed, printable.
 * HR / Super Admin review and sign it here. Only the applicant or someone who manages employees may open it.
 */
class LeaveFormController extends Controller
{
    /** Print with attachments: page 1 the letter, then one page (or the PDF's pages) per attachment. */
    public function pdf(Request $request, Leave $leave)
    {
        $this->allow($request, $leave);
        ActivityLogger::access('leave_form', $leave->id, 'pdf');

        $leave->loadMissing('user');
        // ?download=1 saves the file; otherwise it opens in the browser to print. The name is ASCII-safe for the header.
        // "/", "\" and "%" are not allowed in a download name (an employee ID like "BM/001" would break it).
        $name = str_replace(['/', '\\', '%'], '-', 'Leave form - '.$leave->user->label().' - '.$leave->start_date->format('d M Y').'.pdf');
        $disposition = \Symfony\Component\HttpFoundation\HeaderUtils::makeDisposition(
            $request->boolean('download') ? 'attachment' : 'inline', $name, \Illuminate\Support\Str::ascii($name) ?: 'leave-form.pdf');

        return response(\App\Support\LeaveFormPdf::make($leave), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition,
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function show(Request $request, Leave $leave, LeaveService $service)
    {
        $user = $request->user();
        $this->allow($request, $leave);
        $leave->loadMissing('user.department', 'approver', 'keyHolder');
        ActivityLogger::access('leave_form', $leave->id, 'viewed');

        $approvals = app(\App\Services\LeaveApprovalService::class);
        $step = $approvals->currentStep($leave);
        // In the email flow the buttons sign the waiting step; the HOD who signed cannot sign Management too (R28: unless they are Management).
        $canDecide = $leave->status === 'pending' && (int) $leave->user_id !== (int) $user->id
            && ($step ? $approvals->canSignInApp($leave, $user, $step) && ! ($step === 'management' && strcasecmp((string) $user->email, (string) $leave->hod_email) === 0 && ! $approvals->isManagement($user->email))
                : $user->can('manage-employees'));

        return view('leaves.form', [
            'leave' => $leave,
            'typeLabels' => LeaveType::labels(),
            'balance' => $service->balance($leave->user, (int) $leave->start_date->year),
            'canDecide' => $canDecide,
            // Email approval (R15): which step waits, and whether HR may resend it (not for their own leave).
            'approvalStep' => $step,
            'isManagement' => $approvals->isManagement($user->email), // R27: their approval is the final one
            'approvalWaiting' => $step ? \App\Models\LeaveApprovalToken::where(['leave_id' => $leave->id, 'step' => $step, 'state' => 'open'])->pluck('email')->all() : [],
            'canResend' => $user->can('manage-employees') && $leave->status === 'pending' && (int) $leave->user_id !== (int) $user->id,
            'canDelete' => $user->hasRole('Super Admin'),
            'canApproveDirectly' => $canDecide && $approvals->canApproveDirectly($leave, $user),
            'canCancel' => $user->can('manage-employees') && in_array($leave->status, ['pending', 'approved'], true)
                && ! ($leave->status === 'approved' && (int) $leave->user_id === (int) $user->id),
        ]);
    }

    public function signature(Request $request, Leave $leave, string $who)
    {
        $this->allow($request, $leave);
        $path = $leave->signaturePath($who);
        abort_unless($path && Storage::disk(LeaveService::PROOF_DISK)->exists($path), 404);

        return Storage::disk(LeaveService::PROOF_DISK)->response($path, $who.'-signature.png', [
            'Content-Type' => 'image/png',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ], 'inline');
    }

    private function allow(Request $request, Leave $leave): void
    {
        $user = $request->user();
        abort_unless((int) $leave->user_id === (int) $user->id || $user->can('manage-employees')
            || app(\App\Services\LeaveApprovalService::class)->canSignInApp($leave, $user), 403); // the waiting step's approver may open it to sign
    }
}
