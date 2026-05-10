<?php

use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\RefundController;
use App\Http\Controllers\Api\SettlementController;
use App\Http\Controllers\Api\WalletController;
use Illuminate\Support\Facades\Route;

// All routes require authentication via Sanctum token
// Rate limiting is applied at nginx/API gateway level in production
Route::middleware(['auth:sanctum'])->group(function () {

    // Orders
    Route::apiResource('orders', OrderController::class)->only(['index', 'store', 'show']);
    Route::get('orders/{order}/commissions', [OrderController::class, 'commissions'])
        ->name('orders.commissions');

    // Refunds
    Route::get('refunds', [RefundController::class, 'index'])->name('refunds.index');
    Route::post('orders/{order}/refunds', [RefundController::class, 'store'])->name('orders.refunds.store');
    Route::get('refunds/{refund}', [RefundController::class, 'show'])->name('refunds.show');

    // Wallets
    Route::get('agents/{agent}/wallet', [WalletController::class, 'agentWallet'])->name('agents.wallet');
    Route::get('vendors/{vendor}/wallet', [WalletController::class, 'vendorWallet'])->name('vendors.wallet');
    Route::get('wallets/{wallet}/transactions', [WalletController::class, 'transactions'])->name('wallets.transactions');
    Route::get('wallets/{wallet}/reconcile', [WalletController::class, 'reconcile'])->name('wallets.reconcile');

    // Settlements
    Route::get('settlements', [SettlementController::class, 'index'])->name('settlements.index');
    Route::get('settlements/{settlement}', [SettlementController::class, 'show'])->name('settlements.show');
    Route::post('settlements/trigger', [SettlementController::class, 'trigger'])->name('settlements.trigger');
    Route::get('agents/{agent}/settlements', [SettlementController::class, 'agentHistory'])->name('agents.settlements');
});
