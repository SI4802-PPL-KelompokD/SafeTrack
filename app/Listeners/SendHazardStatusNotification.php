<?php

namespace App\Listeners;

use App\Events\HazardStatusUpdated;
use App\Services\AutomaticNotificationService;

class SendHazardStatusNotification
{
    public function __construct(private AutomaticNotificationService $notifications) {}

    public function handle(HazardStatusUpdated $event): void
    {
        if ($event->fromStatus !== $event->toStatus) {
            $this->notifications->schedule('hazard_status_changed', $event->reportId, ['status' => $event->toStatus]);
        }
    }
}
