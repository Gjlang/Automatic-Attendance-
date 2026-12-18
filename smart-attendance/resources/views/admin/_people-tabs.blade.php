{{-- Settings > People: one menu item, these tabs on each page. --}}
@php
    $peopleTabs = [
        'employees' => ['Employees', 'admin.employees.index', 'admin.employees.*'],
        'departments' => ['Departments', 'admin.departments.index', 'admin.departments.*'],
        'schedules' => ['Work schedules', 'admin.schedules.index', 'admin.schedules.*'],
        'holidays' => ['Holidays', 'admin.holidays.index', 'admin.holidays.*'],
    ];
@endphp
<nav class="flex gap-1 overflow-x-auto border-b border-gray-200 text-sm print:hidden" aria-label="People pages">
    @foreach ($peopleTabs as $key => [$label, $route, $active])
        @php($on = request()->routeIs($active))
        <a href="{{ route($route) }}" @if ($on) aria-current="page" @endif
           class="whitespace-nowrap px-3 py-2 -mb-px border-b-2 {{ $on ? 'border-indigo-600 text-indigo-700 font-medium' : 'border-transparent text-gray-600 hover:text-gray-900' }}">{{ $label }}</a>
    @endforeach
</nav>
