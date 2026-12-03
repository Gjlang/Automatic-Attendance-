<?php

namespace App\Http\Requests\Loans;

use Illuminate\Foundation\Http\FormRequest;

class ReturnLoanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('return', $this->route('loan'));
    }

    public function rules(): array
    {
        return ['returned_on' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today']];
    }
}
