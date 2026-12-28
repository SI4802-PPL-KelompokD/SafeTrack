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
    public function __construct(private HazardClaimService $claimService) {}

    /** @return list<string> */
    public function allowedStatuses(HazardReport $report): array
    {
        return match ($report->status) {
            HazardReport::STATUS_PENDING => [HazardReport::STATUS_OPEN],
            HazardReport::STATUS_OPEN => [HazardReport::STATUS_IN_PROGRESS, HazardReport::STATUS_CLOSED],
            HazardReport::STATUS_IN_PROGRESS => [HazardReport::STATUS_CLOSED],
            default => [],
        };
    }

    public function handle(HazardReport $report, User $actor, string $status): void
    {
        DB::transaction(function () use ($report, $actor, $status): void {
            $report = HazardReport::query()->lockForUpdate()->findOrFail($report->id);
            Gate::forUser($actor)->authorize('updateStatus', $report);
            $this->validateTransition($report, $status);

            if ($actor->role === 'admin') {
                $this->claimService->claim($report->id, $actor);
                $report->refresh();
            }

            $history = $this->persistStatusAndHistory($report, $actor->id, $status);

            event(new HazardStatusUpdated($report->id, $history->id, $report->reporter_id, $history->from_status, $status));
        }, 3);
    }

    private function validateTransition(HazardReport $report, string $status): void
    {
        if (! in_array($status, $this->allowedStatuses($report), true)) {
            throw ValidationException::withMessages(['status' => 'Perubahan status ini tidak diizinkan.']);
        }

        if ($status === HazardReport::STATUS_CLOSED && ! $this->hasAcceptedEvidence($report)) {
            throw ValidationException::withMessages([
                'status' => 'Laporan hanya dapat diselesaikan jika pengajuan yang disetujui memiliki foto bukti yang valid.',
            ]);
        }
    }

    private function persistStatusAndHistory(HazardReport $report, int $actorId, string $status): HazardStatusHistory
    {
        $changedAt = now();
        $history = new HazardStatusHistory([
            'from_status' => $report->status,
            'to_status' => $status,
            'actor_id' => $actorId,
            'created_at' => $changedAt,
        ]);

        $report->status = $status;
        $report->closed_at = $status === HazardReport::STATUS_CLOSED ? $changedAt : null;
        if ($status === HazardReport::STATUS_OPEN) {
            $report->verified_by = $actorId;
            $report->verified_at = $changedAt;
        }

        if (! $report->save() || $report->histories()->save($history) === false) {
            throw new RuntimeException('Perubahan status atau riwayat laporan gagal disimpan.');
        }

        return $history;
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
            ->contains($this->isValidEvidencePhoto(...));
    }

    private function isValidEvidencePhoto(ResolutionPhoto $photo): bool
    {
        $disk = Storage::disk($photo->disk);

        return $disk->fileExists($photo->path)
            && $disk->size($photo->path) > 0
            && $disk->mimeType($photo->path) === $photo->mime_type;
    }
}
