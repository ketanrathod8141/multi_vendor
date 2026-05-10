<?php

namespace App\Domain\Commission\Strategies;

use App\Models\CommissionRule;
use App\Models\Order;

final class CategoryPercentageStrategy implements CommissionStrategyInterface
{
    // Applies percentage only to items matching a specific category stored in rule's scope_id
    public function calculate(CommissionRule $rule, Order $order, string $orderAmount): string
    {
        $targetCategory = $rule->scope_id; // for category scope, scope_id holds the category name

        $categoryTotal = $order->items
            ->filter(fn ($item) => $item->category === $targetCategory)
            ->sum(fn ($item) => (float) $item->total_price);

        if ($categoryTotal <= 0) {
            return '0.000000';
        }

        return bcmul(
            bcmul((string) $categoryTotal, (string) $rule->rate, 10),
            '0.01',
            6
        );
    }

    public function supports(string $ruleType): bool
    {
        return $ruleType === CommissionRule::TYPE_CATEGORY_PERCENTAGE;
    }
}
