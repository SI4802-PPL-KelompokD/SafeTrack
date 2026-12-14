<?php

namespace App\Services;

use App\Events\HazardResolutionVerified;
use App\Models\HazardReport;
use App\Models\HazardResolution;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class VerifyHazardResolution
{
    public function __construct(private HazardClaimService $claimService) {}

    /** @param array{decision: string, review_notes: string} $verification */
    public function handle(HazardReport $report, HazardResolution $resolution, User $actor, array $verification): void
    {
        $decision = $verification['decision'];
        $reviewNotes = $verification['review_notes'];

        DB::transaction(function () use ($report, $resolution, $actor, $decision, $reviewNotes): void {
            $report = HazardReport::query()->lockForUpdate()->findOrFail($report->id);
            Gate::forUser($actor)->authorize('verifyResolution', $report);

            $resolution = $report->resolutions()->lockForUpdate()->findOrFail($resolution->id);

            if ($resolution->status !== HazardResolution::STATUS_PENDING) {
                throw ValidationException::withMessages(['resolution' => 'Pengajuan penyelesaian ini sudah diverifikasi.']);
            }

            $this->claimService->claim($report->id, $actor);

            $saved = $resolution->update([
                'status' => $decision,
                'review_notes' => $reviewNotes,
                'reviewed_by' => $actor->id,
                'reviewed_at' => now(),
            ]);

            if (! $saved) {
                throw new RuntimeException('Hasil verifikasi penyelesaian gagal disimpan.');
            }

            event(new HazardResolutionVerified(
                reportId: $report->id,
                resolutionId: $resolution->id,
                reporterId: $report->reporter_id,
                submitterId: $resolution->submitted_by,
                decision: $decision,
            ));
        }, 3);
    }
}
