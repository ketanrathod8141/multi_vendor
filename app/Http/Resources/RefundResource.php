<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RefundResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                          => $this->id,
            'order_id'                    => $this->order_id,
            'type'                        => $this->type,
            'reason'                      => $this->reason,
            'status'                      => $this->status,
            'requested_amount'            => $this->requested_amount,
            'approved_amount'             => $this->approved_amount,
            'commission_reversed_amount'  => $this->commission_reversed_amount,
            'currency'                    => $this->currency,
            'line_items'                  => $this->line_items,
            'notes'                       => $this->notes,
            'approved_at'                 => $this->approved_at?->toISOString(),
            'processed_at'                => $this->processed_at?->toISOString(),
            'failure_reason'              => $this->failure_reason,
            'created_at'                  => $this->created_at->toISOString(),
        ];
    }
}
