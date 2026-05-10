<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SettlementResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'              => $this->id,
            'agent_id'        => $this->agent_id,
            'payout_batch_id' => $this->payout_batch_id,
            'gross_amount'    => $this->gross_amount,
            'fee_amount'      => $this->fee_amount,
            'net_amount'      => $this->net_amount,
            'currency'        => $this->currency,
            'status'          => $this->status,
            'type'            => $this->type,
            'period_start'    => $this->period_start?->toISOString(),
            'period_end'      => $this->period_end?->toISOString(),
            'processed_at'    => $this->processed_at?->toISOString(),
            'attempt_count'   => $this->attempt_count,
            'failure_reason'  => $this->failure_reason,
            'created_at'      => $this->created_at->toISOString(),
        ];
    }
}
