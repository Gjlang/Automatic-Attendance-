<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MailDelivery;
use App\Models\ReportRun;
use App\Models\Setting;
use App\Services\ActivityLogger;
use App\Services\LoanService;
use App\Services\ScheduledReportService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Admin > Leave > Reports: who gets the two scheduled emails and when, whether they ran, and Send now. */
class LeaveReportController extends Controller
{
    public function index(Request $request, ScheduledReportService $reports)
    {
        abort_unless($request->user()->can('manage-employees'), 403);
        $types = [];
        foreach (ScheduledReportService::TYPES as $type => $def) {
            $types[$type] = $def + $reports->status($type) + [
                'to' => Setting::get($def['recipients']),
                'at' => Setting::get($def['time']),
                'history' => ReportRun::where('report_type', $type)->orderByDesc('run_date')->limit(10)->get(),
            ];
        }

        return view('admin.leave-board.reports', [
            'tab' => 'reports', 'types' => $types, 'lowDays' => Setting::get('leave_low_balance_days'),
            'canSend' => $request->user()->hasRole('Super Admin'),
            // Per run, per recipient: queued / sent / retrying / failed with the mail server's error text.
            'deliveries' => MailDelivery::orderByDesc('id')->limit(60)->get(),
            'runs' => ReportRun::whereIn('id', MailDelivery::whereIn('kind', array_keys(ScheduledReportService::TYPES))
                ->orderByDesc('id')->limit(60)->pluck('ref_id')->filter())->get()->keyBy('id'),
            'php' => '/opt/cpanel/ea-php82/root/usr/bin/php', 'root' => '/home/bluedale2/smart-attendance',
        ]);
    }

    public function save(Request $request)
    {
        abort_unless($request->user()->can('manage-employees'), 403);
        $emails = function (string $attribute, mixed $value, \Closure $fail) {
            $bad = array_filter(LoanService::emailList($value), fn ($e) => ! filter_var($e, FILTER_VALIDATE_EMAIL));
            $bad ? $fail('These are not valid email addresses: '.implode(', ', $bad).'.') : null;
        };
        $data = $request->validate([
            'report_weekly_recipients' => ['nullable', 'string', 'max:1000', $emails],
            'report_daily_recipients' => ['nullable', 'string', 'max:1000', $emails],
            'report_weekly_time' => ['required', 'date_format:H:i'],
            'report_daily_time' => ['required', 'date_format:H:i'],
            'leave_low_balance_days' => ['required', 'integer', 'min:0', 'max:60'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);
        $reason = $data['reason'];
        unset($data['reason']);
        $data['leave_low_balance_days'] = (int) $data['leave_low_balance_days'];
        foreach (['report_weekly_recipients', 'report_daily_recipients'] as $k) {
            $data[$k] = implode(', ', LoanService::emailList($data[$k] ?? '')) ?: null;
        }
        $old = $new = [];
        foreach ($data as $key => $value) {
            if (Setting::get($key) != $value) {
                $old[$key] = Setting::get($key);
                $new[$key] = $value;
                Setting::put($key, $value, $request->user()->id);
            }
        }
        if ($new) {
            ActivityLogger::audit('settings.updated', null, $old, $new, $reason);
        }

        return back()->with('status', $new ? 'Report settings saved. If you changed a time, change its cPanel cron line too.' : 'Nothing changed.');
    }

    /** Super Admin only: send one report now (again, if it already went today). */
    public function send(Request $request, ScheduledReportService $reports)
    {
        abort_unless($request->user()->hasRole('Super Admin'), 403);
        $data = $request->validate(['type' => ['required', Rule::in(array_keys(ScheduledReportService::TYPES))]]);
        $result = $reports->run($data['type'], true);
        ActivityLogger::audit('report.sent_now', null, null, ['type' => $data['type'], 'status' => $result['status']]);

        return $result['status'] === 'failed' ? back()->withErrors(['report' => $result['message']]) : back()->with('status', $result['message']);
    }

    /**
     * Super Admin only: today's report to ONE address, sent at once (not queued), so the mail server's answer shows
     * here straight away. Not counted as the day's run; logged in the Delivery log as "Test".
     */
    public function test(Request $request, ScheduledReportService $reports)
    {
        abort_unless($request->user()->hasRole('Super Admin'), 403);
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(ScheduledReportService::TYPES))],
            'email' => ['required', 'email', 'max:255'],
        ]);
        $email = strtolower(trim($data['email']));
        $row = MailDelivery::create(['kind' => $data['type'], 'email' => $email, 'status' => 'queued', 'note' => 'Test']);
        $mail = ScheduledReportService::mail($data['type'], $reports->content($data['type']));
        $mail->deliveryId = $row->id;
        try {
            $mail->to($email)->send(app('mail.manager')->mailer()); // TracksDelivery marks it sent
        } catch (\Throwable $e) {
            MailDelivery::mark($row->id, 'failed', $e->getMessage());
            ActivityLogger::audit('report.test_sent', null, null, ['type' => $data['type'], 'email' => $email, 'status' => 'failed']);

            return back()->withErrors(['report' => "The mail server did not accept the test email to {$email}: ".$e->getMessage()]);
        }
        ActivityLogger::audit('report.test_sent', null, null, ['type' => $data['type'], 'email' => $email, 'status' => 'sent']);

        return back()->with('status', "Test email handed to the mail server for {$email}. If it does not arrive in a few minutes, look in that mailbox's spam / junk folder, then see \"If an email does not arrive\" below.");
    }
}
