<?php

namespace App\Http\Controllers\Api;

use App\Domain\Refund\RefundService;
use App\Exceptions\RefundNotAllowedException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\CreateRefundRequest;
use App\Http\Resources\RefundResource;
use App\Jobs\ProcessRefundJob;
use App\Models\Order;
use App\Models\Refund;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RefundController extends Controller
{
    public function __construct(private readonly RefundService $refundService) {}

    public function index(Request $request): JsonResponse
    {
        $refunds = Refund::with('order')
            ->when($request->order_id, fn ($q) => $q->where('order_id', $request->order_id))
            ->when($request->status, fn ($q) => $q->where('status', $request->status))
            ->orderByDesc('created_at')
            ->cursorPaginate(25);

        return response()->json(['data' => RefundResource::collection($refunds)]);
    }

    public function store(CreateRefundRequest $request, Order $order): JsonResponse
    {
        // Idempotency check
        if ($request->idempotency_key) {
            $existing = Refund::where('idempotency_key', $request->idempotency_key)->first();
            if ($existing) {
                return response()->json(['data' => new RefundResource($existing), 'idempotent' => true], 201);
            }
        }

        try {
            $refund = $this->refundService->initiateRefund(
                order:           $order,
                requestedAmount: (string) $request->validated('amount'),
                reason:          $request->validated('reason'),
                requestedBy:     $request->user()->id,
                lineItems:       $request->validated('line_items'),
                notes:           $request->validated('notes'),
                idempotencyKey:  $request->validated('idempotency_key'),
            );

            // Auto-approve and process asynchronously
            // In a real system: approval might require a manual step or threshold check
            $refund->update(['status' => Refund::STATUS_APPROVED]);
            ProcessRefundJob::dispatch($refund)->onQueue('refunds');

        } catch (RefundNotAllowedException $e) {
            return response()->json([
                'message' => $e->getMessage(),
                'error'   => 'refund_not_allowed',
            ], 422);
        }

        return response()->json(['data' => new RefundResource($refund)], 201);
    }

    public function show(Refund $refund): JsonResponse
    {
        return response()->json(['data' => new RefundResource($refund->load('order'))]);
    }
}
