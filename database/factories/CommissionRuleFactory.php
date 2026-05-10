<?php

namespace Database\Factories;

use App\Models\CommissionRule;
use Illuminate\Database\Eloquent\Factories\Factory;

class CommissionRuleFactory extends Factory
{
    protected $model = CommissionRule::class;

    public function definition(): array
    {
        return [
            'name'       => 'Standard Commission',
            'rule_type'  => CommissionRule::TYPE_PERCENTAGE,
            'scope_type' => CommissionRule::SCOPE_GLOBAL,
            'scope_id'   => null,
            'rate'       => '5.000000', // 5%
            'is_active'  => true,
            'priority'   => 100,
        ];
    }

    public function fixed(string $amount = '10.000000'): static
    {
        return $this->state([
            'rule_type'    => CommissionRule::TYPE_FIXED,
            'fixed_amount' => $amount,
            'rate'         => null,
        ]);
    }

    public function tiered(): static
    {
        return $this->state([
            'rule_type'   => CommissionRule::TYPE_TIERED,
            'tier_config' => [
                ['min' => 0, 'max' => 999.99, 'rate' => 3],
                ['min' => 1000, 'max' => 4999.99, 'rate' => 5],
                ['min' => 5000, 'max' => null, 'rate' => 7],
            ],
            'rate' => null,
        ]);
    }

    public function forAgent(string $agentId): static
    {
        return $this->state([
            'scope_type' => CommissionRule::SCOPE_AGENT,
            'scope_id'   => $agentId,
            'priority'   => 10, // higher priority than global
        ]);
    }
}
