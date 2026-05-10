<?php

namespace App\Jobs;

use App\Domain\Settlement\SettlementService;
use App\Models\Settlement;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ProcessSettlementJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries     = 5;
    public int $backoff   = 120;
    public int $uniqueFor = 600;

    public function __construct(private readonly Settlement $settlement)
    {
        $this->onQueue('settlements');
    }

    public function uniqueId(): string
    {
        return 'settlement:' . $this->settlement->id;
    }

    public function handle(SettlementService $service): void
    {
        Log::info("Processing settlement {$this->settlement->id}");
        $service->processSettlement($this->settlement);
    }

    public function failed(\Throwable $exception): void
    {
        Log::error("ProcessSettlementJob permanently failed for settlement {$this->settlement->id}", [
            'error' => $exception->getMessage(),
        ]);
    }

}
