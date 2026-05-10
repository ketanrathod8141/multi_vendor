<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Order extends Model
{
    use HasFactory, HasUuids, SoftDeletes;

    protected $fillable = [
        'number', 'vendor_id', 'agent_id', 'customer_id', 'status',
        'subtotal', 'tax_amount', 'discount_amount', 'total_amount',
        'refunded_amount', 'currency', 'idempotency_key',
        'completed_at', 'cancelled_at', 'meta',
    ];

    protected $casts = [
        'subtotal'        => 'decimal:6',
        'tax_amount'      => 'decimal:6',
        'discount_amount' => 'decimal:6',
        'total_amount'    => 'decimal:6',
        'refunded_amount' => 'decimal:6',
        'completed_at'    => 'datetime',
        'cancelled_at'    => 'datetime',
        'meta'            => 'array',
    ];

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'customer_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function commissions(): HasMany
    {
        return $this->hasMany(Commission::class);
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }

    public function isRefundable(): bool
    {
        return in_array($this->status, ['completed', 'partially_refunded']);
    }

    public function remainingRefundableAmount(): string
    {
        return bcsub((string) $this->total_amount, (string) $this->refunded_amount, 6);
    }

    public function isFullyRefunded(): bool
    {
        return bccomp((string) $this->refunded_amount, (string) $this->total_amount, 6) >= 0;
    }

    public function scopeSettleable($query)
    {
        return $query->where('status', 'completed')
            ->whereDoesntHave('commissions', fn ($q) => $q->where('status', 'settled'));
    }

    public function scopeCompleted($query)
    {
        return $query->where('status', 'completed');
    }
}
