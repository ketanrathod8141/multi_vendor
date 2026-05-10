<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\WalletResource;
use App\Models\Agent;
use App\Models\Vendor;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WalletController extends Controller
{
    public function agentWallet(Agent $agent): JsonResponse
    {
        $wallet = Wallet::where('owner_type', 'App\\Models\\Agent')
            ->where('owner_id', $agent->id)
            ->firstOrFail();

        return response()->json(['data' => new WalletResource($wallet)]);
    }

    public function vendorWallet(Vendor $vendor): JsonResponse
    {
        $wallet = Wallet::where('owner_type', 'App\\Models\\Vendor')
            ->where('owner_id', $vendor->id)
            ->firstOrFail();

        return response()->json(['data' => new WalletResource($wallet)]);
    }

    public function transactions(Request $request, Wallet $wallet): JsonResponse
    {
        $transactions = $wallet->transactions()
            ->when($request->category, fn ($q) => $q->where('category', $request->category))
            ->when($request->type, fn ($q) => $q->where('type', $request->type))
            ->when($request->from, fn ($q) => $q->where('created_at', '>=', $request->from))
            ->when($request->to, fn ($q) => $q->where('created_at', '<=', $request->to))
            ->orderByDesc('created_at')
            ->cursorPaginate(50);

        return response()->json([
            'data' => $transactions->map(fn (WalletTransaction $tx) => [
                'id'             => $tx->id,
                'type'           => $tx->type,
                'category'       => $tx->category,
                'amount'         => $tx->amount,
                'balance_before' => $tx->balance_before,
                'balance_after'  => $tx->balance_after,
                'description'    => $tx->description,
                'created_at'     => $tx->created_at->toISOString(),
            ]),
            'links' => [
                'next_cursor' => $transactions->nextCursor()?->encode(),
            ],
        ]);
    }

    public function reconcile(Wallet $wallet): JsonResponse
    {
        // Reconciliation endpoint: compares cached balance vs ledger sum
        // Useful for auditing and detecting any discrepancies
        return response()->json([
            'wallet_id' => $wallet->id,
            'cached_balance' => [
                'pending'   => $wallet->balance_pending,
                'available' => $wallet->balance_available,
                'on_hold'   => $wallet->balance_on_hold,
            ],
            'ledger_computed' => [
                'pending'   => $wallet->computedBalance('pending'),
                'available' => $wallet->computedBalance('available'),
                'on_hold'   => $wallet->computedBalance('on_hold'),
            ],
        ]);
    }
}
