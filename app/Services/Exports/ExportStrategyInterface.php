<?php

namespace App\Services\Exports;

use App\Data\ExportFilter;
use Illuminate\Database\Eloquent\Builder;

interface ExportStrategyInterface
{
    public function key(): string;

    /**
     * @return array{label: string, short_label: string, description: string, statuses: array<string, string>}
     */
    public function metadata(): array;

    public function query(ExportFilter $filter): Builder;

    /**
     * @return array{sheet_name: string, filename: string, headers: array<int, string>, rows: array<int, array<int, mixed>>}
     */
    public function buildDataset(ExportFilter $filter, string $timestamp): array;
}
