<?php

namespace App\Providers;

use App\Domain\Commission\CommissionEngine;
use App\Domain\Commission\Strategies\CategoryPercentageStrategy;
use App\Domain\Commission\Strategies\FixedStrategy;
use App\Domain\Commission\Strategies\PercentageStrategy;
use App\Domain\Commission\Strategies\TieredStrategy;
use App\Domain\Wallet\WalletService;
use App\Events\CommissionCalculated;
use App\Events\OrderCompleted;
use App\Events\RefundCompleted;
use App\Events\SettlementCompleted;
use App\Events\SettlementFailed;
use App\Listeners\DispatchCommissionOnOrderComplete;
use App\Listeners\HandleSettlementCompleted;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // CommissionEngine requires concrete Strategy instances injected.
        // Binding in the container allows test overriding without touching engine code.
        $this->app->singleton(CommissionEngine::class, function ($app) {
            return new CommissionEngine(
                $app->make(WalletService::class),
                new PercentageStrategy(),
                new FixedStrategy(),
                new TieredStrategy(),
                new CategoryPercentageStrategy(),
            );
        });

        $this->app->singleton(WalletService::class);
    }

    public function boot(): void
    {
        Event::listen(OrderCompleted::class, DispatchCommissionOnOrderComplete::class);
        Event::listen(SettlementCompleted::class, HandleSettlementCompleted::class);
    }
}
