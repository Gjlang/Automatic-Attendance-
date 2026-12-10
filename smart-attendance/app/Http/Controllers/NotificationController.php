<?php

namespace App\Http\Controllers;

use App\Notifications\AppealDecided;
use App\Notifications\AttendanceNeedsReview;
use App\Notifications\CorrectionDecided;
use App\Notifications\LeaveUpdate;
use App\Notifications\LoanUpdate;
use App\Notifications\SystemAlert;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;

/** In-app inbox: the latest notifications of every kind. Opening it marks them read. */
class NotificationController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $notifications = $user->notifications()->latest()->limit(50)->get();
        $items = $notifications->map(fn (DatabaseNotification $n) => ['unread' => $n->read_at === null, 'at' => $n->created_at] + $this->present($n));
        $user->unreadNotifications()->update(['read_at' => now()]);

        return view('notifications.index', ['items' => $items]);
    }

    /** @return array{text: string, url: ?string} Plain text and a link; old rows of any shape still render. */
    private function present(DatabaseNotification $n): array
    {
        $d = $n->data;

        return match ($n->type) {
            AppealDecided::class => [
                'text' => sprintf('Your appeal for the %s at %s on %s was %s.', $d['scan'] ?? 'scan', $d['time'] ?? '', $d['work_date'] ?? '', $d['status'] ?? 'decided')
                    .(empty($d['decision_reason']) ? '' : ' HR comment: '.$d['decision_reason']),
                'url' => route('attendance.mine', ['month' => substr((string) ($d['work_date'] ?? ''), 0, 7) ?: null]),
            ],
            CorrectionDecided::class => [
                'text' => sprintf('Your correction request for %s was %s.', $d['work_date'] ?? 'a day', $d['status'] ?? 'decided')
                    .(empty($d['decision_reason']) ? '' : ' HR comment: '.$d['decision_reason']),
                'url' => route('corrections.index'),
            ],
            LeaveUpdate::class => [
                'text' => $d['message'] ?? 'Leave update',
                'url' => ! empty($d['leave_id']) ? route('leaves.form', $d['leave_id'])
                    : (($d['kind'] ?? '') === 'leave_submitted' ? route('admin.leaves.index') : route('leaves.mine')),
            ],
            LoanUpdate::class => [
                'text' => $d['message'] ?? 'Loan update',
                'url' => in_array($d['kind'] ?? '', ['submitted', 'digest'], true) ? route('admin.assets-loans') : route('loans.mine'),
            ],
            AttendanceNeedsReview::class => ['text' => $d['title'] ?? 'Scans need review', 'url' => $d['url'] ?? route('admin.review.index')],
            SystemAlert::class => ['text' => trim(($d['title'] ?? 'System alert').'. '.($d['body'] ?? ''), '. '), 'url' => null],
            default => ['text' => $d['message'] ?? $d['title'] ?? 'Notification', 'url' => null],
        };
    }
}
