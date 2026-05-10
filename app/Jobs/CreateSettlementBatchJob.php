<?php

namespace App\Jobs;

use App\Domain\Settlement\SettlementService;
use App\Models\PayoutBatch;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class CreateSettlementBatchJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public function __construct(
        private readonly Carbon $periodStart,
        private readonly Carbon $periodEnd,
    ) {
        $this->onQueue('settlements');
    }

    public function uniqueId(): string
    {
        // One batch creation per period — prevents scheduler double-firing
        return 'batch:' . $this->periodStart->timestamp . ':' . $this->periodEnd->timestamp;
    }

    public function handle(SettlementService $service): void
    {
        $batch = $service->createBatch($this->periodStart, $this->periodEnd);

        Log::info("Created payout batch {$batch->reference} with {$batch->total_settlements} settlements");

        // Dispatch individual settlement jobs via batch
        $batch->settlements()->where('status', 'pending')->each(function ($settlement) {
            ProcessSettlementJob::dispatch($settlement)->onQueue('settlements');
        });
    }

}
