{{-- R15 status timeline of the leave form (never printed): Submitted, HOD, Management, and HR's "Resend email". --}}
@php
    $at = fn ($d) => $d?->format('D d M Y, H:i');
    $waiting = fn (string $step) => $approvalStep === $step
        ? 'Waiting'.($approvalWaiting ? ': email sent to '.implode(', ', $approvalWaiting) : '')
        : null;
    $steps = [['Submitted', $leave->user->label().', '.$at($leave->created_at), 'done']];
    $steps[] = ['HOD', match (true) {
        $leave->hod_decided_at !== null => ucfirst($leave->hod_decision).' by '.$leave->hod_name.', '.$at($leave->hod_decided_at),
        $approvalStep === 'management' => 'Skipped (no HOD other than the applicant)',
        default => $waiting('hod'),
    }, $leave->hod_decision];
    $steps[] = ['Management', match (true) {
        $leave->mgmt_decided_at !== null => ucfirst($leave->mgmt_decision).' by '.$leave->mgmt_name.', '.$at($leave->mgmt_decided_at),
        default => $waiting('management'),
    }, $leave->mgmt_decision];
    if (in_array($leave->status, ['approved', 'rejected'], true) && ! $leave->mgmt_decided_at && $leave->hod_decision !== 'rejected') {
        $steps[] = ['HR (in the app)', ucfirst($leave->status).' by '.($leave->approver?->name ?? 'HR').', '.$at($leave->decided_at), $leave->status];
    } elseif ($leave->status === 'cancelled') {
        $steps[] = ['Cancelled', $at($leave->updated_at), 'rejected'];
    }
@endphp
<section class="print:hidden max-w-3xl mx-auto px-4 pb-4" data-testid="leave-timeline">
    <div class="bg-white shadow rounded-xl p-5 text-sm space-y-3">
        <h2 class="font-semibold">Status</h2>
        <ol class="space-y-2">
            @foreach ($steps as [$label, $text, $state])
                <li class="flex gap-3">
                    <span class="mt-1 w-3 h-3 rounded-full shrink-0 {{ ['done' => 'bg-indigo-600', 'approved' => 'bg-green-600', 'rejected' => 'bg-red-600'][$state] ?? 'bg-gray-300' }}"></span>
                    <span><span class="font-medium">{{ $label }}:</span> {{ $text ?? '-' }}</span>
                </li>
            @endforeach
        </ol>
        @if ($canResend)
            <form method="POST" action="{{ route('admin.leaves.resend-approval', $leave) }}" class="flex flex-wrap gap-2 pt-2 border-t" data-testid="resend-approval">
                @csrf
                <input name="reason" required minlength="3" maxlength="500" placeholder="Reason to resend the approval email" class="flex-1 min-w-48 rounded-lg border-gray-300 text-sm" aria-label="Reason to resend">
                <button class="px-4 py-2 rounded-lg border border-indigo-600 text-indigo-700">Resend email</button>
            </form>
            <p class="text-xs text-gray-500">Sends the {{ $approvalStep === 'management' ? 'MANAGEMENT' : 'HOD' }} APPROVAL email again with new links; links in earlier emails stop working.</p>
        @endif
    </div>
</section>
