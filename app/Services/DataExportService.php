<?php

namespace App\Services;

use App\Data\ExportFilter;
use App\Models\User;
use App\Services\Exports\DailyInspectionExportStrategy;
use App\Services\Exports\EmployeeExportStrategy;
use App\Services\Exports\ExportStrategyInterface;
use App\Services\Exports\HazardReportExportStrategy;
use App\Services\Exports\SafetyTalkExportStrategy;
use App\Services\Exports\SapSummaryExportStrategy;
use Carbon\Carbon;
use InvalidArgumentException;

class DataExportService
{
    public const TYPE_HAZARD_REPORTS = 'hazard_reports';
    public const TYPE_DAILY_INSPECTIONS = 'daily_inspections';
    public const TYPE_SAFETY_TALKS = 'safety_talks';
    public const TYPE_EMPLOYEES = 'employees';
    public const TYPE_SAP_SUMMARIES = 'sap_summaries';

    /** @var array<string, ExportStrategyInterface> */
    private array $strategies = [];

    public function __construct(
        private readonly XlsxWorkbookWriter $workbookWriter,
        private readonly AuditLogger $auditLogger,
    ) {
        $registered = [
            new HazardReportExportStrategy(),
            new DailyInspectionExportStrategy(),
            new SafetyTalkExportStrategy(),
            new EmployeeExportStrategy(),
            new SapSummaryExportStrategy(),
        ];

        foreach ($registered as $strategy) {
            $this->strategies[$strategy->key()] = $strategy;
        }
    }

    /**
     * @return array<string, array{label: string, short_label: string, description: string, statuses: array<string, string>}>
     */
    public function getTypesMetadata(): array
    {
        $metadata = [];
        foreach ($this->strategies as $key => $strategy) {
            $metadata[$key] = $strategy->metadata();
        }

        return $metadata;
    }

    /**
     * @return list<string>
     */
    public function getAllowedTypes(): array
    {
        return array_keys($this->strategies);
    }

    /**
     * @param  ExportFilter|array<string, mixed>  $filters
     */
    public function countMatchingRows(string $type, ExportFilter|array $filters): int
    {
        $filter = $this->normalizeFilter($type, $filters);

        return $this->resolveStrategy($filter->type)->query($filter)->count();
    }

    /**
     * @param  ExportFilter|array<string, mixed>  $filters
     * @return array{sheet_name: string, filename: string, headers: array<int, string>, rows: array<int, array<int, mixed>>}
     */
    public function buildExportDataset(string $type, ExportFilter|array $filters): array
    {
        $filter = $this->normalizeFilter($type, $filters);
        $timestamp = Carbon::now()->format('Ymd_His');

        return $this->resolveStrategy($filter->type)->buildDataset($filter, $timestamp);
    }

    /**
     * Menghasilkan file .xlsx untuk jenis data & filter terpilih, sekaligus mencatat audit_logs.
     * Mengembalikan null jika tidak ada data yang sesuai filter (Alur Alternatif 4').
     *
     * @param  ExportFilter|array<string, mixed>  $filters
     * @return array{path: string, filename: string, row_count: int}|null
     */
    public function generateXlsx(string $type, ExportFilter|array $filters, User $actor): ?array
    {
        $filter = $this->normalizeFilter($type, $filters);
        $dataset = $this->buildExportDataset($filter->type, $filter);
        $rowCount = count($dataset['rows']);

        if ($rowCount === 0) {
            return null;
        }

        $filePath = $this->workbookWriter->write(
            $dataset['sheet_name'],
            $dataset['headers'],
            $dataset['rows']
        );

        $this->auditLogger->log($actor, 'export_excel', $actor, null, [
            'entity_category' => 'data_export',
            'data_type' => $filter->type,
            'filters' => $filter->toAuditFilters(),
            'row_count' => $rowCount,
            'filename' => $dataset['filename'],
        ]);

        return [
            'path' => $filePath,
            'filename' => $dataset['filename'],
            'row_count' => $rowCount,
        ];
    }

    /**
     * @param  ExportFilter|array<string, mixed>  $filters
     */
    private function normalizeFilter(string $type, ExportFilter|array $filters): ExportFilter
    {
        return $filters instanceof ExportFilter
            ? $filters
            : ExportFilter::fromArray($type, $filters);
    }

    private function resolveStrategy(string $type): ExportStrategyInterface
    {
        if (! isset($this->strategies[$type])) {
            throw new InvalidArgumentException("Jenis data ekspor tidak valid: {$type}");
        }

        return $this->strategies[$type];
    }
}
