<?php

namespace App\Notifications;

use App\Models\Loan;
use App\Models\Setting;
use App\Services\LoanService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\URL;

/**
 * Every asset-loan email (queued, after commit) + in-app notification. $kind: submitted (to the approval-email
 * recipients, users or plain addresses), received, approved, rejected, returned, due_tomorrow, due_soon, due_today,
 * overdue, return_declined (to borrower), digest (overdue list, to approvers), return_requested (to the same
 * recipients as "submitted": the borrower says an item is back, an approver confirms).
 *
 * Queued jobs made by older versions must still run: every property has a default (never read uninitialised).
 */
class LoanUpdate extends Notification implements ShouldQueue
{
    use Queueable;

    public const KINDS = ['submitted', 'received', 'approved', 'rejected', 'returned', 'due_tomorrow', 'due_soon', 'due_today', 'overdue', 'digest',
        'return_requested', 'return_declined'];

    /** Rows shown in the stock table of the "submitted" email; the rest is a "+N more" line. */
    public const STOCK_ROWS = 100;

    /** Kinds that are only true while the loan still has this status (checked again when the queue sends them). */
    private const STILL = ['approved' => 'approved', 'rejected' => 'rejected', 'due_tomorrow' => 'approved',
        'due_soon' => 'approved', 'due_today' => 'approved', 'overdue' => 'approved', 'return_requested' => 'approved'];

    public string $kind = '';

    public ?Collection $loans = null;

    /** No longer used (stock is read when the email is sent); kept so jobs queued by older versions unserialize. */
    public array $stock = [];

    public function __construct(string $kind = '', ?Collection $loans = null, array $stock = [])
    {
        $this->kind = $kind;
        $this->loans = $loans ?? new Collection;
        $this->stock = $stock;
        $this->afterCommit();
    }

    /** A plain address (Notification::route) has no inbox in the app: mail only. */
    public function via(object $notifiable): array
    {
        return $notifiable instanceof AnonymousNotifiable ? ['mail'] : ['database', 'mail'];
    }

    /**
     * Runs per channel when the notification is really sent (in the queue worker, possibly a minute later).
     * Mail obeys the loan_emails_enabled switch; in-app notices always go. A decision or reminder only goes out about
     * the items still in that state: nothing is sent about a loan cancelled or returned in the meantime.
     */
    public function shouldSend(object $notifiable, string $channel): bool
    {
        $this->loans ??= new Collection;
        if (! in_array($this->kind, self::KINDS, true)) {
            return false;
        }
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
        $this->loans ??= new Collection;
        [$subject, $intro] = $this->text();
        $greeting = $notifiable instanceof AnonymousNotifiable ? 'Hello,' : 'Hello '.$notifiable->label().',';
        $message = (new MailMessage)->subject(config('app.name').': '.$subject);

        if ($this->kind === 'submitted') {
            return $message->markdown('mail.loan-request', $this->approvalData($greeting, $intro) + [
                'decideUrl' => $this->decideUrl($notifiable instanceof AnonymousNotifiable ? $notifiable->routeNotificationFor('mail') : $notifiable->email),
            ]);
        }

        $toApprover = in_array($this->kind, ['digest', 'return_requested'], true);
        $confirmUrl = $this->kind === 'return_requested'
            ? $this->returnUrl($notifiable instanceof AnonymousNotifiable ? $notifiable->routeNotificationFor('mail') : $notifiable->email)
            : null;

        return $message->markdown('mail.loans', [
            'greeting' => $greeting,
            'intro' => $intro,
            'loans' => $this->loans,
            'showBorrower' => $toApprover,
            'details' => in_array($this->kind, ['received', 'approved'], true),
            'reason' => $this->kind === 'rejected' ? $this->loans->first()?->loanRequest?->rejection_reason : null,
            'actionText' => match (true) {
                $confirmUrl !== null => 'Confirm or decline the return (no login needed)',
                $toApprover => 'Open Assets & Loans',
                default => 'My loans',
            },
            'url' => $confirmUrl ?? ($toApprover ? route('admin.assets-loans', [], true).($this->kind === 'digest' ? '#overdue' : '') : route('loans.mine')),
            'pageUrl' => $confirmUrl ? route('admin.assets-loans', [], true) : null,
        ]);
    }

    public function toArray(object $notifiable): array
    {
        return ['kind' => $this->kind, 'message' => $this->text()[0], 'loan_ids' => ($this->loans ?? new Collection)->modelKeys()];
    }

    /** The approver email: request details, the full stock table read now (one query set), the signed review link. */
    private function approvalData(string $greeting, string $intro): array
    {
        $this->loans->loadMissing('asset.category', 'user.department', 'loanRequest');
        $request = $this->loans->first()?->loanRequest;
        $stock = $request ? app(LoanService::class)->stockTable(null, null, $request) : collect();

        return [
            'greeting' => $greeting,
            'intro' => $intro,
            'request' => $request,
            'loans' => $this->loans,
            'first' => $this->loans->first(),
            'stock' => $stock->take(self::STOCK_ROWS),
            'more' => max(0, $stock->count() - self::STOCK_ROWS),
            'problem' => LoanService::stockHasProblem($stock->map(fn ($r) => ['free_after' => $r['after'], 'unavailable' => $r['unavailable']])->all()),
            'unavailable' => $stock->pluck('unavailable')->flatten()->all(),
            'url' => $this->reviewUrl(),
            'pageUrl' => route('admin.assets-loans', [], true),
        ];
    }

    /**
     * Signed, expiring link to the request's review page (loan_review_link_days). Signed over the path only, so it
     * does not depend on the host. The page still needs login + approve-loans: the signature alone opens nothing.
     */
    private function reviewUrl(): string
    {
        $requestId = $this->loans->first()?->loan_request_id;
        if (! $requestId) {
            return route('admin.assets-loans').'#pending';
        }
        $days = max(1, (int) Setting::get('loan_review_link_days'));

        return url(URL::temporarySignedRoute('admin.loan-requests.show', now()->addDays($days), ['loanRequest' => $requestId], absolute: false));
    }

    /** Personal no-login link (EmailDecisionController) for this recipient, or null when that switch is off. */
    private function decideUrl(?string $email): ?string
    {
        $requestId = $this->loans->first()?->loan_request_id;
        if (! $requestId || ! $email || ! Setting::get('loan_email_approval_enabled')) {
            return null;
        }
        $days = max(1, (int) Setting::get('loan_review_link_days'));

        return url(URL::temporarySignedRoute('loan-requests.email-decision', now()->addDays($days),
            ['loanRequest' => $requestId, 'email' => strtolower($email)], absolute: false));
    }

    /** Personal no-login link to confirm a reported return (same switch, expiry and address rules as decideUrl). */
    private function returnUrl(?string $email): ?string
    {
        $loanId = $this->loans->first()?->id;
        if (! $loanId || ! $email || ! Setting::get('loan_email_approval_enabled')) {
            return null;
        }
        $days = max(1, (int) Setting::get('loan_review_link_days'));

        return url(URL::temporarySignedRoute('loans.email-return', now()->addDays($days),
            ['loan' => $loanId, 'email' => strtolower($email)], absolute: false));
    }

    private function text(): array
    {
        $first = ($this->loans ?? new Collection)->first();
        $borrower = $first?->user?->label();

        return match ($this->kind) {
            'submitted' => ["New borrow request from {$borrower}", "{$borrower} asked to borrow these items. Please approve or reject the request."],
            'received' => ['Borrow request received, waiting for approval', 'We received your borrow request. It is waiting for approval; you will get an email when it is approved or rejected.'],
            'approved' => ['Borrow request approved', 'Your borrow request was approved. You can collect these items on Date Out.'],
            'rejected' => ['Borrow request rejected', 'Sorry, your borrow request was rejected. Contact your approver if you have questions.'],
            'returned' => ['Return confirmed', 'Thank you. We recorded this return.'.($first?->isLate() ? " It was {$first->daysLate()} day(s) late." : '')],
            'due_tomorrow' => ['Reminder: return due tomorrow', 'Please return this item tomorrow.'],
            'due_soon' => ['Reminder: return due on '.$first?->expected_return?->format('d M Y'), 'Please return this item by '.$first?->expected_return?->format('d M Y').'.'],
            'due_today' => ['Reminder: return due today', 'Please return this item today.'],
            'overdue' => ['Overdue: please return '.$first?->asset?->code, "This item is {$first?->daysLate()} day(s) late. Please return it as soon as possible."],
            'digest' => ['Overdue items ('.$this->loans->count().')', 'These items are overdue and not returned yet.'],
            'return_requested' => ["Please confirm a return from {$borrower}", "{$borrower} says this item is back. Please check it and confirm the return (or decline if it is not back)."],
            'return_declined' => ['Return not confirmed: '.$first?->asset?->code, 'The approver could not confirm this return, so the item is still on loan to you. Please hand it back or contact the approver.'],
            default => ['Asset loan update', ''],
        };
    }
}
