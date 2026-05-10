<?php

namespace App\Domain\Settlement;

use App\Domain\Wallet\WalletService;
use App\DTOs\WalletCreditDTO;
use App\DTOs\WalletDebitDTO;
use App\Events\SettlementCompleted;
use App\Events\SettlementFailed;
use App\Models\Agent;
use App\Models\Commission;
use App\Models\LedgerEntry;
use App\Models\PayoutBatch;
use App\Models\Settlement;
use App\Models\WalletTransaction;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class SettlementService
{
    // CONCURRENCY SAFETY:
    // Problem: Scheduled job + manual trigger could both try to settle agent X simultaneously.
    // Solution: Redis distributed lock per agent before processing.
    // If lock is held, skip silently — the other process will complete it.
    // Idempotency key (DB unique) is the final safety net if locks fail.

    private const PLATFORM_FEE_RATE = '0.02'; // 2% platform fee on settlements

    public function __construct(private readonly WalletService $walletService) {}

    public function createBatch(Carbon $periodStart, Carbon $periodEnd): PayoutBatch
    {
        return DB::transaction(function () use ($periodStart, $periodEnd) {
            // Collect all agents with pending approved commissions in this period
            $agentIds = Commission::query()
                ->where('status', Commission::STATUS_APPROVED)
                ->where('type', Commission::TYPE_EARNED)
                ->whereBetween('created_at', [$periodStart, $periodEnd])
                ->distinct()
                ->pluck('agent_id');

            $batch = PayoutBatch::create([
                'reference'         => 'BATCH-' . $periodStart->format('Ymd') . '-' . Str::upper(Str::random(6)),
                'status'            => 'pending',
                'total_settlements' => $agentIds->count(),
                'total_amount'      => Commission::where('status', Commission::STATUS_APPROVED)
                    ->where('type', Commission::TYPE_EARNED)
                    ->whereBetween('created_at', [$periodStart, $periodEnd])
                    ->sum('amount'),
                'currency'          => 'USD',
                'period_start'      => $periodStart,
                'period_end'        => $periodEnd,
            ]);

            foreach ($agentIds as $agentId) {
                $grossAmount = Commission::where('agent_id', $agentId)
                    ->where('status', Commission::STATUS_APPROVED)
                    ->where('type', Commission::TYPE_EARNED)
                    ->whereBetween('created_at', [$periodStart, $periodEnd])
                    ->sum('amount');

                $feeAmount = bcmul((string) $grossAmount, self::PLATFORM_FEE_RATE, 6);
                $netAmount = bcsub((string) $grossAmount, $feeAmount, 6);

                $idempotencyKey = hash('sha256', "settlement:{$agentId}:{$periodStart->timestamp}:{$periodEnd->timestamp}");

                // firstOrCreate on idempotency_key prevents duplicate settlement records
                // even if batch creation is called twice (e.g., scheduler bug)
                Settlement::firstOrCreate(
                    ['idempotency_key' => $idempotencyKey],
                    [
                        'agent_id'        => $agentId,
                        'payout_batch_id' => $batch->id,
                        'gross_amount'    => $grossAmount,
                        'fee_amount'      => $feeAmount,
                        'net_amount'      => $netAmount,
                        'currency'        => 'USD',
                        'status'          => Settlement::STATUS_PENDING,
                        'type'            => Settlement::TYPE_AGENT_COMMISSION,
                        'period_start'    => $periodStart,
                        'period_end'      => $periodEnd,
                    ]
                );
            }

            return $batch;
        });
    }

    public function processSettlement(Settlement $settlement): void
    {
        if (! $settlement->isProcessable()) {
            Log::info("Settlement {$settlement->id} is not in processable state: {$settlement->status}");
            return;
        }

        // Distributed lock prevents concurrent processing of same settlement
        $lockKey = "settlement:processing:{$settlement->id}";
        $lock    = Cache::lock($lockKey, (int) config('app.settlement_lock_seconds', 30));

        if (! $lock->get()) {
            Log::warning("Could not acquire lock for settlement {$settlement->id} — already processing");
            return;
        }

        try {
            DB::transaction(function () use ($settlement) {
                // Re-read with lock to prevent TOCTOU race condition
                $settlement = Settlement::lockForUpdate()->findOrFail($settlement->id);

                if ($settlement->status !== Settlement::STATUS_PENDING) {
                    return; // Another process completed it while we waited
                }

                $settlement->update([
                    'status'        => Settlement::STATUS_PROCESSING,
                    'attempt_count' => $settlement->attempt_count + 1,
                ]);

                // Mark commissions as settled
                Commission::where('agent_id', $settlement->agent_id)
                    ->where('status', Commission::STATUS_APPROVED)
                    ->where('type', Commission::TYPE_EARNED)
                    ->whereBetween('created_at', [$settlement->period_start, $settlement->period_end])
                    ->update([
                        'status'        => Commission::STATUS_SETTLED,
                        'settlement_id' => $settlement->id,
                        'settled_at'    => now(),
                    ]);

                // Move pending balance → available balance (minus fee deduction)
                $agentWallet = $this->walletService->getOrCreateWallet(
                    'App\\Models\\Agent', $settlement->agent_id, $settlement->currency
                );

                // Debit pending balance (commission moves out of pending)
                $this->walletService->debit($agentWallet, new WalletDebitDTO(
                    amount:         (string) $settlement->gross_amount,
                    currency:       $settlement->currency,
                    category:       WalletTransaction::CATEGORY_COMMISSION_HELD,
                    balanceType:    LedgerEntry::BALANCE_PENDING,
                    idempotencyKey: "settlement-debit-pending:{$settlement->id}",
                    sourceType:     Settlement::class,
                    sourceId:       $settlement->id,
                    description:    "Settlement {$settlement->id} — debit pending",
                ));

                // Credit available balance (net after fee)
                $this->walletService->credit($agentWallet, new WalletCreditDTO(
                    amount:         (string) $settlement->net_amount,
                    currency:       $settlement->currency,
                    category:       WalletTransaction::CATEGORY_SETTLEMENT_PAID,
                    balanceType:    LedgerEntry::BALANCE_AVAILABLE,
                    idempotencyKey: "settlement-credit-available:{$settlement->id}",
                    sourceType:     Settlement::class,
                    sourceId:       $settlement->id,
                    description:    "Settlement {$settlement->id} — credit available",
                ));

                $settlement->update([
                    'status'       => Settlement::STATUS_COMPLETED,
                    'processed_at' => now(),
                ]);

                $settlement->payoutBatch?->increment('processed_settlements');
            });

            event(new SettlementCompleted($settlement->fresh()));

        } catch (\Throwable $e) {
            Log::error("Settlement {$settlement->id} failed", [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            $settlement->update([
                'status'         => Settlement::STATUS_FAILED,
                'failure_reason' => $e->getMessage(),
            ]);

            $settlement->payoutBatch?->increment('failed_settlements');

            event(new SettlementFailed($settlement, $e));

            throw $e; // re-throw so queue can retry
        } finally {
            $lock->release();
        }
    }
}
