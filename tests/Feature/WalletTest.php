<?php

namespace Tests\Feature;

use App\Domain\Wallet\WalletService;
use App\DTOs\WalletCreditDTO;
use App\DTOs\WalletDebitDTO;
use App\Exceptions\DuplicateTransactionException;
use App\Exceptions\InsufficientBalanceException;
use App\Exceptions\WalletFrozenException;
use App\Models\Agent;
use App\Models\LedgerEntry;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WalletTest extends TestCase
{
    use RefreshDatabase;

    private WalletService $walletService;
    private Agent $agent;
    private Wallet $wallet;

    protected function setUp(): void
    {
        parent::setUp();
        $this->walletService = app(WalletService::class);
        $this->agent  = Agent::factory()->create();
        $this->wallet = $this->walletService->getOrCreateWallet(
            'App\\Models\\Agent', $this->agent->id, 'USD'
        );
    }

    public function test_credit_adds_to_pending_balance_and_creates_ledger_entry(): void
    {
        $this->walletService->credit($this->wallet, new WalletCreditDTO(
            amount:         '100.000000',
            currency:       'USD',
            category:       'commission_earned',
            balanceType:    LedgerEntry::BALANCE_PENDING,
            idempotencyKey: 'test-credit-001',
            description:    'Test credit',
        ));

        $this->wallet->refresh();

        $this->assertEquals(100.0, (float) $this->wallet->balance_pending);
        $this->assertEquals(0.0, (float) $this->wallet->balance_available);

        $ledger = $this->wallet->ledgerEntries()->first();
        $this->assertEquals('credit', $ledger->entry_type);
        $this->assertEquals('pending', $ledger->balance_type);
        $this->assertEquals(100.0, (float) $ledger->amount);
    }

    public function test_debit_reduces_pending_balance_atomically(): void
    {
        $this->walletService->credit($this->wallet, new WalletCreditDTO(
            amount: '100.000000', currency: 'USD', category: 'commission_earned',
            balanceType: LedgerEntry::BALANCE_PENDING, idempotencyKey: 'credit-001',
        ));
        $this->wallet->refresh();

        $this->walletService->debit($this->wallet, new WalletDebitDTO(
            amount: '30.000000', currency: 'USD', category: 'refund_reversed',
            balanceType: LedgerEntry::BALANCE_PENDING, idempotencyKey: 'debit-001',
        ));
        $this->wallet->refresh();

        $this->assertEquals(70.0, (float) $this->wallet->balance_pending);
    }

    public function test_debit_throws_insufficient_balance_when_balance_too_low(): void
    {
        $this->expectException(InsufficientBalanceException::class);

        $this->walletService->debit($this->wallet, new WalletDebitDTO(
            amount: '999.000000', currency: 'USD', category: 'withdrawal',
            balanceType: LedgerEntry::BALANCE_AVAILABLE, idempotencyKey: 'debit-overflow-001',
        ));
    }

    public function test_duplicate_idempotency_key_throws_duplicate_transaction_exception(): void
    {
        $this->expectException(DuplicateTransactionException::class);

        $dto = new WalletCreditDTO(
            amount: '50.000000', currency: 'USD', category: 'commission_earned',
            balanceType: LedgerEntry::BALANCE_PENDING, idempotencyKey: 'same-key-001',
        );

        $this->walletService->credit($this->wallet, $dto);
        $this->walletService->credit($this->wallet, $dto);
    }

    public function test_frozen_wallet_cannot_be_credited(): void
    {
        $this->expectException(WalletFrozenException::class);

        $this->wallet->update(['status' => 'frozen']);

        $this->walletService->credit($this->wallet, new WalletCreditDTO(
            amount: '50.000000', currency: 'USD', category: 'commission_earned',
            balanceType: LedgerEntry::BALANCE_PENDING, idempotencyKey: 'frozen-001',
        ));
    }

    public function test_ledger_balances_match_cached_wallet_balances_after_multiple_operations(): void
    {
        $this->walletService->credit($this->wallet, new WalletCreditDTO(
            amount: '200.000000', currency: 'USD', category: 'commission_earned',
            balanceType: LedgerEntry::BALANCE_PENDING, idempotencyKey: 'rec-001',
        ));
        $this->walletService->credit($this->wallet, new WalletCreditDTO(
            amount: '100.000000', currency: 'USD', category: 'commission_earned',
            balanceType: LedgerEntry::BALANCE_PENDING, idempotencyKey: 'rec-002',
        ));
        $this->walletService->debit($this->wallet, new WalletDebitDTO(
            amount: '50.000000', currency: 'USD', category: 'refund_reversed',
            balanceType: LedgerEntry::BALANCE_PENDING, idempotencyKey: 'rec-003',
        ));

        $this->wallet->refresh();

        $computedPending = $this->wallet->computedBalance('pending');
        $this->assertEquals((float) $computedPending, (float) $this->wallet->balance_pending);
    }

    public function test_transfer_moves_funds_between_balance_types_atomically(): void
    {
        $this->walletService->credit($this->wallet, new WalletCreditDTO(
            amount: '150.000000', currency: 'USD', category: 'commission_earned',
            balanceType: LedgerEntry::BALANCE_PENDING, idempotencyKey: 'transfer-setup',
        ));

        $this->walletService->transfer(
            $this->wallet, 'pending', 'available', '100.000000', 'transfer-001'
        );

        $this->wallet->refresh();
        $this->assertEquals(50.0, (float) $this->wallet->balance_pending);
        $this->assertEquals(100.0, (float) $this->wallet->balance_available);
    }
}
