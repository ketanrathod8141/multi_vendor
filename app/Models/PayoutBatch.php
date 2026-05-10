<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PayoutBatch extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'reference', 'status', 'total_settlements', 'processed_settlements',
        'failed_settlements', 'total_amount', 'currency',
        'period_start', 'period_end', 'started_at', 'completed_at', 'meta',
    ];

    protected $casts = [
        'total_amount'  => 'decimal:6',
        'period_start'  => 'datetime',
        'period_end'    => 'datetime',
        'started_at'    => 'datetime',
        'completed_at'  => 'datetime',
        'meta'          => 'array',
    ];

    public function settlements(): HasMany
    {
        return $this->hasMany(Settlement::class);
    }

    public function isComplete(): bool
    {
        return $this->processed_settlements + $this->failed_settlements >= $this->total_settlements;
    }
}
