<?php

namespace App\Domain\Commission;

use App\Domain\Commission\Strategies\CommissionStrategyInterface;
use App\Domain\Wallet\WalletService;
use App\DTOs\WalletCreditDTO;
use App\DTOs\WalletDebitDTO;
use App\Events\CommissionCalculated;
use App\Models\Commission;
use App\Models\CommissionRule;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\WalletTransaction;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

final class CommissionEngine
{
    // ARCHITECTURE: Strategy registry pattern.
    // New commission types are added by:
    // 1. Creating a new Strategy class implementing CommissionStrategyInterface
    // 2. Registering it in this constructor (or via service provider binding)
    // Zero existing code changes required — open/closed principle.

    /** @var CommissionStrategyInterface[] */
    private array $strategies;

    public function __construct(
        private readonly WalletService $walletService,
        CommissionStrategyInterface ...$strategies
    ) {
        $this->strategies = $strategies;
    }

    public function processForOrder(Order $order): Collection
    {
        if (! $order->agent_id) {
            Log::info("Order {$order->id} has no agent — no commission to calculate.");
            return collect();
        }

        $order->loadMissing(['agent', 'vendor', 'items']);

        // Rule resolution: most specific rule wins (lowest priority number)
        // Priority: agent-specific > vendor-specific > global
        $rules = $this->resolveRules($order);

        if ($rules->isEmpty()) {
            Log::warning("No active commission rules found for order {$order->id}");
            return collect();
        }

        $commissions = collect();

        DB::transaction(function () use ($order, $rules, &$commissions) {
            foreach ($rules as $rule) {
                $commission = $this->calculateAndPersist($order, $rule);
                if ($commission) {
                    $commissions->push($commission);
                    $this->creditAgentWallet($order, $commission);
                }
            }
        });

        foreach ($commissions as $commission) {
            event(new CommissionCalculated($commission));
        }

        return $commissions;
    }

    public function reverseForRefund(Order $order, string $refundAmount, string $refundId): Collection
    {
        // Proportional reversal: if order is $100 and refund is $30, reverse 30% of each commission
        $orderTotal = (string) $order->total_amount;

        if (bccomp($orderTotal, '0', 6) === 0) {
            return collect();
        }

        $refundRatio = bcdiv($refundAmount, $orderTotal, 10);

        $commissionsToReverse = Commission::where('order_id', $order->id)
            ->whereIn('status', [Commission::STATUS_PENDING, Commission::STATUS_APPROVED])
            ->where('type', Commission::TYPE_EARNED)
            ->get();

        $reversals = collect();

        DB::transaction(function () use ($commissionsToReverse, $refundRatio, $refundId, &$reversals) {
            foreach ($commissionsToReverse as $commission) {
                $reversalAmount = bcmul((string) $commission->amount, $refundRatio, 6);

                if (bccomp($reversalAmount, '0', 6) <= 0) {
                    continue;
                }

                $reversal = Commission::create([
                    'order_id'           => $commission->order_id,
                    'agent_id'           => $commission->agent_id,
                    'vendor_id'          => $commission->vendor_id,
                    'commission_rule_id' => $commission->commission_rule_id,
                    'order_amount'       => $commission->order_amount,
                    'rate'               => $commission->rate,
                    'amount'             => bcmul($reversalAmount, '-1', 6), // negative = reversal
                    'currency'           => $commission->currency,
                    'type'               => Commission::TYPE_REVERSED,
                    'status'             => Commission::STATUS_REVERSED,
                    'reversal_of'        => $commission->id,
                    'refund_id'          => $refundId,
                ]);

                // Debit agent's pending wallet balance by the reversed amount
                $agent    = $commission->agent;
                $wallet   = $this->walletService->getOrCreateWallet(
                    'App\\Models\\Agent', $agent->id, $commission->currency
                );

                try {
                    $this->walletService->debit($wallet, new WalletDebitDTO(
                        amount:          $reversalAmount,
                        currency:        $commission->currency,
                        category:        WalletTransaction::CATEGORY_REFUND_REVERSED,
                        balanceType:     LedgerEntry::BALANCE_PENDING,
                        idempotencyKey:  'refund-reversal-' . $reversal->id,
                        sourceType:      Commission::class,
                        sourceId:        $reversal->id,
                        description:     "Commission reversal for refund {$refundId}",
                    ));
                } catch (\Throwable $e) {
                    Log::error("Failed to debit wallet for commission reversal", [
                        'reversal_id' => $reversal->id,
                        'error'       => $e->getMessage(),
                    ]);
                    // Don't re-throw: commission reversal record is created, wallet debit can be reconciled
                }

                $reversals->push($reversal);
            }
        });

        return $reversals;
    }

    private function resolveRules(Order $order): Collection
    {
        return CommissionRule::active()
            ->where(function ($q) use ($order) {
                $q->where('scope_type', CommissionRule::SCOPE_GLOBAL)
                    ->orWhere(function ($q) use ($order) {
                        $q->where('scope_type', CommissionRule::SCOPE_VENDOR)
                            ->where('scope_id', $order->vendor_id);
                    })
                    ->orWhere(function ($q) use ($order) {
                        $q->where('scope_type', CommissionRule::SCOPE_AGENT)
                            ->where('scope_id', $order->agent_id);
                    })
                    ->orWhere('scope_type', CommissionRule::SCOPE_CATEGORY);
            })
            ->orderBy('priority')
            ->get()
            ->unique('rule_type'); // one rule per type — highest priority wins
    }

    private function calculateAndPersist(Order $order, CommissionRule $rule): ?Commission
    {
        $strategy = $this->findStrategy($rule->rule_type);

        if (! $strategy) {
            Log::warning("No strategy found for rule type: {$rule->rule_type}");
            return null;
        }

        $orderAmount = (string) $order->total_amount;
        $amount      = $strategy->calculate($rule, $order, $orderAmount);

        if (bccomp($amount, '0', 6) <= 0) {
            return null;
        }

        return Commission::create([
            'order_id'           => $order->id,
            'agent_id'           => $order->agent_id,
            'vendor_id'          => $order->vendor_id,
            'commission_rule_id' => $rule->id,
            'order_amount'       => $orderAmount,
            'rate'               => $rule->rate,
            'amount'             => $amount,
            'currency'           => $order->currency,
            'type'               => Commission::TYPE_EARNED,
            'status'             => Commission::STATUS_PENDING,
        ]);
    }

    private function creditAgentWallet(Order $order, Commission $commission): void
    {
        $wallet = $this->walletService->getOrCreateWallet(
            'App\\Models\\Agent', $commission->agent_id, $commission->currency
        );

        $this->walletService->credit($wallet, new WalletCreditDTO(
            amount:         (string) $commission->amount,
            currency:       $commission->currency,
            category:       WalletTransaction::CATEGORY_COMMISSION_EARNED,
            balanceType:    LedgerEntry::BALANCE_PENDING,
            idempotencyKey: 'commission-earned-' . $commission->id,
            sourceType:     Commission::class,
            sourceId:       $commission->id,
            description:    "Commission earned for order {$order->number}",
        ));
    }

    private function findStrategy(string $ruleType): ?CommissionStrategyInterface
    {
        foreach ($this->strategies as $strategy) {
            if ($strategy->supports($ruleType)) {
                return $strategy;
            }
        }
        return null;
    }
}
