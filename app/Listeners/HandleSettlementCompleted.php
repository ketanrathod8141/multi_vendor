<?php

namespace App\Listeners;

use App\Events\SettlementCompleted;
use App\Models\PayoutBatch;
use Illuminate\Support\Facades\Log;

class HandleSettlementCompleted
{
    public function handle(SettlementCompleted $event): void
    {
        $settlement = $event->settlement;

        Log::info("Settlement completed", [
            'settlement_id' => $settlement->id,
            'agent_id'      => $settlement->agent_id,
            'net_amount'    => $settlement->net_amount,
        ]);

        // Check if the entire payout batch is now complete
        if ($settlement->payout_batch_id) {
            $batch = PayoutBatch::find($settlement->payout_batch_id);
            if ($batch && $batch->isComplete()) {
                $batch->update([
                    'status'       => $batch->failed_settlements > 0 ? 'partial' : 'completed',
                    'completed_at' => now(),
                ]);

                Log::info("Payout batch {$batch->reference} completed", [
                    'processed' => $batch->processed_settlements,
                    'failed'    => $batch->failed_settlements,
                    'total'     => $batch->total_settlements,
                ]);
            }
        }
    }
}
