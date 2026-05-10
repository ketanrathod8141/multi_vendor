<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class CommissionRule extends Model
{
    use HasFactory, HasUuids, SoftDeletes;

    protected $fillable = [
        'name', 'rule_type', 'scope_type', 'scope_id',
        'rate', 'fixed_amount', 'tier_config',
        'priority', 'is_active', 'valid_from', 'valid_until',
    ];

    protected $casts = [
        'rate'         => 'decimal:6',
        'fixed_amount' => 'decimal:6',
        'tier_config'  => 'array',
        'is_active'    => 'boolean',
        'valid_from'   => 'datetime',
        'valid_until'  => 'datetime',
    ];

    // Rule types — each maps to a Strategy class
    const TYPE_PERCENTAGE          = 'percentage';
    const TYPE_FIXED               = 'fixed';
    const TYPE_TIERED              = 'tiered';
    const TYPE_CATEGORY_PERCENTAGE = 'category_percentage';

    // Scope types
    const SCOPE_GLOBAL   = 'global';
    const SCOPE_VENDOR   = 'vendor';
    const SCOPE_AGENT    = 'agent';
    const SCOPE_CATEGORY = 'category';

    public function scopeActive($query)
    {
        return $query->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('valid_from')->orWhere('valid_from', '<=', now()))
            ->where(fn ($q) => $q->whereNull('valid_until')->orWhere('valid_until', '>=', now()));
    }

    public function scopeForScope($query, string $scopeType, ?string $scopeId = null)
    {
        return $query->where('scope_type', $scopeType)
            ->when($scopeId, fn ($q) => $q->where('scope_id', $scopeId));
    }
}
