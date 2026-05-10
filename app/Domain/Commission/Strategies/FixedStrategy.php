<?php

namespace App\Domain\Commission\Strategies;

use App\Models\CommissionRule;
use App\Models\Order;

final class FixedStrategy implements CommissionStrategyInterface
{
    public function calculate(CommissionRule $rule, Order $order, string $orderAmount): string
    {
        // Fixed amount — but never exceed order amount
        $fixed = (string) $rule->fixed_amount;
        return bccomp($fixed, $orderAmount, 6) > 0 ? $orderAmount : $fixed;
    }

    public function supports(string $ruleType): bool
    {
        return $ruleType === CommissionRule::TYPE_FIXED;
    }
}
