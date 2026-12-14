<?php

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

class HazardStatusUpdated implements ShouldDispatchAfterCommit
{
    public function __construct(
        public readonly int $reportId,
        public readonly int $historyId,
        public readonly int $reporterId,
        public readonly string $fromStatus,
        public readonly string $toStatus,
    ) {}
}
