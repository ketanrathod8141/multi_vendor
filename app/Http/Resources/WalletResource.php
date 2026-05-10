<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class WalletResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                => $this->id,
            'owner_type'        => class_basename($this->owner_type),
            'owner_id'          => $this->owner_id,
            'currency'          => $this->currency,
            'balance' => [
                'pending'   => $this->balance_pending,
                'available' => $this->balance_available,
                'on_hold'   => $this->balance_on_hold,
            ],
            'lifetime' => [
                'total_earned'    => $this->total_earned,
                'total_withdrawn' => $this->total_withdrawn,
                'total_refunded'  => $this->total_refunded,
            ],
            'status'    => $this->status,
            'updated_at' => $this->updated_at->toISOString(),
        ];
    }
}
