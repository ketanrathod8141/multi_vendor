<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class LedgerEntry extends Model
{
    use HasUuids;

    // Ledger entries are IMMUTABLE — no updates ever.
    public $timestamps = false;
    const CREATED_AT = 'created_at';

    protected $fillable = [
        'wallet_id', 'wallet_transaction_id', 'entry_type', 'balance_type',
        'amount', 'running_balance', 'currency', 'description',
        'causeable_type', 'causeable_id', 'created_at', 'sequence',
    ];

    protected $casts = [
        'amount'          => 'decimal:6',
        'running_balance' => 'decimal:6',
        'created_at'      => 'datetime',
    ];

    const ENTRY_DEBIT  = 'debit';
    const ENTRY_CREDIT = 'credit';

    const BALANCE_PENDING   = 'pending';
    const BALANCE_AVAILABLE = 'available';
    const BALANCE_ON_HOLD   = 'on_hold';

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(Wallet::class);
    }

    public function walletTransaction(): BelongsTo
    {
        return $this->belongsTo(WalletTransaction::class);
    }

    public function causeable(): MorphTo
    {
        return $this->morphTo();
    }
}
