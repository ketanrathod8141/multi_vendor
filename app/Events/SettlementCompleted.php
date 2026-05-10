<?php

namespace App\Events;

use App\Models\Settlement;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class SettlementCompleted
{
    use Dispatchable, SerializesModels;

    public function __construct(public readonly Settlement $settlement) {}
}
