<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OrderResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'               => $this->id,
            'number'           => $this->number,
            'status'           => $this->status,
            'vendor'           => $this->whenLoaded('vendor', fn () => [
                'id'   => $this->vendor->id,
                'name' => $this->vendor->name,
            ]),
            'agent'            => $this->whenLoaded('agent', fn () => $this->agent ? [
                'id'   => $this->agent->id,
                'name' => $this->agent->name,
            ] : null),
            'subtotal'         => $this->subtotal,
            'tax_amount'       => $this->tax_amount,
            'discount_amount'  => $this->discount_amount,
            'total_amount'     => $this->total_amount,
            'refunded_amount'  => $this->refunded_amount,
            'currency'         => $this->currency,
            'items'            => OrderItemResource::collection($this->whenLoaded('items')),
            'completed_at'     => $this->completed_at?->toISOString(),
            'created_at'       => $this->created_at->toISOString(),
            'updated_at'       => $this->updated_at->toISOString(),
        ];
    }
}
