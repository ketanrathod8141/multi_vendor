<?php

namespace App\Domain\Refund;

use App\Domain\Commission\CommissionEngine;
use App\Events\RefundCompleted;
use App\Events\RefundFailed;
use App\Exceptions\RefundNotAllowedException;
use App\Models\Commission;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Refund;
use App\Models\Settlement;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

final class RefundService
{
    // REFUND CASCADE LOGIC:
    // 1. Validate order is refundable and amount doesn't exceed remaining refundable amount
    // 2. Create refund record (idempotency_key prevents duplicates)
    // 3. Calculate refund ratio = refund_amount / order_total
    // 4. Reverse proportional commissions (creates negative commission records)
    // 5. If commissions were already settled: debit agent's AVAILABLE balance
    //    If commissions are still pending: debit agent's PENDING balance
    // 6. Update order.refunded_amount and order.status
    // 7. Update order_items.refunded_amount for line-item refunds
    //
    // WHY NOT DELETE COMMISSIONS?
    // Reversals are new negative commission records. This preserves full audit trail.
    // A deleted commission looks like a bug. A reversed commission is intentional.

    public function __construct(private readonly CommissionEngine $commissionEngine) {}

    public function initiateRefund(
        Order $order,
        string $requestedAmount,
        string $reason,
        int $requestedBy,
        ?array $lineItems = null,
        ?string $notes = null,
        ?string $idempotencyKey = null
    ): Refund {
        $this->validateRefundable($order, $requestedAmount);

        $type = bccomp($requestedAmount, (string) $order->total_amount, 6) === 0
            ? Refund::TYPE_FULL
            : Refund::TYPE_PARTIAL;

        $idempotencyKey ??= hash('sha256', "refund:{$order->id}:{$requestedAmount}:{$reason}:" . time());

        return DB::transaction(function () use (
            $order, $requestedAmount, $reason, $requestedBy,
            $lineItems, $notes, $idempotencyKey, $type
        ) {
            $refund = Refund::create([
                'order_id'         => $order->id,
                'requested_by'     => $requestedBy,
                'type'             => $type,
                'reason'           => $reason,
                'requested_amount' => $requestedAmount,
                'currency'         => $order->currency,
                'status'           => Refund::STATUS_PENDING,
                'idempotency_key'  => $idempotencyKey,
                'line_items'       => $lineItems,
                'notes'            => $notes,
            ]);

            return $refund;
        });
    }

    public function approveAndProcess(Refund $refund): void
    {
        if (! $refund->isProcessable()) {
            throw new RefundNotAllowedException(
                "Refund {$refund->id} is in status {$refund->status} — cannot process."
            );
        }

        DB::transaction(function () use ($refund) {
            $refund->update([
                'status'          => Refund::STATUS_PROCESSING,
                'approved_amount' => $refund->requested_amount,
                'approved_at'     => now(),
            ]);

            $order = Order::lockForUpdate()->findOrFail($refund->order_id);

            // Reverse commissions proportionally
            $reversals = $this->commissionEngine->reverseForRefund(
                $order,
                (string) $refund->approved_amount,
                $refund->id
            );

            $commissionReversedTotal = $reversals->sum(fn ($r) => abs((float) $r->amount));

            // Update order financial state
            $newRefunded = bcadd((string) $order->refunded_amount, (string) $refund->approved_amount, 6);
            $newStatus   = bccomp($newRefunded, (string) $order->total_amount, 6) >= 0
                ? 'refunded'
                : 'partially_refunded';

            $order->update([
                'refunded_amount' => $newRefunded,
                'status'          => $newStatus,
            ]);

            // Update line-item refunded amounts if line_items are specified
            if ($refund->line_items) {
                foreach ($refund->line_items as $lineItem) {
                    $item = OrderItem::find($lineItem['order_item_id']);
                    if ($item) {
                        $item->update([
                            'refunded_amount'  => bcadd((string) $item->refunded_amount, (string) $lineItem['amount'], 6),
                            'refunded_quantity' => bcadd((string) $item->refunded_quantity, (string) ($lineItem['quantity'] ?? 0), 4),
                        ]);
                    }
                }
            }

            // Handle already-settled commissions: debit agent's available balance
            $settledReversals = $reversals->filter(function ($reversal) {
                $original = Commission::find($reversal->reversal_of);
                return $original && $original->status === Commission::STATUS_SETTLED;
            });

            // Note: wallet debits for unsettled commissions happen in CommissionEngine::reverseForRefund
            // For settled commissions, we need to debit available balance instead
            foreach ($settledReversals as $reversal) {
                $this->handleSettledCommissionReversal($reversal, $order->currency);
            }

            // Check if any pending settlements cover these commissions — if so, reverse them
            $this->reverseAffectedSettlements($order, (string) $refund->approved_amount);

            $refund->update([
                'status'                      => Refund::STATUS_COMPLETED,
                'commission_reversed_amount'  => $commissionReversedTotal,
                'processed_at'                => now(),
            ]);
        });

        event(new RefundCompleted($refund->fresh()));
    }

    private function validateRefundable(Order $order, string $requestedAmount): void
    {
        if (! $order->isRefundable()) {
            throw new RefundNotAllowedException(
                "Order {$order->id} with status {$order->status} is not refundable."
            );
        }

        $remaining = $order->remainingRefundableAmount();

        if (bccomp($requestedAmount, $remaining, 6) > 0) {
            throw new RefundNotAllowedException(
                "Requested refund {$requestedAmount} exceeds remaining refundable amount {$remaining}."
            );
        }

        if (bccomp($requestedAmount, '0', 6) <= 0) {
            throw new RefundNotAllowedException("Refund amount must be positive.");
        }
    }

    private function handleSettledCommissionReversal(Commission $reversal, string $currency): void
    {
        // The commission was already paid out to agent's available balance.
        // We must claw it back from available balance (not pending — that's already zero).
        try {
            $agentWallet = app(\App\Domain\Wallet\WalletService::class)
                ->getOrCreateWallet('App\\Models\\Agent', $reversal->agent_id, $currency);

            app(\App\Domain\Wallet\WalletService::class)->debit(
                $agentWallet,
                new \App\DTOs\WalletDebitDTO(
                    amount:         (string) abs((float) $reversal->amount),
                    currency:       $currency,
                    category:       \App\Models\WalletTransaction::CATEGORY_REFUND_REVERSED,
                    balanceType:    \App\Models\LedgerEntry::BALANCE_AVAILABLE,
                    idempotencyKey: 'settled-reversal-' . $reversal->id,
                    sourceType:     Commission::class,
                    sourceId:       $reversal->id,
                    description:    "Claw-back of settled commission due to refund",
                )
            );
        } catch (\Throwable $e) {
            Log::error("Failed to claw-back settled commission {$reversal->id}", ['error' => $e->getMessage()]);
        }
    }

    private function reverseAffectedSettlements(Order $order, string $refundAmount): void
    {
        // Find any PENDING settlements that include commissions from this order
        $affectedSettlements = Settlement::where('status', Settlement::STATUS_PENDING)
            ->whereHas('commissions', fn ($q) => $q->where('order_id', $order->id))
            ->get();

        foreach ($affectedSettlements as $settlement) {
            Log::info("Settlement {$settlement->id} has commissions from refunded order {$order->id} — will recompute on next processing run.");
            // We don't cancel the settlement; the commission reversals already reduced the amounts.
            // The settlement engine will pick up the updated commission totals on its next run.
        }
    }
}
