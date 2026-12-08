<?php

namespace App\Notifications;

use App\Models\Loan;
use App\Models\Setting;
use App\Services\LoanService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

/**
 * Every asset-loan email (queued) + in-app notification. $kind: submitted (to the approval-email recipients), received,
 * approved, rejected, returned, due_tomorrow, due_soon, due_today, overdue (to borrower), digest (overdue list, to approvers).
 * $stock: for "submitted", the stock snapshot taken when the request was made (LoanService::stock).
 */
class LoanUpdate extends Notification implements ShouldQueue
{
    use Queueable;

    public const KINDS = ['submitted', 'received', 'approved', 'rejected', 'returned', 'due_tomorrow', 'due_soon', 'due_today', 'overdue', 'digest'];

    /** Kinds that are only true while the loan still has this status (checked again when the queue sends them). */
    private const STILL = ['approved' => 'approved', 'rejected' => 'rejected', 'due_tomorrow' => 'approved',
        'due_soon' => 'approved', 'due_today' => 'approved', 'overdue' => 'approved'];

    public function __construct(public string $kind, public Collection $loans, public array $stock = []) {}

    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    /**
     * Runs per channel when the notification is really sent (in the queue worker, possibly a minute later).
     * Mail obeys the loan_emails_enabled switch; in-app notices always go. A decision or reminder only goes out about
     * the items still in that state: nothing is sent about a loan cancelled or returned in the meantime.
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        if ($channel === 'mail' && ! Setting::get('loan_emails_enabled')) {
            return false;
        }
        if (! isset(self::STILL[$this->kind])) {
            return true;
        }
        $this->loans = $this->loans->fresh(['asset.category', 'user', 'loanRequest'])
            ->filter(fn (Loan $l) => $l->status === self::STILL[$this->kind])->values();

        return $this->loans->isNotEmpty();
    }

    public function toMail(object $notifiable): MailMessage
    {
        [$subject, $intro] = $this->text();
        $forApprover = in_array($this->kind, ['submitted', 'digest'], true);

        return (new MailMessage)
            ->subject(config('app.name').': '.$subject)
            ->markdown('mail.loans', [
                'greeting' => 'Hello '.$notifiable->name.',',
                'intro' => $intro,
                'loans' => $this->loans,
                'showBorrower' => $forApprover,
                'details' => in_array($this->kind, ['received', 'approved'], true),
                'reason' => $this->kind === 'rejected' ? $this->loans->first()?->loanRequest?->rejection_reason : null,
                'stock' => $this->kind === 'submitted' ? $this->stock : [],
                'stockProblem' => $this->kind === 'submitted' && LoanService::stockHasProblem($this->stock),
                'actionText' => match ($this->kind) {
                    'submitted' => 'Review request',
                    'digest' => 'Open asset dashboard',
                    default => 'My loans',
                },
                'url' => match ($this->kind) {
                    'submitted' => $this->reviewUrl(),
                    'digest' => route('admin.asset-dashboard'),
                    default => route('loans.mine'),
                },
            ]);
    }

    public function toArray(object $notifiable): array
    {
        return ['kind' => $this->kind, 'message' => $this->text()[0], 'loan_ids' => $this->loans->modelKeys()];
    }

    /**
     * Signed, expiring link to the request's review page (loan_review_link_days). Signed over the path only, so it
     * does not depend on the host. The page still needs login + approve-loans: the signature alone opens nothing.
     */
    private function reviewUrl(): string
    {
        $requestId = $this->loans->first()?->loan_request_id;
        if (! $requestId) {
            return route('admin.loan-requests.index');
        }
        $days = max(1, (int) Setting::get('loan_review_link_days'));

        return url(URL::temporarySignedRoute('admin.loan-requests.show', now()->addDays($days), ['loanRequest' => $requestId], absolute: false));
    }

    private function text(): array
    {
        $first = $this->loans->first();
        $borrower = $first?->user?->name;

        return match ($this->kind) {
            'submitted' => ["New borrow request from {$borrower}", "{$borrower} asked to borrow these items. Please approve or reject the request."],
            'received' => ['Borrow request received', 'We received your borrow request. You will get an email when it is approved or rejected.'],
            'approved' => ['Borrow request approved', 'Your borrow request was approved. You can collect these items on Date Out.'],
            'rejected' => ['Borrow request rejected', 'Sorry, your borrow request was rejected. Contact your approver if you have questions.'],
            'returned' => ['Return confirmed', 'Thank you. We recorded this return.'.($first?->isLate() ? " It was {$first->daysLate()} day(s) late." : '')],
            'due_tomorrow' => ['Reminder: return due tomorrow', 'Please return this item tomorrow.'],
            'due_soon' => ['Reminder: return due on '.$first?->expected_return?->format('d M Y'), 'Please return this item by '.$first?->expected_return?->format('d M Y').'.'],
            'due_today' => ['Reminder: return due today', 'Please return this item today.'],
            'overdue' => ['Overdue: please return '.$first?->asset?->code, "This item is {$first?->daysLate()} day(s) late. Please return it as soon as possible."],
            'digest' => ['Overdue items ('.$this->loans->count().')', 'These items are overdue and not returned yet.'],
        };
    }
}
