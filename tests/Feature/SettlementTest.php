<?php

namespace Tests\Feature;

use App\Domain\Commission\CommissionEngine;
use App\Domain\Settlement\SettlementService;
use App\Domain\Wallet\WalletService;
use App\Jobs\CreateSettlementBatchJob;
use App\Models\Agent;
use App\Models\Commission;
use App\Models\CommissionRule;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Settlement;
use App\Models\User;
use App\Models\Vendor;
use App\Models\Wallet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SettlementTest extends TestCase
{
    use RefreshDatabase;

    private SettlementService $settlementService;
    private CommissionEngine $commissionEngine;
    private WalletService $walletService;
    private Vendor $vendor;
    private Agent $agent;

    protected function setUp(): void
    {
        parent::setUp();
        $this->settlementService = app(SettlementService::class);
        $this->commissionEngine  = app(CommissionEngine::class);
        $this->walletService     = app(WalletService::class);

        $this->vendor = Vendor::factory()->create();
        $this->agent  = Agent::factory()->create();

        CommissionRule::factory()->create([
            'scope_type' => CommissionRule::SCOPE_GLOBAL,
            'rate'       => '10.000000',
            'is_active'  => true,
        ]);
    }

    public function test_settlement_batch_processes_commissions_and_updates_wallet_balances(): void
    {
        $order = Order::factory()->create([
            'vendor_id'    => $this->vendor->id,
            'agent_id'     => $this->agent->id,
            'total_amount' => '1000.000000',
            'status'       => 'completed',
            'created_at'   => now()->subDay(),
        ]);

        OrderItem::factory()->create([
            'order_id'    => $order->id,
            'name'        => 'Item',
            'quantity'    => 1,
            'unit_price'  => '1000.000000',
            'total_price' => '1000.000000',
        ]);

        $this->commissionEngine->processForOrder($order);

        Commission::where('order_id', $order->id)->update(['status' => Commission::STATUS_APPROVED]);

        $periodStart = now()->subDays(2);
        $periodEnd   = now();

        $batch = $this->settlementService->createBatch($periodStart, $periodEnd);

        $this->assertEquals(1, $batch->total_settlements);

        $settlement = $batch->settlements()->first();
        $this->assertNotNull($settlement);
        $this->assertEquals(100.0, (float) $settlement->gross_amount); // 10% of 1000

        $this->settlementService->processSettlement($settlement);

        $settlement->refresh();
        $this->assertEquals(Settlement::STATUS_COMPLETED, $settlement->status);

        $wallet = Wallet::where('owner_type', 'App\\Models\\Agent')
            ->where('owner_id', $this->agent->id)
            ->first();

        $this->assertNotNull($wallet);
        // gross was 100, fee is 2% = 2, net = 98
        $this->assertEquals(98.0, (float) $wallet->balance_available);
        $this->assertEquals(0.0, (float) $wallet->balance_pending);
    }

    public function test_settlement_idempotency_key_prevents_duplicate_settlement_records(): void
    {
        $order = Order::factory()->create([
            'vendor_id'    => $this->vendor->id,
            'agent_id'     => $this->agent->id,
            'total_amount' => '500.000000',
            'status'       => 'completed',
            'created_at'   => now()->subDay(),
        ]);

        OrderItem::factory()->create([
            'order_id'    => $order->id,
            'name'        => 'Item',
            'quantity'    => 1,
            'unit_price'  => '500.000000',
            'total_price' => '500.000000',
        ]);

        $this->commissionEngine->processForOrder($order);
        Commission::where('order_id', $order->id)->update(['status' => Commission::STATUS_APPROVED]);

        $periodStart = now()->subDays(2);
        $periodEnd   = now();

        // Create batch twice — should not create duplicate settlements
        $this->settlementService->createBatch($periodStart, $periodEnd);
        $this->settlementService->createBatch($periodStart, $periodEnd);

        $totalSettlements = Settlement::where('agent_id', $this->agent->id)->count();
        $this->assertEquals(1, $totalSettlements);
    }

    public function test_settlement_fails_gracefully_with_retry_on_error(): void
    {
        $settlement = Settlement::factory()->create([
            'agent_id'        => $this->agent->id,
            'gross_amount'    => '100.000000',
            'fee_amount'      => '2.000000',
            'net_amount'      => '98.000000',
            'status'          => Settlement::STATUS_PENDING,
            'type'            => Settlement::TYPE_AGENT_COMMISSION,
            'idempotency_key' => 'test-settlement-fail-001',
            'period_start'    => now()->subDays(7),
            'period_end'      => now()->subDay(),
        ]);

        // Wallet doesn't have enough pending balance — debit will fail
        try {
            $this->settlementService->processSettlement($settlement);
        } catch (\Throwable $e) {
            // Expected to fail
        }

        $settlement->refresh();
        $this->assertEquals(Settlement::STATUS_FAILED, $settlement->status);
        $this->assertNotEmpty($settlement->failure_reason);
    }

    public function test_settlement_api_trigger_dispatches_batch_job(): void
    {
        Queue::fake();

        $user  = User::factory()->create();
        $token = $user->createToken('test')->plainTextToken;

        $response = $this->withToken($token)->postJson('/api/settlements/trigger', [
            'period_start' => now()->subDays(7)->toDateString(),
            'period_end'   => now()->subDay()->toDateString(),
        ]);

        $response->assertStatus(202);
        Queue::assertPushed(CreateSettlementBatchJob::class);
    }
}
