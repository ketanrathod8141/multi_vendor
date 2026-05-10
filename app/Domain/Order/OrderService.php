<?php

namespace App\Domain\Order;

use App\Events\OrderCompleted;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class OrderService
{
    public function createOrder(array $data, int $customerId): Order
    {
        return DB::transaction(function () use ($data, $customerId) {
            $items       = $data['items'];
            $taxAmount   = (string) ($data['tax_amount'] ?? '0');
            $discountAmt = (string) ($data['discount_amount'] ?? '0');

            // Calculate totals using bcmath for precision
            $subtotal = array_reduce($items, function (string $carry, array $item) {
                $lineTotal = bcmul((string) $item['unit_price'], (string) $item['quantity'], 6);
                return bcadd($carry, $lineTotal, 6);
            }, '0.000000');

            $total = bcsub(bcadd($subtotal, $taxAmount, 6), $discountAmt, 6);

            $order = Order::create([
                'number'           => 'ORD-' . strtoupper(Str::random(8)),
                'vendor_id'        => $data['vendor_id'],
                'agent_id'         => $data['agent_id'] ?? null,
                'customer_id'      => $customerId,
                'status'           => 'completed', // simplified: in real system would go through states
                'subtotal'         => $subtotal,
                'tax_amount'       => $taxAmount,
                'discount_amount'  => $discountAmt,
                'total_amount'     => $total,
                'currency'         => $data['currency'] ?? 'USD',
                'idempotency_key'  => $data['idempotency_key'] ?? null,
                'completed_at'     => now(),
                'meta'             => $data['meta'] ?? null,
            ]);

            foreach ($items as $itemData) {
                $lineTotal = bcmul((string) $itemData['unit_price'], (string) $itemData['quantity'], 6);
                OrderItem::create([
                    'order_id'   => $order->id,
                    'name'       => $itemData['name'],
                    'sku'        => $itemData['sku'] ?? null,
                    'category'   => $itemData['category'] ?? null,
                    'quantity'   => $itemData['quantity'],
                    'unit_price' => $itemData['unit_price'],
                    'total_price' => $lineTotal,
                ]);
            }

            event(new OrderCompleted($order));

            return $order->load(['vendor', 'agent', 'items']);
        });
    }
}
