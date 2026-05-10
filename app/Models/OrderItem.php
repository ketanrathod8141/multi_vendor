<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderItem extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'order_id', 'product_id', 'name', 'sku', 'category',
        'quantity', 'unit_price', 'total_price',
        'refunded_quantity', 'refunded_amount', 'meta',
    ];

    protected $casts = [
        'unit_price'        => 'decimal:6',
        'total_price'       => 'decimal:6',
        'refunded_quantity'  => 'decimal:4',
        'refunded_amount'   => 'decimal:6',
        'meta'              => 'array',
    ];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function remainingRefundableAmount(): string
    {
        return bcsub((string) $this->total_price, (string) $this->refunded_amount, 6);
    }
}
