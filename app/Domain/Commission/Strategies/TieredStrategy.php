<?php

namespace App\Domain\Commission\Strategies;

use App\Models\CommissionRule;
use App\Models\Order;

final class TieredStrategy implements CommissionStrategyInterface
{
    // Tier config example:
    // [{"min": 0, "max": 999.99, "rate": 3}, {"min": 1000, "max": 4999.99, "rate": 5}, {"min": 5000, "max": null, "rate": 7}]
    public function calculate(CommissionRule $rule, Order $order, string $orderAmount): string
    {
        $tiers = $rule->tier_config ?? [];

        foreach ($tiers as $tier) {
            $min = (string) $tier['min'];
            $max = isset($tier['max']) ? (string) $tier['max'] : null;

            $aboveMin = bccomp($orderAmount, $min, 6) >= 0;
            $belowMax = $max === null || bccomp($orderAmount, $max, 6) <= 0;

            if ($aboveMin && $belowMax) {
                return bcmul(
                    bcmul($orderAmount, (string) $tier['rate'], 10),
                    '0.01',
                    6
                );
            }
        }

        return '0.000000';
    }

    public function supports(string $ruleType): bool
    {
        return $ruleType === CommissionRule::TYPE_TIERED;
    }
}
