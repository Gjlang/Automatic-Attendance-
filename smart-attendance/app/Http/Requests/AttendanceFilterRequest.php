<?php

namespace App\Http\Requests;

use App\Services\DashboardService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Filters of the admin attendance page, shared by its print and exports so all three show the same people and days.
 * A bad query string sends the admin back to the unfiltered page with a message (never a redirect loop).
 */
class AttendanceFilterRequest extends FormRequest
{
    protected $redirectRoute = 'admin.attendance.index';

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

    /** Validated filters without the month (the month only drives the print / month export). */
    public function filters(): array
    {
        return collect($this->validated())->except('month')->all();
    }

    /** The month to print: ?month=YYYY-MM, else the current month. */
    public function month(): Carbon
    {
        return $this->filled('month') ? Carbon::createFromFormat('!Y-m', $this->validated('month')) : today()->startOfMonth();
    }
}
