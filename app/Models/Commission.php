<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Commission extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'order_id', 'order_item_id', 'agent_id', 'vendor_id', 'commission_rule_id',
        'order_amount', 'rate', 'amount', 'currency',
        'type', 'status', 'reversal_of', 'refund_id',
        'settled_at', 'settlement_id', 'meta',
    ];

    protected $casts = [
        'order_amount' => 'decimal:6',
        'rate'         => 'decimal:6',
        'amount'       => 'decimal:6',
        'settled_at'   => 'datetime',
        'meta'         => 'array',
    ];

    // Commission types
    const TYPE_EARNED   = 'earned';
    const TYPE_REVERSED = 'reversed';
    const TYPE_ADJUSTED = 'adjusted';

    // Commission statuses
    const STATUS_PENDING   = 'pending';
    const STATUS_APPROVED  = 'approved';
    const STATUS_SETTLED   = 'settled';
    const STATUS_CANCELLED = 'cancelled';
    const STATUS_REVERSED  = 'reversed';

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class);
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function commissionRule(): BelongsTo
    {
        return $this->belongsTo(CommissionRule::class);
    }

    public function settlement(): BelongsTo
    {
        return $this->belongsTo(Settlement::class);
    }

    public function reversalOf(): BelongsTo
    {
        return $this->belongsTo(Commission::class, 'reversal_of');
    }

    public function scopePending($query)
    {
        return $query->where('status', self::STATUS_PENDING)->where('type', self::TYPE_EARNED);
    }

    public function scopeSettleable($query)
    {
        return $query->where('status', self::STATUS_APPROVED)->where('type', self::TYPE_EARNED);
    }
}
