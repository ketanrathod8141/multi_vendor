<?php

namespace Database\Seeders;

use App\Domain\Commission\CommissionEngine;
use App\Domain\Wallet\WalletService;
use App\Models\Agent;
use App\Models\Commission;
use App\Models\CommissionRule;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Admin user
        $admin = User::factory()->create([
            'name'  => 'Admin User',
            'email' => 'admin@example.com',
        ]);

        // Commission rules
        CommissionRule::create([
            'name'       => 'Global Standard Commission',
            'rule_type'  => CommissionRule::TYPE_PERCENTAGE,
            'scope_type' => CommissionRule::SCOPE_GLOBAL,
            'rate'       => '5.000000',
            'is_active'  => true,
            'priority'   => 100,
        ]);

        CommissionRule::create([
            'name'       => 'Tiered Volume Commission',
            'rule_type'  => CommissionRule::TYPE_TIERED,
            'scope_type' => CommissionRule::SCOPE_GLOBAL,
            'tier_config' => [
                ['min' => 0, 'max' => 499.99, 'rate' => 3],
                ['min' => 500, 'max' => 1999.99, 'rate' => 5],
                ['min' => 2000, 'max' => null, 'rate' => 7],
            ],
            'is_active' => false, // disabled by default in demo
            'priority'  => 50,
        ]);

        // Create vendors
        $vendors = Vendor::factory(3)->create();

        // Create agents
        $agents = Agent::factory(5)->create();

        // Create wallets for agents
        $walletService = app(WalletService::class);
        foreach ($agents as $agent) {
            $walletService->getOrCreateWallet('App\\Models\\Agent', $agent->id, 'USD');
        }

        // Create vendors wallets
        foreach ($vendors as $vendor) {
            $walletService->getOrCreateWallet('App\\Models\\Vendor', $vendor->id, 'USD');
        }

        // Create completed orders with commissions
        $commissionEngine = app(CommissionEngine::class);

        foreach ($agents as $agent) {
            $vendor = $vendors->random();
            $orders = Order::factory(3)->create([
                'vendor_id'    => $vendor->id,
                'agent_id'     => $agent->id,
                'customer_id'  => $admin->id,
                'status'       => 'completed',
            ]);

            foreach ($orders as $order) {
                OrderItem::factory(2)->create(['order_id' => $order->id]);
                $commissionEngine->processForOrder($order);
            }
        }

        $this->command->info('Seeded: 3 vendors, 5 agents, 15 orders with commissions.');
    }
}
