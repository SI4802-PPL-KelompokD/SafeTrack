<?php

namespace App\Observers;

use App\Models\DailyInspection;
use App\Models\HazardReport;
use App\Models\HazardResolution;
use App\Services\AutomaticNotificationService;

class AutomaticNotificationObserver
{
    public function __construct(private AutomaticNotificationService $notifications) {}

    public function created(HazardReport|HazardResolution|DailyInspection $model): void
    {
        if ($model instanceof HazardReport) {
            $this->notifications->schedule('hazard_created', $model->id);
        }

        if ($model instanceof HazardResolution) {
            $this->notifications->schedule('resolution_submitted', $model->id);
        }
    }

    public function updated(HazardReport|HazardResolution|DailyInspection $model): void
    {
        if ($model instanceof DailyInspection && $model->reviewed_at !== null
            && ($model->wasChanged('department_id') || $model->getOriginal('reviewed_at') === null)) {
            $this->notifications->schedule('inspection_follow_up', $model->id);
        }
    }
}
