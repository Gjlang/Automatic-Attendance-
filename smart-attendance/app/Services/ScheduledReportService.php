<?php

namespace App\Services;

use App\Mail\DailyAttendanceMail;
use App\Mail\LeaveMonitorMail;
use App\Models\MailDelivery;
use App\Models\ReportRun;
use App\Models\Setting;
use App\Support\WorkingDays;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;

/**
 * The two scheduled report emails, run by cPanel cron (there is no schedule:run on the server):
 *   weekly_leave      Monday 09:00   leave monitor (reports:weekly-leave)
 *   daily_attendance  Mon-Fri 09:10  attendance Excel (reports:daily-attendance); skipped on whole-company holidays
 * One report_runs row per report per day makes a second cron firing a no-op; --force sends again. Mail goes
 * through the queue (the existing queue:work cron, its tries and back-off). Recipients and times are settings.
 */
class ScheduledReportService
{
    public const TYPES = [
        'weekly_leave' => ['label' => 'Weekly leave monitor', 'recipients' => 'report_weekly_recipients', 'time' => 'report_weekly_time',
            'days' => [1], 'command' => 'reports:weekly-leave', 'cron' => '0 9 * * 1'],
        'daily_attendance' => ['label' => 'Weekday attendance Excel', 'recipients' => 'report_daily_recipients', 'time' => 'report_daily_time',
            'days' => [1, 2, 3, 4, 5], 'command' => 'reports:daily-attendance', 'cron' => '10 9 * * 1-5'],
    ];

    /** Minutes after the scheduled time before a missing run shows as a red warning. */
    public const GRACE_MINUTES = 20;

    public function __construct(private LeaveMonitorService $monitor, private AttendanceExcelService $excel, private DashboardService $dashboard) {}

    /** Every address in the setting, lower case, no repeats (invalid ones are kept so the delivery log shows them). */
    public static function recipients(string $type): array
    {
        return LoanService::emailList(Setting::get(self::TYPES[$type]['recipients']));
    }

    /** The report's mailable (content from content()). */
    public static function mail(string $type, array $content): DailyAttendanceMail|LeaveMonitorMail
    {
        return $type === 'weekly_leave' ? new LeaveMonitorMail($content) : new DailyAttendanceMail($content);
    }

    /**
     * Runs one report for today.
     *
     * @return array{status: string, message: string, recipients: list<string>, content?: array}
     */
    public function run(string $type, bool $force = false, bool $dryRun = false): array
    {
        $today = today();
        $to = self::recipients($type);
        $skip = match (true) {
            $type === 'daily_attendance' && $today->isWeekend() => 'weekend',
            $type === 'daily_attendance' && WorkingDays::companyHoliday($today) => 'public holiday / company closed day',
            default => null,
        };
        if ($dryRun) {
            $content = $skip ? null : $this->content($type);

            return ['status' => 'dry-run', 'recipients' => $to, 'content' => $content,
                'message' => $skip ? "Would skip today ({$skip})." : 'Would send to '.(implode(', ', $to) ?: 'NOBODY (no recipients set)').'.'];
        }

        $run = $this->claim($type, $today, $force);
        if (! $run) {
            return ['status' => 'already', 'recipients' => $to, 'message' => 'Already done today; nothing sent. Use --force to send again.'];
        }
        try {
            if ($skip) {
                $run->update(['status' => 'skipped', 'detail' => "Skipped: {$skip}", 'recipients' => null, 'sent_at' => null]);

                return ['status' => 'skipped', 'recipients' => [], 'message' => "Skipped: {$skip}."];
            }
            if (! $to) {
                throw new \RuntimeException('No recipients are set (Admin > Leave > Reports).');
            }
            $content = $this->content($type);
            // One message per recipient (each its own queued job and delivery-log row): a rejected or bad address
            // never stops the others, and nobody sees the other recipients' addresses.
            $rows = collect($to)->map(fn ($email) => MailDelivery::queue($type, $run->id, $email, self::mail($type, $content)));
            $queued = $rows->where('status', '!=', 'failed')->pluck('email');
            if ($queued->isEmpty()) {
                throw new \RuntimeException('No email could be queued: '.$rows->map(fn ($r) => "{$r->email}: {$r->error}")->implode('; '));
            }
            $run->update(['status' => 'sent', 'recipients' => $queued->implode(', '), 'sent_at' => now(), 'detail' => $content['summary'] ?? null]);
            $bad = $rows->where('status', 'failed');

            return ['status' => 'sent', 'recipients' => $to, 'message' => 'Queued '.$queued->count().' separate email(s): '.$queued->implode(', ').'.'
                .($bad->isNotEmpty() ? ' NOT queued: '.$bad->map(fn ($r) => "{$r->email} ({$r->error})")->implode(', ').'.' : '')
                .' The Delivery log shows when each one is really sent.'];
        } catch (\Throwable $e) {
            $run->update(['status' => 'failed', 'detail' => substr($e->getMessage(), 0, 500)]);
            report($e);

            return ['status' => 'failed', 'recipients' => $to, 'message' => 'Failed: '.$e->getMessage()];
        }
    }

    /** The email content (also shown by --dry-run). */
    public function content(string $type): array
    {
        return $type === 'weekly_leave' ? $this->monitor->build(today()) : $this->daily();
    }

    /**
     * The day's row, claimed for this run, or null when it is already done (sent / skipped) or another run of the
     * same day is busy. The unique index decides between two cron firings at the same moment (no UPSERT on SQLite 3.7).
     */
    private function claim(string $type, Carbon $day, bool $force): ?ReportRun
    {
        try {
            return ReportRun::create(['report_type' => $type, 'run_date' => $day->toDateString(), 'status' => 'running']);
        } catch (QueryException) {
            $run = ReportRun::where('report_type', $type)->whereDate('run_date', $day)->first();
            $busy = $run && $run->status === 'running' && $run->updated_at?->gt(now()->subMinutes(15));
            if (! $run || $busy || (! $force && in_array($run->status, ['sent', 'skipped'], true))) {
                return null;
            }
            $run->update(['status' => 'running', 'detail' => $force ? 'Sent again (--force)' : 'Retry after failure']);

            return $run;
        }
    }

    /** 09:10 email: the month Excel (as the Excel button) + who has checked in so far. */
    private function daily(): array
    {
        $month = today()->startOfMonth();
        $report = $this->excel->month([], $month, false);
        $ids = array_flip($report['user_ids']); // same people as the attached Excel
        $rows = $this->dashboard->rows(today(), today(), [])->filter(fn ($r) => isset($ids[$r['user_id']]));
        $in = DashboardService::arrivalOrder($rows->whereNotNull('check_in_at'));
        $notIn = $rows->where('status', 'not_checked_in')->sortBy('name');
        $leave = $rows->whereIn('status', ['on_leave', 'authorized_absence'])->sortBy('name');
        $at = now()->format('H:i');
        $bytes = \Maatwebsite\Excel\Facades\Excel::raw(new $report['sheet']($report), \Maatwebsite\Excel\Excel::XLSX);

        return [
            'date' => today()->format('l, d F Y'),
            'at' => $at,
            // Emails name people "ID - Name" (R23).
            'in' => $in->map(fn ($r) => ['name' => \App\Models\User::labelOf($r['employee_id'] ?? null, $r['name']), 'time' => $r['check_in'], 'late' => $r['late_minutes']])->values()->all(),
            'not_in' => $notIn->map(fn ($r) => \App\Models\User::labelOf($r['employee_id'] ?? null, $r['name']))->values()->all(),
            'leave' => $leave->map(fn ($r) => \App\Models\User::labelOf($r['employee_id'] ?? null, $r['name']))->values()->all(),
            'counts' => ['Checked in' => $in->count(), 'Not checked in yet' => $notIn->count(), 'On leave' => $leave->count(), 'Employees' => $rows->count()],
            'filename' => $report['filename'].'.xlsx',
            'attachment' => base64_encode($bytes), // text, so the queued job payload stays valid JSON
            'summary' => "{$in->count()} checked in, {$notIn->count()} not yet, {$leave->count()} on leave at {$at}",
        ];
    }

    // ---------- status for Admin > Leave > Reports ----------

    /** @return array{last: ?ReportRun, next: Carbon, expected: Carbon, missing: bool, failed: bool} */
    public function status(string $type, ?Carbon $now = null): array
    {
        $now = ($now ?? now())->copy();
        $def = self::TYPES[$type];
        [$h, $m] = array_map('intval', explode(':', (string) Setting::get($def['time'])));
        $slot = fn (Carbon $d) => $d->copy()->setTime($h, $m);
        // Last time it should have run (with grace), then the next time it will.
        $expected = $slot($now);
        while (! in_array($expected->isoWeekday(), $def['days'], true) || $expected->copy()->addMinutes(self::GRACE_MINUTES)->gt($now)) {
            $expected = $slot($expected->subDay());
        }
        $next = $slot($now);
        while (! in_array($next->isoWeekday(), $def['days'], true) || $next->lte($now)) {
            $next = $slot($next->addDay());
        }
        $row = ReportRun::where('report_type', $type)->whereDate('run_date', $expected)->first();

        return [
            'last' => ReportRun::where('report_type', $type)->orderByDesc('run_date')->first(),
            'expected' => $expected,
            'next' => $next,
            'missing' => ! $row || $row->status === 'running',
            'failed' => $row?->status === 'failed',
        ];
    }
}
