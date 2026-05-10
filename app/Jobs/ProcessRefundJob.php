<?php

namespace App\Jobs;

use App\Domain\Refund\RefundService;
use App\Models\Refund;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ProcessRefundJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 3;
    public int $backoff = 60;

    public function __construct(private readonly Refund $refund)
    {
        $this->onQueue('refunds');
    }

    public function uniqueId(): string
    {
        return 'refund:' . $this->refund->id;
    }

    public function handle(RefundService $service): void
    {
        Log::info("Processing refund {$this->refund->id}");
        $service->approveAndProcess($this->refund);
    }

    public function failed(\Throwable $exception): void
    {
        $this->refund->update([
            'status'         => Refund::STATUS_FAILED,
            'failure_reason' => $exception->getMessage(),
        ]);

        Log::error("ProcessRefundJob failed for refund {$this->refund->id}", [
            'error' => $exception->getMessage(),
        ]);
    }

}
