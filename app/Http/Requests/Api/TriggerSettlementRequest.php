<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

class TriggerSettlementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'period_start' => ['required', 'date', 'before:period_end'],
            'period_end'   => ['required', 'date', 'after:period_start', 'before_or_equal:today'],
        ];
    }
}
