<?php

namespace Database\Factories;

use App\Models\Agent;
use App\Models\Settlement;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class SettlementFactory extends Factory
{
    protected $model = Settlement::class;

    public function definition(): array
    {
        $gross = (string) $this->faker->randomFloat(2, 10, 500);
        $fee   = bcmul($gross, '0.02', 6);
        $net   = bcsub($gross, $fee, 6);

        return [
            'agent_id'        => Agent::factory(),
            'gross_amount'    => $gross,
            'fee_amount'      => $fee,
            'net_amount'      => $net,
            'currency'        => 'USD',
            'status'          => Settlement::STATUS_PENDING,
            'type'            => Settlement::TYPE_AGENT_COMMISSION,
            'idempotency_key' => Str::uuid(),
            'period_start'    => now()->subDays(7),
            'period_end'      => now()->subDay(),
        ];
    }
}
