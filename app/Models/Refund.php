<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Refund extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'order_id', 'requested_by', 'type', 'reason',
        'requested_amount', 'approved_amount', 'commission_reversed_amount',
        'currency', 'status', 'idempotency_key', 'line_items',
        'notes', 'approved_at', 'processed_at', 'failure_reason', 'meta',
    ];

    protected $casts = [
        'requested_amount'           => 'decimal:6',
        'approved_amount'            => 'decimal:6',
        'commission_reversed_amount' => 'decimal:6',
        'line_items'                 => 'array',
        'approved_at'                => 'datetime',
        'processed_at'               => 'datetime',
        'meta'                       => 'array',
    ];

    const TYPE_FULL    = 'full';
    const TYPE_PARTIAL = 'partial';

    const STATUS_PENDING    = 'pending';
    const STATUS_APPROVED   = 'approved';
    const STATUS_PROCESSING = 'processing';
    const STATUS_COMPLETED  = 'completed';
    const STATUS_REJECTED   = 'rejected';
    const STATUS_FAILED     = 'failed';

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reversedCommissions(): HasMany
    {
        return $this->hasMany(Commission::class, 'refund_id');
    }

    public function isProcessable(): bool
    {
        return $this->status === self::STATUS_APPROVED;
    }

    public function refundRatio(): string
    {
        $orderTotal = $this->order->total_amount;
        if (bccomp((string) $orderTotal, '0', 6) === 0) {
            return '0.000000';
        }
        return bcdiv((string) $this->approved_amount, (string) $orderTotal, 6);
    }
}
