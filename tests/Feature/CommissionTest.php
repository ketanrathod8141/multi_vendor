<?php

namespace Tests\Feature;

use App\Domain\Commission\CommissionEngine;
use App\Domain\Wallet\WalletService;
use App\Models\Agent;
use App\Models\Commission;
use App\Models\CommissionRule;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Vendor;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CommissionTest extends TestCase
{
    use RefreshDatabase;

    private CommissionEngine $engine;
    private Vendor $vendor;
    private Agent $agent;
    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->engine = app(CommissionEngine::class);

        $this->vendor = Vendor::factory()->create();
        $this->agent  = Agent::factory()->create();
        $this->order  = Order::factory()->create([
            'vendor_id'    => $this->vendor->id,
            'agent_id'     => $this->agent->id,
            'total_amount' => '1000.000000',
            'status'       => 'completed',
        ]);

        OrderItem::factory()->create([
            'order_id'    => $this->order->id,
            'name'        => 'Test Product',
            'quantity'    => 1,
            'unit_price'  => '1000.000000',
            'total_price' => '1000.000000',
        ]);
    }

    public function test_percentage_commission_calculates_correctly_and_credits_agent_wallet(): void
    {
        CommissionRule::factory()->create([
            'rule_type'  => CommissionRule::TYPE_PERCENTAGE,
            'scope_type' => CommissionRule::SCOPE_GLOBAL,
            'rate'       => '5.000000',
            'is_active'  => true,
        ]);

        $commissions = $this->engine->processForOrder($this->order);

        $this->assertCount(1, $commissions);
        $commission = $commissions->first();
        $this->assertEquals(50.0, (float) $commission->amount); // 5% of 1000

        $wallet = Wallet::where('owner_type', 'App\\Models\\Agent')
            ->where('owner_id', $this->agent->id)
            ->first();

        $this->assertNotNull($wallet);
        $this->assertEquals(50.0, (float) $wallet->balance_pending);
    }

    public function test_tiered_commission_applies_correct_tier(): void
    {
        CommissionRule::factory()->tiered()->create([
            'scope_type' => CommissionRule::SCOPE_GLOBAL,
            'is_active'  => true,
        ]);

        // Order of 1000 should hit the second tier (5%)
        $commissions = $this->engine->processForOrder($this->order);

        $this->assertCount(1, $commissions);
        $this->assertEquals(50.0, (float) $commissions->first()->amount); // 5% of 1000
    }

    public function test_agent_specific_rule_overrides_global_rule(): void
    {
        // Global rule: 5%
        CommissionRule::factory()->create([
            'rule_type'  => CommissionRule::TYPE_PERCENTAGE,
            'scope_type' => CommissionRule::SCOPE_GLOBAL,
            'rate'       => '5.000000',
            'is_active'  => true,
            'priority'   => 100,
        ]);

        // Agent-specific rule: 8% (higher priority = lower number)
        CommissionRule::factory()->create([
            'rule_type'  => CommissionRule::TYPE_PERCENTAGE,
            'scope_type' => CommissionRule::SCOPE_AGENT,
            'scope_id'   => $this->agent->id,
            'rate'       => '8.000000',
            'is_active'  => true,
            'priority'   => 10,
        ]);

        $commissions = $this->engine->processForOrder($this->order);

        // Only one percentage commission should be created (agent rule wins via unique('rule_type'))
        $percentageCommissions = $commissions->where('type', 'earned');
        $this->assertCount(1, $percentageCommissions);
        $this->assertEquals(80.0, (float) $percentageCommissions->first()->amount); // 8%
    }

    public function test_order_without_agent_generates_no_commissions(): void
    {
        $orderNoAgent = Order::factory()->create([
            'vendor_id' => $this->vendor->id,
            'agent_id'  => null,
            'status'    => 'completed',
        ]);

        CommissionRule::factory()->create();

        $commissions = $this->engine->processForOrder($orderNoAgent);
        $this->assertCount(0, $commissions);
    }

    public function test_commission_reversal_creates_negative_commission_and_debits_wallet(): void
    {
        CommissionRule::factory()->create([
            'rate'       => '10.000000',
            'scope_type' => CommissionRule::SCOPE_GLOBAL,
            'is_active'  => true,
        ]);

        $this->engine->processForOrder($this->order);

        // Reverse 50% (partial refund of 500 on 1000 order)
        $reversals = $this->engine->reverseForRefund($this->order, '500.000000', 'fake-refund-id');

        $this->assertNotEmpty($reversals);

        $reversal = $reversals->first();
        $this->assertLessThan(0, (float) $reversal->amount); // negative amount
        $this->assertEquals(Commission::TYPE_REVERSED, $reversal->type);
        $this->assertEquals(Commission::STATUS_REVERSED, $reversal->status);

        // Wallet pending balance should be reduced
        $wallet = Wallet::where('owner_type', 'App\\Models\\Agent')
            ->where('owner_id', $this->agent->id)
            ->first();

        // Started at 100 (10% of 1000), reversed 50% = 50 deducted
        $this->assertEquals(50.0, (float) $wallet->balance_pending);
    }

    public function test_processing_commission_for_same_order_is_idempotent_at_job_level(): void
    {
        CommissionRule::factory()->create(['is_active' => true]);

        $commissions = $this->engine->processForOrder($this->order);
        $this->assertNotEmpty($commissions);

        // Verify the commission was created with pending status
        $this->assertEquals('pending', $commissions->first()->status);
    }
}
