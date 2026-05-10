<?php

namespace Tests\Feature;

use App\Domain\Commission\CommissionEngine;
use App\Domain\Refund\RefundService;
use App\Domain\Wallet\WalletService;
use App\Exceptions\RefundNotAllowedException;
use App\Models\Agent;
use App\Models\Commission;
use App\Models\CommissionRule;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Refund;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class RefundTest extends TestCase
{
    use RefreshDatabase;

    private RefundService $refundService;
    private CommissionEngine $commissionEngine;
    private WalletService $walletService;
    private Vendor $vendor;
    private Agent $agent;
    private Order $order;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->refundService    = app(RefundService::class);
        $this->commissionEngine = app(CommissionEngine::class);
        $this->walletService    = app(WalletService::class);

        $this->user   = User::factory()->create();
        $this->vendor = Vendor::factory()->create();
        $this->agent  = Agent::factory()->create();

        $this->order = Order::factory()->create([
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

        CommissionRule::factory()->create([
            'scope_type' => CommissionRule::SCOPE_GLOBAL,
            'rate'       => '10.000000',
            'is_active'  => true,
        ]);

        $this->commissionEngine->processForOrder($this->order);
    }

    public function test_full_refund_reverses_all_commissions_and_updates_order_status(): void
    {
        $refund = $this->refundService->initiateRefund(
            order:           $this->order,
            requestedAmount: '1000.000000',
            reason:          'customer_request',
            requestedBy:     $this->user->id,
            idempotencyKey:  'refund-full-001',
        );

        $refund->update(['status' => Refund::STATUS_APPROVED]);
        $this->refundService->approveAndProcess($refund);

        $this->order->refresh();
        $this->assertEquals('refunded', $this->order->status);
        $this->assertEquals(1000.0, (float) $this->order->refunded_amount);

        $reversals = Commission::where('order_id', $this->order->id)
            ->where('type', Commission::TYPE_REVERSED)
            ->get();

        $this->assertNotEmpty($reversals);
    }

    public function test_partial_refund_reverses_proportional_commissions(): void
    {
        $refund = $this->refundService->initiateRefund(
            order:           $this->order,
            requestedAmount: '300.000000',
            reason:          'product_defect',
            requestedBy:     $this->user->id,
            idempotencyKey:  'refund-partial-001',
        );

        $refund->update(['status' => Refund::STATUS_APPROVED]);
        $this->refundService->approveAndProcess($refund);

        $this->order->refresh();
        $this->assertEquals('partially_refunded', $this->order->status);
        $this->assertEquals(300.0, (float) $this->order->refunded_amount);

        // Commission reversal should be 30% of 100 = 30
        $reversals = Commission::where('order_id', $this->order->id)
            ->where('type', Commission::TYPE_REVERSED)
            ->sum('amount');

        $this->assertEquals(30.0, (float) abs($reversals)); // 30% of 10% commission on 1000
    }

    public function test_cannot_refund_more_than_order_total(): void
    {
        $this->expectException(RefundNotAllowedException::class);

        $this->refundService->initiateRefund(
            order:           $this->order,
            requestedAmount: '1500.000000', // more than order total
            reason:          'fraud',
            requestedBy:     $this->user->id,
            idempotencyKey:  'refund-overflow-001',
        );
    }

    public function test_cannot_refund_a_non_refundable_order(): void
    {
        $this->expectException(RefundNotAllowedException::class);

        $this->order->update(['status' => 'pending']);

        $this->refundService->initiateRefund(
            order:           $this->order,
            requestedAmount: '100.000000',
            reason:          'other',
            requestedBy:     $this->user->id,
            idempotencyKey:  'refund-pending-001',
        );
    }

    public function test_duplicate_refund_idempotency_key_returns_existing_refund_via_api(): void
    {
        Queue::fake();

        $user  = User::factory()->create();
        $token = $user->createToken('test')->plainTextToken;

        $payload = [
            'amount'          => 100,
            'reason'          => 'customer_request',
            'idempotency_key' => 'api-refund-idem-001',
        ];

        $response1 = $this->withToken($token)
            ->postJson("/api/orders/{$this->order->id}/refunds", $payload);

        $response2 = $this->withToken($token)
            ->postJson("/api/orders/{$this->order->id}/refunds", $payload);

        $response1->assertStatus(201);
        $response2->assertStatus(201); // idempotent — same data, not 422

        $this->assertEquals($response1->json('data.id'), $response2->json('data.id'));
    }

    public function test_cannot_process_refund_twice_status_guard(): void
    {
        $this->expectException(RefundNotAllowedException::class);

        $refund = $this->refundService->initiateRefund(
            order:           $this->order,
            requestedAmount: '100.000000',
            reason:          'customer_request',
            requestedBy:     $this->user->id,
            idempotencyKey:  'double-process-001',
        );

        $refund->update(['status' => Refund::STATUS_APPROVED]);
        $this->refundService->approveAndProcess($refund);

        $refund->refresh();
        $this->assertEquals(Refund::STATUS_COMPLETED, $refund->status);

        // Attempting to process again should throw (status is now completed, not approved)
        $this->refundService->approveAndProcess($refund);
    }
}
