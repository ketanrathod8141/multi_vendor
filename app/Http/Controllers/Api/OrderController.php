<?php

namespace App\Http\Controllers\Api;

use App\Domain\Order\OrderService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\CreateOrderRequest;
use App\Http\Resources\CommissionResource;
use App\Http\Resources\OrderResource;
use App\Models\Commission;
use App\Models\Order;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OrderController extends Controller
{
    public function __construct(private readonly OrderService $orderService) {}

    public function index(Request $request): JsonResponse
    {
        $orders = Order::with(['vendor', 'agent'])
            ->when($request->vendor_id, fn ($q) => $q->where('vendor_id', $request->vendor_id))
            ->when($request->agent_id, fn ($q) => $q->where('agent_id', $request->agent_id))
            ->when($request->status, fn ($q) => $q->where('status', $request->status))
            ->orderByDesc('created_at')
            ->cursorPaginate(25); // cursor pagination for large datasets — no COUNT(*) overhead

        return response()->json([
            'data'  => OrderResource::collection($orders),
            'links' => [
                'next_cursor' => $orders->nextCursor()?->encode(),
                'prev_cursor' => $orders->previousCursor()?->encode(),
            ],
        ]);
    }

    public function store(CreateOrderRequest $request): JsonResponse
    {
        // Idempotency: if client sends same key twice, return the same order
        if ($request->idempotency_key) {
            $existing = Order::where('idempotency_key', $request->idempotency_key)->first();
            if ($existing) {
                return response()->json([
                    'data'    => new OrderResource($existing->load(['vendor', 'agent', 'items'])),
                    'idempotent' => true,
                ], 200);
            }
        }

        try {
            $order = $this->orderService->createOrder($request->validated(), $request->user()->id);
        } catch (UniqueConstraintViolationException $e) {
            // Race condition: two simultaneous requests with same idempotency_key
            $existing = Order::where('idempotency_key', $request->idempotency_key)->firstOrFail();
            return response()->json(['data' => new OrderResource($existing), 'idempotent' => true], 200);
        }

        return response()->json(['data' => new OrderResource($order)], 201);
    }

    public function show(Order $order): JsonResponse
    {
        return response()->json([
            'data' => new OrderResource($order->load(['vendor', 'agent', 'items'])),
        ]);
    }

    public function commissions(Order $order): JsonResponse
    {
        $commissions = $order->commissions()
            ->with(['agent', 'commissionRule'])
            ->orderByDesc('created_at')
            ->get();

        return response()->json([
            'data' => CommissionResource::collection($commissions),
        ]);
    }
}
