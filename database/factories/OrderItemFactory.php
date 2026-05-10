<?php

namespace Database\Factories;

use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Database\Eloquent\Factories\Factory;

class OrderItemFactory extends Factory
{
    protected $model = OrderItem::class;

    public function definition(): array
    {
        $qty      = $this->faker->numberBetween(1, 10);
        $price    = (string) $this->faker->randomFloat(2, 10, 500);
        $total    = bcmul($price, (string) $qty, 6);

        return [
            'order_id'   => Order::factory(),
            'name'       => $this->faker->words(3, true),
            'sku'        => strtoupper($this->faker->bothify('SKU-###??')),
            'category'   => $this->faker->randomElement(['electronics', 'clothing', 'food', 'books']),
            'quantity'   => $qty,
            'unit_price' => $price,
            'total_price' => $total,
        ];
    }
}
