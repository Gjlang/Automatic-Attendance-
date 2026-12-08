<?php

namespace App\Http\Requests;

use App\Services\DashboardService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Filters of the admin attendance page, shared by its print and exports so all three show the same people and days.
 * A bad value sends the admin back to the page with the rest of the filters kept and a message (never a redirect loop).
 */
class AttendanceFilterRequest extends FormRequest
{
    /**
     * Back to the page with every valid filter kept; only what failed is dropped (both dates if the range is wrong).
     * The page shows the message next to the dates and refills them from the old input. Never loops: the target is valid.
     */
    protected function getRedirectUrl()
    {
        $bad = $this->validator->errors()->keys();
        if (array_intersect($bad, ['from', 'to'])) {
            $bad = [...$bad, 'from', 'to'];
        }
        $keep = collect($this->query())->only(array_keys($this->rules()))->except($bad)
            ->filter(fn ($v) => is_string($v) && $v !== '')->all();

        return route('admin.attendance.index', $keep);
    }

    public function authorize(): bool
    {
        return $this->user()->can('view-all-attendance');
    }

    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'department_id' => ['nullable', 'integer', Rule::exists('departments', 'id')],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'month' => ['nullable', 'date_format:Y-m'],
            'status' => ['nullable', Rule::in(DashboardService::STATUS_FILTERS)],
            'verification' => ['nullable', Rule::in(DashboardService::VERIFICATION_FILTERS)],
            'needs_review' => ['nullable', 'boolean'],
            'sort' => ['nullable', Rule::in(DashboardService::SORTS)],
            'dir' => ['nullable', 'in:asc,desc'],
            'view' => ['nullable', 'in:grid,list'], // page layout for several days; not a filter
        ];
    }

    public function messages(): array
    {
        return ['to.after_or_equal' => 'The "To" date cannot be before the "From" date.'];
    }

    public function after(): array
    {
        return [function (Validator $v) {
            if ($v->errors()->hasAny(['from', 'to']) || ! $this->filled('from') || ! $this->filled('to')) {
                return;
            }
            $max = DashboardService::MAX_RANGE_DAYS;
            if (Carbon::parse($this->input('from'))->diffInDays(Carbon::parse($this->input('to'))) >= $max) {
                $v->errors()->add('to', "Pick at most {$max} days. For a whole month, use Print month.");
            }
        }];
    }

    /** Validated filters without the month (the month only drives the print / month export) and the layout. */
    public function filters(): array
    {
        return collect($this->validated())->except(['month', 'view'])->all();
    }

    /** Several days show as a grid (one row per employee, like the Excel) unless the admin picks the list. */
    public function layout(): string
    {
        return $this->validated('view') ?? 'grid';
    }

    /** The month to print: ?month=YYYY-MM, else the current month. */
    public function month(): Carbon
    {
        return $this->filled('month') ? Carbon::createFromFormat('!Y-m', $this->validated('month')) : today()->startOfMonth();
    }
}
