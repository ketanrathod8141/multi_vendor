<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

class CreateRefundRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'amount'                          => ['required', 'numeric', 'min:0.000001'],
            'reason'                          => ['required', 'string', 'in:customer_request,product_defect,shipping_issue,fraud,duplicate_charge,other'],
            'notes'                           => ['nullable', 'string', 'max:1000'],
            'idempotency_key'                 => ['nullable', 'string', 'max:128'],

            'line_items'                      => ['nullable', 'array'],
            'line_items.*.order_item_id'      => ['required_with:line_items', 'uuid', 'exists:order_items,id'],
            'line_items.*.quantity'           => ['nullable', 'numeric', 'min:0'],
            'line_items.*.amount'             => ['required_with:line_items', 'numeric', 'min:0'],
        ];
    }
}
