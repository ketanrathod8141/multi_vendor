<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class OrderItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'                => $this->id,
            'name'              => $this->name,
            'sku'               => $this->sku,
            'category'          => $this->category,
            'quantity'          => $this->quantity,
            'unit_price'        => $this->unit_price,
            'total_price'       => $this->total_price,
            'refunded_amount'   => $this->refunded_amount,
        ];
    }
}
