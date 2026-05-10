<?php

namespace App\Exceptions;

use App\Models\WalletTransaction;
use RuntimeException;

class DuplicateTransactionException extends RuntimeException
{
    public function __construct(public readonly WalletTransaction $existingTransaction)
    {
        parent::__construct("Duplicate wallet transaction: {$existingTransaction->id}");
    }
}
