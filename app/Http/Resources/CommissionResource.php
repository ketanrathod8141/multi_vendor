<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CommissionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'           => $this->id,
            'order_id'     => $this->order_id,
            'agent_id'     => $this->agent_id,
            'vendor_id'    => $this->vendor_id,
            'order_amount' => $this->order_amount,
            'rate'         => $this->rate,
            'amount'       => $this->amount,
            'currency'     => $this->currency,
            'type'         => $this->type,
            'status'       => $this->status,
            'reversal_of'  => $this->reversal_of,
            'refund_id'    => $this->refund_id,
            'settlement_id' => $this->settlement_id,
            'settled_at'   => $this->settled_at?->toISOString(),
            'created_at'   => $this->created_at->toISOString(),
        ];
    }
}
