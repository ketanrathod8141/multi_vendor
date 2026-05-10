<?php

namespace App\DTOs;

use App\Models\LedgerEntry;

final class WalletCreditDTO
{
    public function __construct(
        public readonly string $amount,          // string for bcmath precision
        public readonly string $currency,
        public readonly string $category,        // WalletTransaction::CATEGORY_*
        public readonly string $balanceType,     // LedgerEntry::BALANCE_*
        public readonly string $idempotencyKey,
        public readonly ?string $sourceType = null,
        public readonly ?string $sourceId = null,
        public readonly ?string $description = null,
        public readonly ?array $meta = null,
    ) {}
}
