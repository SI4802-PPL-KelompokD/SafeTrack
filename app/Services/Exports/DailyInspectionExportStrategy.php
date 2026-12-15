<?php

namespace App\Services\Exports;

use App\Data\ExportFilter;
use App\Models\DailyInspection;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class DailyInspectionExportStrategy extends AbstractExportStrategy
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
        $this->applyDateRange($query, 'inspection_date', $filter, true);
        $this->applyDepartment($query, 'department_id', $filter);
        $this->applyExactStatus($query, $filter);

        return $query;
    }

    protected function sheetName(): string
    {
        return 'Daily Inspection';
    }

    protected function headers(): array
    {
        return [
            'No', 'Tanggal Inspeksi', 'Inspektor', 'Departemen',
            'Area Kerja', 'Shift', 'Status', 'Catatan',
        ];
    }

    protected function fetchRecords(ExportFilter $filter): Collection
    {
        return $this->query($filter)
            ->with(['inspector:id,name', 'department:id,name', 'workArea:id,name', 'shift:id,name'])
            ->latest('inspection_date')
            ->latest('id')
            ->get();
    }

    protected function formatRecord(int $number, mixed $record): array
    {
        /** @var DailyInspection $record */
        $statusLabel = match ((string) $record->status) {
            'submitted' => 'Terkirim',
            'reviewed' => 'Ditinjau',
            'closed' => 'Selesai',
            default => ucfirst((string) $record->status),
        };

        return [
            $number,
            $record->inspection_date ? Carbon::parse($record->inspection_date)->format('Y-m-d') : '-',
            $record->inspector?->name ?? '-',
            $record->department?->name ?? '-',
            $record->workArea?->name ?? '-',
            $record->shift?->name ?? '-',
            $statusLabel,
            $record->notes ?? '-',
        ];
    }
}
