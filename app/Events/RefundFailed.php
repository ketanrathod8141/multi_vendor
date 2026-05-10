<?php

namespace App\Events;

use App\Models\Refund;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class RefundFailed
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly Refund $refund,
        public readonly \Throwable $exception,
    ) {}
}
