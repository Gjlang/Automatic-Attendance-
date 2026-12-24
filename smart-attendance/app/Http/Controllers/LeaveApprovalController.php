<?php

namespace App\Http\Controllers;

use App\Services\LeaveApprovalService;
use App\Services\LeaveService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The no-login "Review and sign" page from the HOD / MANAGEMENT APPROVAL emails (LeaveApprovalService). Mobile first,
 * no menu, no link into the app. Opening it (GET) changes nothing, so mail scanners that open links cannot decide.
 * The POST needs the page's CSRF token and the same valid signed link.
 */
class LeaveApprovalController extends Controller
{
    public function show(Request $request, string $token, LeaveApprovalService $approvals)
    {
        $t = $request->hasValidRelativeSignature() ? $approvals->find($token) : null;
        $problem = $t ? $approvals->problem($t) : 'This link is not valid or has expired (links work for '.LeaveApprovalService::LINK_DAYS.' days). Please ask HR to resend the email.';
        $leave = $t?->leave;
        $open = $leave && ! $problem;

        return response()->view('leaves.approval', [
            'problem' => self::done($token) ? null : $problem,
            'done' => self::done($token),
            'leave' => $open ? $leave : null,
            'stepLabel' => $t ? LeaveApprovalService::STEPS[$approvals->isManagement($t->email) ? 'management' : $t->step]['label'] : null,
            'email' => $t?->email,
            'summary' => $open ? $approvals->summary($leave) : [],
            'hodSignature' => $open && $t->step === 'management' ? LeaveApprovalService::signatureDataUrl($leave->hod_signature) : null,
        ])->header('Cache-Control', 'no-store')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function decide(Request $request, string $token, LeaveApprovalService $approvals)
    {
        $t = $request->hasValidRelativeSignature() ? $approvals->find($token) : null;
        $data = $request->validate([
            'decision' => ['required', 'in:approve,reject'],
            'comment' => ['nullable', 'string', 'max:500'],
            // "sign", not "signature": the signed link's own ?signature= would fill a field of that name.
            'sign' => ['nullable', 'string', 'starts_with:data:image/png;base64', 'max:'.(int) (LeaveService::SIGNATURE_MAX_BYTES * 1.4)],
        ]);
        if (! $t) {
            return redirect()->to($request->fullUrl()); // the page explains: not valid or expired
        }
        try {
            $message = $approvals->decide($t, $data['decision'], $data['sign'] ?? null, $data['comment'] ?? null);
        } catch (ValidationException $e) {
            return redirect()->to($request->fullUrl())->withErrors($e->errors())->withInput($request->except('sign'));
        }

        return redirect()->to($request->fullUrl())->with('leave_approval_done', [hash('sha256', $token), $message]);
    }

    /** The thank-you message, only on the page of the link that was just used (never an app message). */
    private static function done(string $token): ?string
    {
        [$hash, $message] = (array) session('leave_approval_done') + [null, null];

        return $hash === hash('sha256', $token) ? $message : null;
    }
}
