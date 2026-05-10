<?php

namespace App\Http\Controllers\Api;

use App\Domain\Settlement\SettlementService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\TriggerSettlementRequest;
use App\Http\Resources\SettlementResource;
use App\Jobs\CreateSettlementBatchJob;
use App\Models\Agent;
use App\Models\Settlement;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SettlementController extends Controller
{
    public function __construct(private readonly SettlementService $settlementService) {}

    public function index(Request $request): JsonResponse
    {
        $settlements = Settlement::with('agent')
            ->when($request->agent_id, fn ($q) => $q->where('agent_id', $request->agent_id))
            ->when($request->status, fn ($q) => $q->where('status', $request->status))
            ->orderByDesc('created_at')
            ->cursorPaginate(25);

        return response()->json(['data' => SettlementResource::collection($settlements)]);
    }

    public function show(Settlement $settlement): JsonResponse
    {
        return response()->json([
            'data' => new SettlementResource($settlement->load(['agent', 'commissions'])),
        ]);
    }

    public function trigger(TriggerSettlementRequest $request): JsonResponse
    {
        $periodStart = Carbon::parse($request->validated('period_start'))->startOfDay();
        $periodEnd   = Carbon::parse($request->validated('period_end'))->endOfDay();

        // Dispatch batch creation job — asynchronous
        // Returns immediately; batch processed in background
        CreateSettlementBatchJob::dispatch($periodStart, $periodEnd)->onQueue('settlements');

        return response()->json([
            'message' => 'Settlement batch queued for processing.',
            'period'  => [
                'start' => $periodStart->toISOString(),
                'end'   => $periodEnd->toISOString(),
            ],
        ], 202);
    }

    public function agentHistory(Agent $agent, Request $request): JsonResponse
    {
        $settlements = $agent->settlements()
            ->when($request->status, fn ($q) => $q->where('status', $request->status))
            ->orderByDesc('created_at')
            ->cursorPaginate(25);

        return response()->json(['data' => SettlementResource::collection($settlements)]);
    }
}
