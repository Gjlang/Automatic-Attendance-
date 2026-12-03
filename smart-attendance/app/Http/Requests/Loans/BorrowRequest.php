<?php

namespace App\Http\Requests\Loans;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BorrowRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'asset_ids' => ['required', 'array', 'min:1', 'max:'.config('loans.max_items_per_user')],
            'asset_ids.*' => ['integer', 'distinct', Rule::exists('assets', 'id')->where('is_active', true)],
            'date_out' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
            'expected_return' => ['required', 'date_format:Y-m-d', 'after_or_equal:date_out'],
        ];
    }

    public function messages(): array
    {
        return [
            'asset_ids.required' => 'Choose at least one asset.',
            'asset_ids.max' => 'You can only borrow :max items at the same time.',
            'asset_ids.*.exists' => 'One of the selected assets is not available for borrowing.',
            'date_out.after_or_equal' => 'Date Out cannot be in the past.',
            'expected_return.after_or_equal' => 'Expected Return cannot be before Date Out.',
        ];
    }
}
