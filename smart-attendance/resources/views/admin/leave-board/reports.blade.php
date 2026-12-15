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
