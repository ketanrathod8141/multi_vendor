<?php

namespace Database\Factories;

use App\Models\Agent;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

class AgentFactory extends Factory
{
    protected $model = Agent::class;

    public function definition(): array
    {
        return [
            'user_id'      => User::factory(),
            'name'         => $this->faker->name(),
            'email'        => $this->faker->unique()->safeEmail(),
            'phone'        => $this->faker->phoneNumber(),
            'status'       => 'active',
            'tier'         => $this->faker->randomElement(['standard', 'silver', 'gold', 'platinum']),
            'total_orders' => $this->faker->numberBetween(0, 5000),
        ];
    }
}
