<?php

namespace App\Observers;

use App\Models\HazardReport;
use Illuminate\Database\Eloquent\Model;

/** @extends SapActivityObserver<HazardReport> */
class HazardReportObserver extends SapActivityObserver
{
    protected const SAP_FIELDS = ['reporter_id', 'reported_at', 'status', 'verified_at', 'deleted_at'];

    protected const TRIGGER = 'auto_hazard';

    protected function recipients(Model $source): array
    {
        if ($source->verified_at === null && ! in_array($source->status, HazardReport::PUBLIC_STATUSES, true)) {
            return [];
        }

        return [$source->reporter_id => $source->reported_at];
    }
}
