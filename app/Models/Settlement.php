<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Settlement extends Model
{
    use HasFactory, HasUuids, SoftDeletes;

    protected $fillable = [
        'agent_id', 'vendor_id', 'payout_batch_id',
        'gross_amount', 'fee_amount', 'net_amount', 'currency',
        'status', 'type', 'idempotency_key',
        'period_start', 'period_end',
        'processed_at', 'failure_reason', 'attempt_count', 'meta',
    ];

    protected $casts = [
        'gross_amount' => 'decimal:6',
        'fee_amount'   => 'decimal:6',
        'net_amount'   => 'decimal:6',
        'period_start' => 'datetime',
        'period_end'   => 'datetime',
        'processed_at' => 'datetime',
        'meta'         => 'array',
    ];

    const STATUS_PENDING    = 'pending';
    const STATUS_PROCESSING = 'processing';
    const STATUS_COMPLETED  = 'completed';
    const STATUS_FAILED     = 'failed';
    const STATUS_REVERSED   = 'reversed';

    const TYPE_AGENT_COMMISSION = 'agent_commission';
    const TYPE_VENDOR_PAYOUT    = 'vendor_payout';

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function payoutBatch(): BelongsTo
    {
        return $this->belongsTo(PayoutBatch::class);
    }

    public function commissions(): HasMany
    {
        return $this->hasMany(Commission::class);
    }

    public function scopePending($query)
    {
        return $query->where('status', self::STATUS_PENDING);
    }

    public function isProcessable(): bool
    {
        return $this->status === self::STATUS_PENDING;
    }
}
