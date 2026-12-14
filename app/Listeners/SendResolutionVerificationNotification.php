<?php

namespace App\Listeners;

use App\Events\HazardResolutionVerified;
use App\Services\AutomaticNotificationService;

class SendResolutionVerificationNotification
{
    public function __construct(private AutomaticNotificationService $notifications) {}

    public function handle(HazardResolutionVerified $event): void
    {
        $this->notifications->schedule('resolution_verified', $event->resolutionId, ['decision' => $event->decision]);
    }
}
