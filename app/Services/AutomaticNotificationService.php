<?php

namespace App\Services;

use App\Models\DailyInspection;
use App\Models\HazardReport;
use App\Models\HazardResolution;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class AutomaticNotificationService
{
    /** @param array<string, mixed> $context */
    public function schedule(string $type, int $entityId, array $context = []): void
    {
        DB::afterCommit(function () use ($type, $entityId, $context): void {
            try {
                $this->deliver($type, $entityId, $context);
            } catch (Throwable $exception) {
                Log::error('Notifikasi otomatis gagal diproses.', [
                    'notification_type' => $type,
                    'related_entity_id' => $entityId,
                    'reason' => $exception->getMessage(),
                ]);
            }
        });
    }

    /** @param array<string, mixed> $context */
    private function deliver(string $type, int $entityId, array $context): void
    {
        if ($type === 'inspection_follow_up') {
            $this->notifyInspection($entityId);

            return;
        }

        $resolution = in_array($type, ['resolution_submitted', 'resolution_verified'], true)
            ? HazardResolution::findOrFail($entityId) : null;
        $report = HazardReport::findOrFail($resolution?->hazard_report_id ?? $entityId);
        $title = match ($type) {
            'hazard_created' => 'Laporan bahaya baru',
            'hazard_status_changed' => 'Status laporan diperbarui',
            'resolution_submitted' => 'Pengajuan penyelesaian baru',
            'resolution_verified' => 'Hasil verifikasi penyelesaian',
        };
        $message = match ($type) {
            'hazard_created' => 'Laporan bahaya baru: '.$report->title.'.',
            'hazard_status_changed' => 'Status laporan '.$report->title.' berubah menjadi '.(HazardReport::STATUS_LABELS[$context['status']] ?? $context['status']).'.',
            'resolution_submitted' => 'Pengajuan penyelesaian untuk laporan '.$report->title.' menunggu verifikasi.',
            'resolution_verified' => 'Pengajuan penyelesaian laporan '.$report->title.' dinyatakan '.($context['decision'] === HazardResolution::STATUS_ACCEPTED ? 'Valid (Disetujui)' : 'Tidak Valid (Ditolak)').'.',
        };
        $recipientIds = match ($type) {
            'hazard_created' => $this->administrators(),
            'hazard_status_changed' => [$report->reporter_id],
            'resolution_submitted' => [$report->reporter_id, ...$this->administrators()],
            'resolution_verified' => [$report->reporter_id, $resolution->submitted_by],
        };
        $url = route('hazards.show', $report).($resolution ? '#pengajuan-'.$resolution->id : '');
        $this->store($recipientIds, $type, $entityId, $title, $message, $url, [
            'hazard_report_id' => $report->id,
            ...$context,
        ]);
    }

    /** @return list<int> */
    private function administrators(): array
    {
        return User::query()->where('is_active', true)
            ->whereIn('role', ['admin', 'super_admin'])->pluck('id')->all();
    }

    private function notifyInspection(int $inspectionId): void
    {
        $inspection = DailyInspection::with('answers.findings')->findOrFail($inspectionId);
        foreach ($inspection->answers as $answer) {
            foreach ($answer->findings as $finding) {
                if ($finding->status === 'closed' || $answer->answer !== 'no') {
                    continue;
                }

                $recipients = $finding->pic_id !== null
                    ? [(int) $finding->pic_id]
                    : User::query()->where('is_active', true)->where('role', 'employee')
                        ->where('department_id', $inspection->department_id)->pluck('id')->all();
                $this->store($recipients, 'inspection_follow_up', $finding->id,
                    'Tindak lanjut temuan inspeksi',
                    'Temuan inspeksi perlu ditindaklanjuti: '.$finding->description,
                    route('daily-inspections.index'), [
                        'daily_inspection_id' => $inspection->id,
                        'inspection_finding_id' => $finding->id,
                    ]);
            }
        }
    }

    /**
     * @param  list<int>  $recipientIds
     * @param  array<string, mixed>  $context
     */
    private function store(array $recipientIds, string $type, int $entityId, string $title, string $message, string $url, array $context): void
    {
        $recipients = User::query()->where('is_active', true)->whereIn('id', array_unique($recipientIds))->get();
        $missing = array_diff(array_unique($recipientIds), $recipients->modelKeys());
        if ($recipients->isEmpty() || $missing !== []) {
            Log::warning('Penerima notifikasi otomatis tidak ditemukan.', [
                'notification_type' => $type,
                'related_entity_id' => $entityId,
                'missing_recipient_ids' => array_values($missing),
            ]);
        }

        foreach ($recipients as $recipient) {
            try {
                $recipient->notifications()->create([
                    'id' => (string) Str::uuid(),
                    'type' => $type,
                    'data' => [
                        'title' => $title,
                        'message' => $message,
                        'notification_type' => $type,
                        'related_entity_id' => $entityId,
                        'url' => $url,
                        ...$context,
                    ],
                    'read_at' => null,
                ]);
            } catch (Throwable $exception) {
                Log::error('Penyimpanan notifikasi otomatis gagal.', [
                    'notification_type' => $type,
                    'related_entity_id' => $entityId,
                    'recipient_id' => $recipient->id,
                    'reason' => $exception->getMessage(),
                ]);
            }
        }
    }
}
