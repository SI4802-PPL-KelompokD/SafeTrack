<?php

namespace App\Services\Exports;

use App\Data\ExportFilter;
use App\Models\DailyInspection;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

class DailyInspectionExportStrategy implements ExportStrategyInterface
{
    public function key(): string
    {
        return 'daily_inspections';
    }

    public function metadata(): array
    {
        return [
            'label' => 'Daily Inspection (Inspeksi Harian)',
            'short_label' => 'Daily Inspection',
            'description' => 'Data inspeksi harian area kerja beserta inspektor, departemen, shift, tanggal, dan status tinjauan.',
            'statuses' => [
                'submitted' => 'Terkirim (Submitted)',
                'reviewed' => 'Ditinjau (Reviewed)',
                'closed' => 'Selesai (Closed)',
            ],
        ];
    }

    public function query(ExportFilter $filter): Builder
    {
        $query = DailyInspection::query();

        if ($start = $filter->startCarbon()) {
            $query->whereDate('inspection_date', '>=', $start->toDateString());
        }
        if ($end = $filter->endCarbon()) {
            $query->whereDate('inspection_date', '<=', $end->toDateString());
        }
        if ($filter->departmentId !== null) {
            $query->where('department_id', $filter->departmentId);
        }
        if ($filter->status !== null) {
            $query->where('status', $filter->status);
        }

        return $query;
    }

    public function buildDataset(ExportFilter $filter, string $timestamp): array
    {
        $records = $this->query($filter)
            ->with(['inspector:id,name', 'department:id,name', 'workArea:id,name', 'shift:id,name'])
            ->latest('inspection_date')
            ->latest('id')
            ->get();

        $rows = [];
        foreach ($records as $index => $inspection) {
            $rows[] = $this->formatRow($index + 1, $inspection);
        }

        return [
            'sheet_name' => 'Daily Inspection',
            'filename' => "safetrack_daily_inspections_{$timestamp}.xlsx",
            'headers' => [
                'No', 'Tanggal Inspeksi', 'Inspektor', 'Departemen',
                'Area Kerja', 'Shift', 'Status', 'Catatan',
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @return array<int, mixed>
     */
    private function formatRow(int $number, DailyInspection $inspection): array
    {
        $statusLabel = match ((string) $inspection->status) {
            'submitted' => 'Terkirim',
            'reviewed' => 'Ditinjau',
            'closed' => 'Selesai',
            default => ucfirst((string) $inspection->status),
        };

        return [
            $number,
            $inspection->inspection_date ? Carbon::parse($inspection->inspection_date)->format('Y-m-d') : '-',
            $inspection->inspector?->name ?? '-',
            $inspection->department?->name ?? '-',
            $inspection->workArea?->name ?? '-',
            $inspection->shift?->name ?? '-',
            $statusLabel,
            $inspection->notes ?? '-',
        ];
    }
}
