<?php

use App\Jobs\CreateSettlementBatchJob;
use Carbon\Carbon;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Automated weekly settlement: every Monday at 02:00
// Covers the previous week (Mon-Sun)
Schedule::call(function () {
    $periodEnd   = Carbon::now()->startOfWeek()->subSecond(); // end of last Sunday
    $periodStart = $periodEnd->copy()->startOfWeek()->subWeek(); // start of last Monday

    CreateSettlementBatchJob::dispatch($periodStart, $periodEnd)
        ->onQueue('settlements');
})->weeklyOn(1, '02:00')->name('weekly-settlement-batch')->withoutOverlapping(60);

// Clean up expired idempotency keys daily
Schedule::call(function () {
    \App\Models\IdempotencyKey::where('expires_at', '<', now())->delete();
})->daily()->name('cleanup-idempotency-keys');
