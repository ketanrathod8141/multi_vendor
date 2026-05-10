<?php

namespace App\Domain\Commission\Strategies;

use App\Models\CommissionRule;
use App\Models\Order;

final class PercentageStrategy implements CommissionStrategyInterface
{
    public function calculate(CommissionRule $rule, Order $order, string $orderAmount): string
    {
        // commission = orderAmount * rate / 100
        return bcmul(
            bcmul($orderAmount, (string) $rule->rate, 10),
            '0.01',
            6
        );
    }

    public function supports(string $ruleType): bool
    {
        return $ruleType === CommissionRule::TYPE_PERCENTAGE;
    }
}
