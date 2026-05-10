<?php

namespace Database\Factories;

use App\Models\Agent;
use App\Models\Order;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class OrderFactory extends Factory
{
    protected $model = Order::class;

    public function definition(): array
    {
        $subtotal = (string) $this->faker->randomFloat(2, 50, 5000);
        $tax      = bcmul($subtotal, '0.1', 6);
        $total    = bcadd($subtotal, $tax, 6);

        return [
            'number'          => 'ORD-' . strtoupper(Str::random(8)),
            'vendor_id'       => Vendor::factory(),
            'agent_id'        => Agent::factory(),
            'customer_id'     => User::factory(),
            'status'          => 'completed',
            'subtotal'        => $subtotal,
            'tax_amount'      => $tax,
            'discount_amount' => '0.000000',
            'total_amount'    => $total,
            'refunded_amount' => '0.000000',
            'currency'        => 'USD',
            'completed_at'    => now(),
        ];
    }

    public function pending(): static
    {
        return $this->state(['status' => 'pending', 'completed_at' => null]);
    }

    public function partiallyRefunded(string $refundedAmount): static
    {
        return $this->state([
            'status'          => 'partially_refunded',
            'refunded_amount' => $refundedAmount,
        ]);
    }
}
