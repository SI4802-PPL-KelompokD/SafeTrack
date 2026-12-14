<?php

namespace App\Observers;

use App\Jobs\CalculateSapForUserJob;
use App\Models\HazardResolution;
use Illuminate\Support\Facades\DB;

/**
 * UC-25: Trigger perhitungan SAP otomatis saat penyelesaian laporan bahaya diterima.
 */
class HazardResolutionObserver
{
    public function created(HazardResolution $resolution): void
    {
        if ($resolution->status === HazardResolution::STATUS_ACCEPTED) {
            $this->dispatchCalculation($resolution);
        }
    }

    public function updated(HazardResolution $resolution): void
    {
        if ($resolution->wasChanged('status') && $resolution->status === HazardResolution::STATUS_ACCEPTED) {
            $this->dispatchCalculation($resolution);
        }
    }

    private function dispatchCalculation(HazardResolution $resolution): void
    {
        $submitterId = $resolution->submitted_by;
        $period = ($resolution->submitted_at ?? $resolution->created_at)->format('Y-m-01');

        DB::afterCommit(fn () => CalculateSapForUserJob::dispatch($submitterId, 'auto_resolution', $period));
    }
}
