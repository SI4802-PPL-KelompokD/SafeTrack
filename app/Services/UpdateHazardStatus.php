<?php

namespace App\Services;

use App\Events\HazardStatusUpdated;
use App\Models\HazardReport;
use App\Models\HazardStatusHistory;
use App\Models\ResolutionPhoto;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class UpdateHazardStatus
{
    public function __construct(
        private HazardClaimService $claimService,
        private AuditLogger $auditLogger,
    ) {}

    public function handle(HazardReport $report, User $actor, string $status, string $reason): void
    {
        DB::transaction(function () use ($report, $actor, $status, $reason): void {
            $report = HazardReport::query()->lockForUpdate()->findOrFail($report->id);
            Gate::forUser($actor)->authorize('updateStatus', $report);

            $fromStatus = $report->status;
            if ($status !== $report->nextStatus()) {
                throw ValidationException::withMessages(['status' => 'Perubahan status ini tidak diizinkan.']);
            }

            if ($status === HazardReport::STATUS_CLOSED && ! $this->hasAcceptedEvidence($report)) {
                throw ValidationException::withMessages([
                    'status' => 'Laporan hanya dapat diselesaikan jika pengajuan yang disetujui memiliki foto bukti yang valid.',
                ]);
            }

            $before = $report->only(['status', 'assigned_admin_id', 'closed_at']);
            $this->claimService->claim($report->id, $actor);
            $report->refresh();

            $changedAt = now();
            $report->status = $status;
            $report->closed_at = $status === HazardReport::STATUS_CLOSED ? $changedAt : null;

            $history = new HazardStatusHistory([
                'from_status' => $fromStatus,
                'to_status' => $status,
                'actor_id' => $actor->id,
                'reason' => $reason,
                'created_at' => $changedAt,
            ]);

            if (! $report->save() || $report->histories()->save($history) === false) {
                throw new RuntimeException('Perubahan status atau riwayat laporan gagal disimpan.');
            }

            $this->auditLogger->log($actor, 'update_status', $report, $before, [
                ...$report->only(['status', 'assigned_admin_id', 'closed_at']),
                'history_id' => $history->id,
                'reason' => $reason,
            ]);

            event(new HazardStatusUpdated($report->id, $history->id, $report->reporter_id, $fromStatus, $status));
        }, 3);
    }

    private function hasAcceptedEvidence(HazardReport $report): bool
    {
        return ResolutionPhoto::query()
            ->whereHas('resolution', fn ($query) => $query
                ->where('hazard_report_id', $report->id)
                ->where('status', 'accepted'))
            ->whereIn('mime_type', ['image/jpeg', 'image/png'])
            ->where('size_bytes', '>', 0)
            ->get()
            ->contains(function (ResolutionPhoto $photo): bool {
                $disk = Storage::disk($photo->disk);

                return $disk->fileExists($photo->path)
                    && $disk->size($photo->path) > 0
                    && $disk->mimeType($photo->path) === $photo->mime_type;
            });
    }
}
