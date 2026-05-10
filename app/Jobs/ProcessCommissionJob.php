<?php

namespace App\Jobs;

use App\Domain\Commission\CommissionEngine;
use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ProcessCommissionJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // ShouldBeUnique: prevents duplicate commission jobs for the same order in the queue.
    // If a retry fires before the first attempt completes, the second won't run.
    // uniqueId is the guarantee — Horizon uses Redis to track in-flight unique job keys.

    public int $tries   = 3;
    public int $backoff = 60;

    public function __construct(private readonly Order $order)
    {
        $this->onQueue('commissions');
    }

    public function uniqueId(): string
    {
        return 'commission:' . $this->order->id;
    }

    public function handle(CommissionEngine $engine): void
    {
        if ($this->order->status !== 'completed') {
            Log::info("Skipping commission for non-completed order {$this->order->id}");
            return;
        }

        $commissions = $engine->processForOrder($this->order);

        Log::info("Processed {$commissions->count()} commissions for order {$this->order->id}");
    }

    public function failed(\Throwable $exception): void
    {
        Log::error("ProcessCommissionJob failed for order {$this->order->id}", [
            'error' => $exception->getMessage(),
        ]);
    }

}
