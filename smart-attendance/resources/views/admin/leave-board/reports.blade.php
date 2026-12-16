<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">Report emails</h2>
    </x-slot>

    @php($field = 'rounded-lg border-gray-300 text-sm')
    <div class="py-6">
        <div class="max-w-4xl mx-auto sm:px-6 lg:px-8 space-y-4">
            @include('admin.leave-board._tabs')
            <x-flash />

            @foreach ($types as $type => $t)
                <section class="bg-white shadow rounded-xl p-4 space-y-2 text-sm" data-testid="report-{{ $type }}">
                    <h3 class="font-medium">{{ $t['label'] }}</h3>
                    @if ($t['missing'] || $t['failed'])
                        <p class="bg-red-100 text-red-800 rounded-lg p-2" role="alert" data-testid="report-missing">
                            @if ($t['failed'])
                                The run on {{ $t['expected']->format('D d M Y, H:i') }} FAILED. Check the deploy log and the queue, then use Send now.
                            @else
                                No run on {{ $t['expected']->format('D d M Y, H:i') }}: the email was not sent. Check the cPanel cron line below.
                            @endif
                        </p>
                    @endif
                    <dl class="grid grid-cols-[9rem_1fr] gap-x-3 gap-y-1">
                        <dt class="text-gray-500">Last run</dt>
                        <dd>@if ($t['last']) {{ $t['last']->run_date->format('D d M Y') }}: <b>{{ $t['last']->status }}</b>{{ $t['last']->detail ? ' ('.$t['last']->detail.')' : '' }} @else never @endif</dd>
                        <dt class="text-gray-500">Next run</dt><dd>{{ $t['next']->format('D d M Y, H:i') }}</dd>
                        <dt class="text-gray-500">Sends to</dt><dd>{{ $t['to'] ?: 'nobody (set below)' }}</dd>
                        <dt class="text-gray-500">cPanel cron</dt>
                        <dd><code class="break-all text-xs">{{ $t['cron'] }} cd {{ $root }} &amp;&amp; {{ $php }} artisan {{ $t['command'] }} &gt;&gt; /home/bluedale2/deploy-log.txt 2&gt;&amp;1</code></dd>
                    </dl>
                    @if ($t['history']->count() > 1)
                        <details><summary class="cursor-pointer text-gray-600">Last 10 runs</summary>
                            <ul class="mt-1 text-gray-700">
                                @foreach ($t['history'] as $h)<li>{{ $h->run_date->format('D d M Y') }}: {{ $h->status }}{{ $h->recipients ? ' to '.$h->recipients : '' }}{{ $h->detail ? ' ('.$h->detail.')' : '' }}</li>@endforeach
                            </ul>
                        </details>
                    @endif
                    @if ($canSend)
                        <form method="POST" action="{{ route('admin.leave-reports.send') }}" data-confirm="Send the {{ strtolower($t['label']) }} now to {{ $t['to'] ?: 'nobody' }}?">
                            @csrf
                            <input type="hidden" name="type" value="{{ $type }}">
                            <button class="px-3 py-1.5 rounded-lg border border-indigo-600 text-indigo-700">Send now</button>
                        </form>
                    @endif
                </section>
            @endforeach

            @if ($canSend)
                <form method="POST" action="{{ route('admin.leave-reports.test') }}" class="bg-white shadow rounded-xl p-4 space-y-2 text-sm" data-testid="report-test">
                    @csrf
                    <h3 class="font-medium">Send test to one address</h3>
                    <p class="text-gray-600">Sends today's report to one address straight away (not through the queue), so you see the mail server's answer here. It does not count as the day's run.</p>
                    <div class="flex flex-wrap gap-2 items-end">
                        <select name="type" class="{{ $field }}" aria-label="Which report">
                            @foreach ($types as $type => $t)<option value="{{ $type }}">{{ $t['label'] }}</option>@endforeach
                        </select>
                        <input type="email" name="email" required placeholder="name@bluedale.com.my" value="{{ old('email') }}" class="flex-1 min-w-48 {{ $field }}" aria-label="Email address">
                        <button class="px-3 py-1.5 rounded-lg border border-indigo-600 text-indigo-700">Send test</button>
                    </div>
                </form>
            @endif

            <section class="bg-white shadow rounded-xl p-4 space-y-2 text-sm" data-testid="delivery-log">
                <h3 class="font-medium">Delivery log</h3>
                <p class="text-gray-600">One line per email per person (newest first). <b>Queued</b> = waiting for the every-minute queue job; <b>sent</b> = our mail server accepted it;
                    <b>retrying</b> = the mail server refused it once, the system tries again; <b>failed</b> = gave up (the error says why).</p>
                @php($kinds = ['weekly_leave' => 'Weekly leave', 'daily_attendance' => 'Attendance Excel', 'leave_hod' => 'HOD APPROVAL', 'leave_management' => 'MANAGEMENT APPROVAL'])
                @if ($deliveries->isEmpty())
                    <p class="text-gray-500">Nothing sent yet.</p>
                @else
                    <div class="overflow-x-auto">
                        <table class="min-w-full text-xs">
                            <thead class="text-left text-gray-500"><tr><th class="py-1 pe-2">Queued</th><th class="pe-2">Email</th><th class="pe-2">Run</th><th class="pe-2">To</th><th class="pe-2">Status</th><th class="pe-2">Sent / last try</th><th>Mail server error</th></tr></thead>
                            <tbody class="divide-y">
                                @foreach ($deliveries as $d)
                                    <tr class="align-top">
                                        <td class="py-1 pe-2 whitespace-nowrap">{{ $d->created_at?->format('d M H:i') }}</td>
                                        <td class="pe-2">{{ $kinds[$d->kind] ?? $d->kind }}</td>
                                        <td class="pe-2 whitespace-nowrap">{{ $d->note ?: (isset($runs[$d->ref_id]) ? $runs[$d->ref_id]->run_date->format('d M') : ($d->ref_id ? 'Leave #'.$d->ref_id : '')) }}</td>
                                        <td class="pe-2">{{ $d->email }}</td>
                                        <td class="pe-2 font-semibold {{ ['sent' => 'text-green-700', 'failed' => 'text-red-700', 'retrying' => 'text-amber-700'][$d->status] ?? 'text-gray-700' }}">{{ $d->status }}</td>
                                        <td class="pe-2 whitespace-nowrap">{{ ($d->sent_at ?? ($d->status !== 'queued' ? $d->updated_at : null))?->format('d M H:i') }}</td>
                                        <td class="break-all">{{ $d->error }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
                <details class="text-gray-700"><summary class="cursor-pointer">If an email does not arrive</summary>
                    <ul class="list-disc ms-5 mt-1 space-y-1">
                        <li>Status <b>sent</b> means our server (hr@bluedale.com.my) handed it on. Ask the person to look in Spam / Junk / Quarantine, and to add hr@bluedale.com.my to their contacts.</li>
                        <li>Look in the hr@bluedale.com.my inbox for a "Mail delivery failed" / "Undelivered" reply: it names the reason.</li>
                        <li>cPanel &gt; Email &gt; Track Delivery: search the address; it shows whether the server delivered, deferred or rejected it.</li>
                        <li>cPanel &gt; Email &gt; Email Deliverability: SPF and DKIM for bluedale.com.my must both show "Valid".</li>
                        <li>If bluedale.com.my mailboxes are hosted elsewhere (Google / Microsoft), cPanel &gt; Email Routing must be "Remote Mail Exchanger", otherwise mail to @bluedale.com.my stays on this server.</li>
                    </ul>
                </details>
            </section>

            <form method="POST" action="{{ route('admin.leave-reports.save') }}" class="bg-white shadow rounded-xl p-4 space-y-3 text-sm"
                  data-reason-prompt="Reason for changing the report settings (goes to the audit log):">
                @csrf
                <input type="hidden" name="reason" value="">
                <h3 class="font-medium">Settings</h3>
                <label class="block">Weekly leave monitor goes to (comma-separated)
                    <input name="report_weekly_recipients" value="{{ old('report_weekly_recipients', $types['weekly_leave']['to']) }}" class="mt-1 w-full {{ $field }}"></label>
                <label class="block">Weekday attendance Excel goes to (comma-separated)
                    <input name="report_daily_recipients" value="{{ old('report_daily_recipients', $types['daily_attendance']['to']) }}" class="mt-1 w-full {{ $field }}"></label>
                <div class="grid sm:grid-cols-3 gap-3">
                    <label class="block">Weekly time (Monday)
                        <input type="time" name="report_weekly_time" value="{{ $types['weekly_leave']['at'] }}" class="mt-1 w-full {{ $field }}"></label>
                    <label class="block">Daily time (Mon-Fri)
                        <input type="time" name="report_daily_time" value="{{ $types['daily_attendance']['at'] }}" class="mt-1 w-full {{ $field }}"></label>
                    <label class="block">Low balance warning (days or less)
                        <input type="number" name="leave_low_balance_days" min="0" max="60" value="{{ $lowDays }}" class="mt-1 w-full {{ $field }}"></label>
                </div>
                <p class="text-gray-600">The times here are what the status above checks against. The emails are sent by the cPanel cron lines: change a cron line when you change a time.</p>
                <button class="px-4 py-2 bg-indigo-600 text-white rounded-lg">Save settings</button>
            </form>
        </div>
    </div>
</x-app-layout>
