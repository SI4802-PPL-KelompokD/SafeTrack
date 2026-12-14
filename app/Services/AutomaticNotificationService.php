<?php

namespace App\Services;

use App\Models\DailyInspection;
use App\Models\HazardReport;
use App\Models\HazardResolution;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class AutomaticNotificationService
{
    public function __construct(private readonly AutomaticNotificationDelivery $delivery) {}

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
        $content = $this->resolveHazardContent($type, $report, $context);
        $recipientIds = $this->resolveHazardRecipients($type, $report, $resolution);
        $url = route('hazards.show', $report).($resolution ? '#pengajuan-'.$resolution->id : '');

        $this->delivery->store($recipientIds, $type, $entityId, [
            'title' => $content['title'],
            'message' => $content['message'],
            'url' => $url,
            'context' => [
                'hazard_report_id' => $report->id,
                ...$context,
            ],
        ]);
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{title: string, message: string}
     */
    private function resolveHazardContent(string $type, HazardReport $report, array $context): array
    {
        return match ($type) {
            'hazard_created' => [
                'title' => 'Laporan bahaya menunggu verifikasi',
                'message' => 'Laporan bahaya baru: '.$report->title.'.',
            ],
            'hazard_status_changed' => [
                'title' => 'Status laporan diperbarui',
                'message' => 'Status laporan '.$report->title.' berubah menjadi '.(HazardReport::STATUS_LABELS[$context['status']] ?? $context['status']).'.',
            ],
            'resolution_submitted' => [
                'title' => 'Pengajuan penyelesaian baru',
                'message' => 'Pengajuan penyelesaian untuk laporan '.$report->title.' menunggu verifikasi.',
            ],
            'resolution_verified' => [
                'title' => 'Hasil verifikasi penyelesaian',
                'message' => 'Pengajuan penyelesaian laporan '.$report->title.' dinyatakan '.($context['decision'] === HazardResolution::STATUS_ACCEPTED ? 'Valid (Disetujui)' : 'Tidak Valid (Ditolak)').'.',
            ],
        };
    }

    /** @return list<int> */
    private function resolveHazardRecipients(string $type, HazardReport $report, ?HazardResolution $resolution): array
    {
        return match ($type) {
            'hazard_created' => array_values(array_diff($this->administrators(), [$report->reporter_id])),
            'hazard_status_changed' => [$report->reporter_id],
            'resolution_submitted' => [$report->reporter_id, ...$this->administrators()],
            'resolution_verified' => [$report->reporter_id, $resolution->submitted_by],
        };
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
                    : $this->departmentEmployees((int) $inspection->department_id);
                $this->delivery->store($recipients, 'inspection_follow_up', $finding->id, [
                    'title' => 'Tindak lanjut temuan inspeksi',
                    'message' => 'Temuan inspeksi perlu ditindaklanjuti: '.$finding->description,
                    'url' => route('daily-inspections.index'),
                    'context' => [
                        'daily_inspection_id' => $inspection->id,
                        'inspection_finding_id' => $finding->id,
                    ],
                ]);
            }
        }
    }

    /** @return list<int> */
    private function departmentEmployees(int $departmentId): array
    {
        return User::query()->where('is_active', true)->where('role', 'employee')
            ->where('department_id', $departmentId)->pluck('id')->all();
    }
}
