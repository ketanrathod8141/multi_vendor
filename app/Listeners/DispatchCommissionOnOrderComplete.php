<?php

namespace App\Listeners;

use App\Events\OrderCompleted;
use App\Jobs\ProcessCommissionJob;

class DispatchCommissionOnOrderComplete
{
    public function handle(OrderCompleted $event): void
    {
        // Async processing: commission calculation is non-blocking.
        // Order API returns immediately; commissions are processed in background.
        // Delay of 5s prevents processing before the DB transaction fully commits
        // (important on replicated databases where reads may hit a replica).
        ProcessCommissionJob::dispatch($event->order)
            ->onQueue('commissions')
            ->delay(now()->addSeconds(5));
    }
}
