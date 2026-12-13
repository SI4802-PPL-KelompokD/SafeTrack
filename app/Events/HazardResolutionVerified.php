<?php

namespace App\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

class HazardResolutionVerified implements ShouldDispatchAfterCommit
{
    public function __construct(
        public readonly int $reportId,
        public readonly int $resolutionId,
        public readonly int $reporterId,
        public readonly int $submitterId,
        public readonly string $decision,
    ) {}
}
