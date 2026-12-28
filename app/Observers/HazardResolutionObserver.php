<?php

namespace App\Observers;

use App\Models\HazardResolution;
use Illuminate\Database\Eloquent\Model;

/** @extends SapActivityObserver<HazardResolution> */
class HazardResolutionObserver extends SapActivityObserver
{
    protected const SAP_FIELDS = ['submitted_by', 'submitted_at', 'reviewed_at', 'status'];

    protected const TRIGGER = 'auto_resolution';

    protected function recipients(Model $source): array
    {
        return $source->status === HazardResolution::STATUS_ACCEPTED
            ? [$source->submitted_by => $source->submitted_at ?? $source->created_at]
            : [];
    }
}
