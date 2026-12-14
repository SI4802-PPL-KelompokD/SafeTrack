<?php

namespace App\Services\Exports;

use App\Data\ExportFilter;
use App\Models\HazardReport;
use Illuminate\Database\Eloquent\Builder;

class HazardReportExportStrategy implements ExportStrategyInterface
{
    public function key(): string
    {
        return 'hazard_reports';
    }

    public function metadata(): array
    {
        return [
            'label' => 'Hazard Report (Laporan Bahaya)',
            'short_label' => 'Hazard Report',
            'description' => 'Data laporan bahaya K3 lengkap dengan pelapor, departemen, kategori, area kerja, risiko, dan status.',
            'statuses' => [
                HazardReport::STATUS_PENDING => 'Menunggu Verifikasi',
                HazardReport::STATUS_OPEN => 'Terbuka (Open)',
                HazardReport::STATUS_IN_PROGRESS => 'Dalam Proses',
                HazardReport::STATUS_CLOSED => 'Selesai (Closed)',
                HazardReport::STATUS_REJECTED => 'Ditolak',
            ],
        ];
    }

    public function query(ExportFilter $filter): Builder
    {
        $query = HazardReport::query();

        if ($start = $filter->startCarbon()) {
            $query->where('reported_at', '>=', $start);
        }
        if ($end = $filter->endCarbon()) {
            $query->where('reported_at', '<=', $end);
        }
        if ($filter->departmentId !== null) {
            $query->where('reporter_department_id', $filter->departmentId);
        }
        if ($filter->status !== null) {
            $query->where('status', $filter->status);
        }

        return $query;
    }

    public function buildDataset(ExportFilter $filter, string $timestamp): array
    {
        $records = $this->query($filter)
            ->with([
                'reporter:id,name',
                'reporterDepartment:id,name',
                'repairDepartment:id,name',
                'category:id,name',
                'workArea:id,name',
            ])
            ->latest('reported_at')
            ->latest('id')
            ->get();

        $rows = [];
        foreach ($records as $index => $report) {
            $rows[] = $this->formatRow($index + 1, $report);
        }

        return [
            'sheet_name' => 'Hazard Report',
            'filename' => "safetrack_hazard_reports_{$timestamp}.xlsx",
            'headers' => [
                'No', 'Kode Laporan', 'Tanggal Lapor', 'Judul Temuan', 'Pelapor',
                'Departemen Pelapor', 'Departemen Perbaikan', 'Kategori',
                'Area Kerja', 'Lokasi Detail', 'Tingkat Risiko', 'Status',
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @return array<int, mixed>
     */
    private function formatRow(int $number, HazardReport $report): array
    {
        return [
            $number,
            $report->code(),
            optional($report->reported_at)->format('Y-m-d H:i') ?? '-',
            $report->title ?? '-',
            $report->reporter?->name ?? '-',
            $report->reporterDepartment?->name ?? '-',
            $report->repairDepartment?->name ?? '-',
            $report->category?->name ?? '-',
            $report->workArea?->name ?? '-',
            $report->location ?? '-',
            $report->riskLabel(),
            $report->statusLabel(),
        ];
    }
}
