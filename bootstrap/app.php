<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        //
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->render(function (\App\Exceptions\InsufficientBalanceException $e, $request) {
            return response()->json(['message' => $e->getMessage(), 'error' => 'insufficient_balance'], 422);
        });

        $exceptions->render(function (\App\Exceptions\WalletFrozenException $e, $request) {
            return response()->json(['message' => $e->getMessage(), 'error' => 'wallet_frozen'], 403);
        });

        $exceptions->render(function (\App\Exceptions\RefundNotAllowedException $e, $request) {
            return response()->json(['message' => $e->getMessage(), 'error' => 'refund_not_allowed'], 422);
        });
    })->create();
