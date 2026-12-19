<?php

namespace App\Observers;

use App\Models\DailyInspection;
use Illuminate\Database\Eloquent\Model;

/** @extends SapActivityObserver<DailyInspection> */
class DailyInspectionObserver extends SapActivityObserver
{
    protected const SAP_FIELDS = ['inspector_id', 'inspection_date', 'reviewed_at', 'status'];

    protected const TRIGGER = 'auto_inspection';

    protected function recipients(Model $source): array
    {
        return in_array($source->status, DailyInspection::SAP_STATUSES, true)
            ? [$source->inspector_id => $source->inspection_date]
            : [];
    }
}
