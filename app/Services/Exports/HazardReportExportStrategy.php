<?php

namespace App\Services\Exports;

use App\Data\ExportFilter;
use App\Models\HazardReport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class HazardReportExportStrategy extends AbstractExportStrategy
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
        $this->applyDateRange($query, 'reported_at', $filter);
        $this->applyDepartment($query, 'reporter_department_id', $filter);
        $this->applyExactStatus($query, $filter);

        return $query;
    }

    protected function sheetName(): string
    {
        return 'Hazard Report';
    }

    protected function headers(): array
    {
        return [
            'No', 'Kode Laporan', 'Tanggal Lapor', 'Judul Temuan', 'Pelapor',
            'Departemen Pelapor', 'Departemen Perbaikan', 'Kategori',
            'Area Kerja', 'Lokasi Detail', 'Tingkat Risiko', 'Status',
        ];
    }

    protected function fetchRecords(ExportFilter $filter): Collection
    {
        return $this->query($filter)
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
    }

    protected function formatRecord(int $number, mixed $record): array
    {
        /** @var HazardReport $record */
        return [
            $number,
            $record->code(),
            optional($record->reported_at)->format('Y-m-d H:i') ?? '-',
            $record->title ?? '-',
            $record->reporter?->name ?? '-',
            $record->reporterDepartment?->name ?? '-',
            $record->repairDepartment?->name ?? '-',
            $record->category?->name ?? '-',
            $record->workArea?->name ?? '-',
            $record->location ?? '-',
            $record->riskLabel(),
            $record->statusLabel(),
        ];
    }
}
