<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Every asset-loan email (queued) + in-app notification. $kind: submitted (to approvers), received, approved,
 * rejected, returned, due_tomorrow, due_today, overdue (to borrower), digest (overdue list, to approvers).
 */
class LoanUpdate extends Notification implements ShouldQueue
{
    use Queueable;

    public const KINDS = ['submitted', 'received', 'approved', 'rejected', 'returned', 'due_tomorrow', 'due_today', 'overdue', 'digest'];

    public function __construct(public string $kind, public Collection $loans) {}

    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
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
                'actionText' => match ($this->kind) {
                    'submitted' => 'Review request',
                    'digest' => 'Open asset dashboard',
                    default => 'My loans',
                },
                'url' => match ($this->kind) {
                    'submitted' => route('admin.loan-requests.index'),
                    'digest' => route('admin.asset-dashboard'),
                    default => route('loans.mine'),
                },
            ]);
    }

    public function toArray(object $notifiable): array
    {
        return ['kind' => $this->kind, 'message' => $this->text()[0], 'loan_ids' => $this->loans->modelKeys()];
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
            'due_today' => ['Reminder: return due today', 'Please return this item today.'],
            'overdue' => ['Overdue: please return '.$first?->asset?->code, "This item is {$first?->daysLate()} day(s) late. Please return it as soon as possible."],
            'digest' => ['Overdue items ('.$this->loans->count().')', 'These items are overdue and not returned yet.'],
        };
    }
}
