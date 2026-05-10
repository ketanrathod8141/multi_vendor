<?php

namespace App\Domain\Wallet;

use App\DTOs\WalletCreditDTO;
use App\DTOs\WalletDebitDTO;
use App\Exceptions\InsufficientBalanceException;
use App\Exceptions\WalletFrozenException;
use App\Exceptions\DuplicateTransactionException;
use App\Models\LedgerEntry;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class WalletService
{
    // ARCHITECTURE NOTE:
    // Every wallet mutation follows this exact pattern:
    // 1. BEGIN TRANSACTION
    // 2. SELECT wallet FOR UPDATE (acquires row lock — prevents concurrent modifications)
    // 3. Validate sufficient balance (for debits)
    // 4. INSERT wallet_transaction (unique idempotency_key prevents duplicate via DB constraint)
    // 5. INSERT ledger_entries (immutable record)
    // 6. UPDATE wallet balance columns (cached aggregate)
    // 7. COMMIT
    //
    // Why SELECT FOR UPDATE instead of optimistic locking?
    // Optimistic locking (version columns) causes retries under high contention.
    // For financial operations, we want pessimistic locking: one writer at a time, no retries needed.
    // The lock is held only for the duration of the INSERT + UPDATE — microseconds, not seconds.

    public function credit(Wallet $wallet, WalletCreditDTO $dto): WalletTransaction
    {
        return DB::transaction(function () use ($wallet, $dto) {
            // Lock wallet row for the duration of this transaction
            $wallet = Wallet::lockForUpdate()->findOrFail($wallet->id);

            if ($wallet->isFrozen()) {
                throw new WalletFrozenException("Wallet {$wallet->id} is frozen.");
            }

            $balanceBefore = $this->getBalance($wallet, $dto->balanceType);
            $balanceAfter  = bcadd($balanceBefore, $dto->amount, 6);

            try {
                $transaction = $this->createTransaction($wallet, 'credit', $dto, $balanceBefore, $balanceAfter);
            } catch (UniqueConstraintViolationException $e) {
                // Idempotency: this exact transaction was already processed
                $existing = WalletTransaction::where('idempotency_key', $dto->idempotencyKey)->firstOrFail();
                Log::info("Duplicate wallet credit detected, returning existing transaction", [
                    'idempotency_key' => $dto->idempotencyKey,
                    'transaction_id'  => $existing->id,
                ]);
                throw new DuplicateTransactionException($existing);
            }

            $nextSequence = ($wallet->ledgerEntries()->max('sequence') ?? 0) + 1;

            LedgerEntry::create([
                'wallet_id'              => $wallet->id,
                'wallet_transaction_id'  => $transaction->id,
                'entry_type'             => LedgerEntry::ENTRY_CREDIT,
                'balance_type'           => $dto->balanceType,
                'amount'                 => $dto->amount,
                'running_balance'        => $balanceAfter,
                'currency'               => $dto->currency,
                'description'            => $dto->description,
                'causeable_type'         => $dto->sourceType,
                'causeable_id'           => $dto->sourceId,
                'created_at'             => now(),
                'sequence'               => $nextSequence,
            ]);

            $this->updateBalance($wallet, $dto->balanceType, $balanceAfter);

            if (in_array($dto->category, [
                WalletTransaction::CATEGORY_COMMISSION_EARNED,
                WalletTransaction::CATEGORY_SETTLEMENT_PAID,
                WalletTransaction::CATEGORY_HOLD_RELEASED,
            ])) {
                $wallet->increment('total_earned', $dto->amount);
            }

            return $transaction;
        });
    }

    public function debit(Wallet $wallet, WalletDebitDTO $dto): WalletTransaction
    {
        return DB::transaction(function () use ($wallet, $dto) {
            $wallet = Wallet::lockForUpdate()->findOrFail($wallet->id);

            if ($wallet->isFrozen()) {
                throw new WalletFrozenException("Wallet {$wallet->id} is frozen.");
            }

            $balanceBefore = $this->getBalance($wallet, $dto->balanceType);

            if (bccomp($dto->amount, $balanceBefore, 6) > 0) {
                throw new InsufficientBalanceException(
                    "Insufficient {$dto->balanceType} balance. Has: {$balanceBefore}, needs: {$dto->amount}"
                );
            }

            $balanceAfter = bcsub($balanceBefore, $dto->amount, 6);

            try {
                $transaction = $this->createTransaction($wallet, 'debit', $dto, $balanceBefore, $balanceAfter);
            } catch (UniqueConstraintViolationException $e) {
                $existing = WalletTransaction::where('idempotency_key', $dto->idempotencyKey)->firstOrFail();
                throw new DuplicateTransactionException($existing);
            }

            $nextSequence = ($wallet->ledgerEntries()->max('sequence') ?? 0) + 1;

            LedgerEntry::create([
                'wallet_id'             => $wallet->id,
                'wallet_transaction_id' => $transaction->id,
                'entry_type'            => LedgerEntry::ENTRY_DEBIT,
                'balance_type'          => $dto->balanceType,
                'amount'                => $dto->amount,
                'running_balance'       => $balanceAfter,
                'currency'              => $dto->currency,
                'description'           => $dto->description,
                'causeable_type'        => $dto->sourceType,
                'causeable_id'          => $dto->sourceId,
                'created_at'            => now(),
                'sequence'              => $nextSequence,
            ]);

            $this->updateBalance($wallet, $dto->balanceType, $balanceAfter);

            return $transaction;
        });
    }

    // Move funds between balance buckets atomically (e.g., pending → available)
    public function transfer(
        Wallet $wallet,
        string $fromBalanceType,
        string $toBalanceType,
        string $amount,
        string $idempotencyKey,
        string $description = ''
    ): void {
        DB::transaction(function () use ($wallet, $fromBalanceType, $toBalanceType, $amount, $idempotencyKey, $description) {
            $wallet = Wallet::lockForUpdate()->findOrFail($wallet->id);

            $fromBalance = $this->getBalance($wallet, $fromBalanceType);

            if (bccomp($amount, $fromBalance, 6) > 0) {
                throw new InsufficientBalanceException(
                    "Cannot transfer {$amount} from {$fromBalanceType}. Balance: {$fromBalance}"
                );
            }

            $fromAfter = bcsub($fromBalance, $amount, 6);
            $toBalance = $this->getBalance($wallet, $toBalanceType);
            $toAfter   = bcadd($toBalance, $amount, 6);

            $sequence = ($wallet->ledgerEntries()->max('sequence') ?? 0);

            LedgerEntry::create([
                'wallet_id'       => $wallet->id,
                'entry_type'      => LedgerEntry::ENTRY_DEBIT,
                'balance_type'    => $fromBalanceType,
                'amount'          => $amount,
                'running_balance' => $fromAfter,
                'currency'        => $wallet->currency,
                'description'     => $description ?: "Transfer from {$fromBalanceType} to {$toBalanceType}",
                'created_at'      => now(),
                'sequence'        => $sequence + 1,
            ]);

            LedgerEntry::create([
                'wallet_id'       => $wallet->id,
                'entry_type'      => LedgerEntry::ENTRY_CREDIT,
                'balance_type'    => $toBalanceType,
                'amount'          => $amount,
                'running_balance' => $toAfter,
                'currency'        => $wallet->currency,
                'description'     => $description ?: "Transfer from {$fromBalanceType} to {$toBalanceType}",
                'created_at'      => now(),
                'sequence'        => $sequence + 2,
            ]);

            $this->updateBalance($wallet, $fromBalanceType, $fromAfter);
            $this->updateBalance($wallet, $toBalanceType, $toAfter);
        });
    }

    public function getOrCreateWallet(string $ownerType, string $ownerId, string $currency = 'USD'): Wallet
    {
        return Wallet::firstOrCreate(
            ['owner_type' => $ownerType, 'owner_id' => $ownerId, 'currency' => $currency],
            ['status' => 'active']
        );
    }

    private function getBalance(Wallet $wallet, string $balanceType): string
    {
        return match ($balanceType) {
            LedgerEntry::BALANCE_PENDING   => (string) $wallet->balance_pending,
            LedgerEntry::BALANCE_AVAILABLE => (string) $wallet->balance_available,
            LedgerEntry::BALANCE_ON_HOLD   => (string) $wallet->balance_on_hold,
            default => throw new \InvalidArgumentException("Unknown balance type: {$balanceType}"),
        };
    }

    private function updateBalance(Wallet $wallet, string $balanceType, string $newBalance): void
    {
        $column = match ($balanceType) {
            LedgerEntry::BALANCE_PENDING   => 'balance_pending',
            LedgerEntry::BALANCE_AVAILABLE => 'balance_available',
            LedgerEntry::BALANCE_ON_HOLD   => 'balance_on_hold',
        };

        // Direct DB update bypasses Eloquent dirty tracking for precision
        DB::table('wallets')->where('id', $wallet->id)->update([$column => $newBalance]);
        $wallet->$column = $newBalance; // keep in-memory model in sync
    }

    private function createTransaction(
        Wallet $wallet,
        string $type,
        WalletCreditDTO|WalletDebitDTO $dto,
        string $balanceBefore,
        string $balanceAfter
    ): WalletTransaction {
        return WalletTransaction::create([
            'wallet_id'       => $wallet->id,
            'type'            => $type,
            'category'        => $dto->category,
            'amount'          => $dto->amount,
            'balance_before'  => $balanceBefore,
            'balance_after'   => $balanceAfter,
            'currency'        => $dto->currency,
            'status'          => 'completed',
            'source_type'     => $dto->sourceType,
            'source_id'       => $dto->sourceId,
            'description'     => $dto->description,
            'idempotency_key' => $dto->idempotencyKey,
            'meta'            => $dto->meta,
        ]);
    }
}
