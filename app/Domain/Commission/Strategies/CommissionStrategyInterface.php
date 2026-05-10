<?php

namespace App\Domain\Commission\Strategies;

use App\Models\CommissionRule;
use App\Models\Order;

interface CommissionStrategyInterface
{
    // Each strategy receives the rule configuration and order context.
    // Returns the commission AMOUNT as a bcmath-precision string.
    // Strategy never touches the DB — that's the engine's responsibility.
    public function calculate(CommissionRule $rule, Order $order, string $orderAmount): string;

    public function supports(string $ruleType): bool;
}
