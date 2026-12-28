<?php

namespace App\Services\Exports;

use App\Data\ExportFilter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

abstract class AbstractExportStrategy implements ExportStrategyInterface
{
    public function buildDataset(ExportFilter $filter, string $timestamp): array
    {
        $records = $this->fetchRecords($filter);
        $rows = [];

        foreach ($records as $index => $record) {
            $rows[] = $this->formatRecord($index + 1, $record);
        }

        return [
            'sheet_name' => $this->sheetName(),
            'filename' => "safetrack_{$this->key()}_{$timestamp}.xlsx",
            'headers' => $this->headers(),
            'rows' => $rows,
        ];
    }

    protected function applyDateRange(Builder $query, mixed $column, ExportFilter $filter, bool $dateOnly = false): void
    {
        if ($start = $filter->startCarbon()) {
            $dateOnly
                ? $query->whereDate($column, '>=', $start->toDateString())
                : $query->where($column, '>=', $start);
        }

        if ($end = $filter->endCarbon()) {
            $dateOnly
                ? $query->whereDate($column, '<=', $end->toDateString())
                : $query->where($column, '<=', $end);
        }
    }

    protected function applyDepartment(Builder $query, string $column, ExportFilter $filter): void
    {
        if ($filter->departmentId !== null) {
            $query->where($column, $filter->departmentId);
        }
    }

    protected function applyExactStatus(Builder $query, ExportFilter $filter): void
    {
        if ($filter->status !== null) {
            $query->where('status', $filter->status);
        }
    }

    abstract protected function sheetName(): string;

    /**
     * @return array<int, string>
     */
    abstract protected function headers(): array;

    /**
     * @return Collection<int, mixed>
     */
    abstract protected function fetchRecords(ExportFilter $filter): Collection;

    /**
     * @return array<int, mixed>
     */
    abstract protected function formatRecord(int $number, mixed $record): array;
}
