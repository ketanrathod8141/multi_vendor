<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class Wallet extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'owner_type', 'owner_id', 'currency',
        'balance_pending', 'balance_available', 'balance_on_hold',
        'total_earned', 'total_withdrawn', 'total_refunded',
        'status',
    ];

    protected $casts = [
        'balance_pending'   => 'decimal:6',
        'balance_available' => 'decimal:6',
        'balance_on_hold'   => 'decimal:6',
        'total_earned'      => 'decimal:6',
        'total_withdrawn'   => 'decimal:6',
        'total_refunded'    => 'decimal:6',
    ];

    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(WalletTransaction::class);
    }

    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class);
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function isFrozen(): bool
    {
        return $this->status === 'frozen';
    }

    // Reconciliation: recompute balance from ledger. Returns discrepancy if any.
    public function computedBalance(string $balanceType = 'available'): string
    {
        $credits = $this->ledgerEntries()
            ->where('balance_type', $balanceType)
            ->where('entry_type', 'credit')
            ->sum('amount');

        $debits = $this->ledgerEntries()
            ->where('balance_type', $balanceType)
            ->where('entry_type', 'debit')
            ->sum('amount');

        return bcsub((string) $credits, (string) $debits, 6);
    }
}
