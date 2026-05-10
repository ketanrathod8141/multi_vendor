<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

class CreateOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // Auth handled by sanctum middleware on route
    }

    public function rules(): array
    {
        return [
            'vendor_id'              => ['required', 'uuid', 'exists:vendors,id'],
            'agent_id'               => ['nullable', 'uuid', 'exists:agents,id'],
            'currency'               => ['sometimes', 'string', 'size:3'],
            'idempotency_key'        => ['nullable', 'string', 'max:128'],

            'items'                  => ['required', 'array', 'min:1'],
            'items.*.name'           => ['required', 'string', 'max:255'],
            'items.*.sku'            => ['nullable', 'string', 'max:100'],
            'items.*.category'       => ['nullable', 'string', 'max:100'],
            'items.*.quantity'       => ['required', 'integer', 'min:1'],
            'items.*.unit_price'     => ['required', 'numeric', 'min:0'],

            'tax_amount'             => ['sometimes', 'numeric', 'min:0'],
            'discount_amount'        => ['sometimes', 'numeric', 'min:0'],
            'meta'                   => ['nullable', 'array'],
        ];
    }

    public function messages(): array
    {
        return [
            'items.required' => 'An order must have at least one item.',
            'vendor_id.exists' => 'The specified vendor does not exist.',
        ];
    }
}
