<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class WalletTransaction extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'wallet_id', 'type', 'category', 'amount',
        'balance_before', 'balance_after', 'currency',
        'status', 'source_type', 'source_id',
        'description', 'idempotency_key', 'meta',
    ];

    protected $casts = [
        'amount'         => 'decimal:6',
        'balance_before' => 'decimal:6',
        'balance_after'  => 'decimal:6',
        'meta'           => 'array',
    ];

    const TYPE_CREDIT = 'credit';
    const TYPE_DEBIT  = 'debit';

    const CATEGORY_COMMISSION_EARNED  = 'commission_earned';
    const CATEGORY_COMMISSION_HELD    = 'commission_held';
    const CATEGORY_SETTLEMENT_PAID    = 'settlement_paid';
    const CATEGORY_REFUND_REVERSED    = 'refund_reversed';
    const CATEGORY_HOLD_PLACED        = 'hold_placed';
    const CATEGORY_HOLD_RELEASED      = 'hold_released';
    const CATEGORY_WITHDRAWAL         = 'withdrawal';
    const CATEGORY_MANUAL_ADJUSTMENT  = 'manual_adjustment';

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
    }

    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class);
    }
}
