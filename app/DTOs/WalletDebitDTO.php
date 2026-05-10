<?php

namespace App\DTOs;

final class WalletDebitDTO
{
    public function __construct(
        public readonly string $amount,
        public readonly string $currency,
        public readonly string $category,
        public readonly string $balanceType,
        public readonly string $idempotencyKey,
        public readonly ?string $sourceType = null,
        public readonly ?string $sourceId = null,
        public readonly ?string $description = null,
        public readonly ?array $meta = null,
    ) {}
}
