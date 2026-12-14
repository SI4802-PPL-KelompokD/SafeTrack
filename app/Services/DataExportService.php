<?php

namespace App\Services;

use App\Models\DailyInspection;
use App\Models\HazardReport;
use App\Models\SafetyTalk;
use App\Models\SapMonthlySummary;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class DataExportService
{
    public const TYPE_HAZARD_REPORTS = 'hazard_reports';
    public const TYPE_DAILY_INSPECTIONS = 'daily_inspections';
    public const TYPE_SAFETY_TALKS = 'safety_talks';
    public const TYPE_EMPLOYEES = 'employees';
    public const TYPE_SAP_SUMMARIES = 'sap_summaries';

    public function __construct(
        private readonly XlsxWorkbookWriter $workbookWriter
    ) {}

    /**
     * Metadata 5 jenis data yang dapat diekspor beserta pilihan filter statusnya.
     *
     * @return array<string, array{label: string, short_label: string, description: string, statuses: array<string, string>}>
     */
    public function getTypesMetadata(): array
    {
        return [
            self::TYPE_HAZARD_REPORTS => [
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
            ],
            self::TYPE_DAILY_INSPECTIONS => [
                'label' => 'Daily Inspection (Inspeksi Harian)',
                'short_label' => 'Daily Inspection',
                'description' => 'Data inspeksi harian area kerja beserta inspektor, departemen, shift, tanggal, dan status tinjauan.',
                'statuses' => [
                    'submitted' => 'Terkirim (Submitted)',
                    'reviewed' => 'Ditinjau (Reviewed)',
                    'closed' => 'Selesai (Closed)',
                ],
            ],
            self::TYPE_SAFETY_TALKS => [
                'label' => 'Safety Talk',
                'short_label' => 'Safety Talk',
                'description' => 'Data kegiatan dan materi Safety Talk beserta departemen, jadwal pelaksanaan, pembuat, dan status.',
                'statuses' => [
                    'draft' => 'Draft',
                    'published' => 'Dipublikasikan (Published)',
                    'archived' => 'Diarsipkan (Archived)',
                ],
            ],
            self::TYPE_EMPLOYEES => [
                'label' => 'Data Karyawan',
                'short_label' => 'Data Karyawan',
                'description' => 'Daftar akun karyawan & admin beserta NIK, username, email, departemen, role, dan status aktif.',
                'statuses' => [
                    'active' => 'Aktif',
                    'inactive' => 'Nonaktif',
                ],
            ],
            self::TYPE_SAP_SUMMARIES => [
                'label' => 'Data SAP (Pencapaian Bulanan)',
                'short_label' => 'Data SAP',
                'description' => 'Rekapitulasi poin SAP bulanan karyawan, jumlah aktivitas, status target HSE, dan kelayakan reward.',
                'statuses' => [
                    'target_met' => 'Target HSE Tercapai',
                    'target_not_met' => 'Target HSE Belum Tercapai',
                    'reward_eligible' => 'Layak Reward',
                ],
            ],
        ];
    }

    /**
     * @return list<string>
     */
    public function getAllowedTypes(): array
    {
        return array_keys($this->getTypesMetadata());
    }

    /**
     * Menghitung jumlah baris data yang cocok dengan filter aktif untuk pratinjau.
     *
     * @param  array<string, mixed>  $filters
     */
    public function countMatchingRows(string $type, array $filters): int
    {
        return $this->buildBaseQuery($type, $filters)->count();
    }

    /**
     * Menghasilkan file .xlsx untuk jenis data & filter terpilih, sekaligus mencatat audit_logs.
     * Mengembalikan null jika tidak ada data yang sesuai filter (Alur Alternatif 4').
     *
     * @param  array<string, mixed>  $filters
     * @return array{path: string, filename: string, row_count: int}|null
     */
    public function generateXlsx(string $type, array $filters, User $actor): ?array
    {
        $dataset = $this->buildExportDataset($type, $filters);

        if (count($dataset['rows']) === 0) {
            return null;
        }

        $filePath = $this->workbookWriter->write(
            $dataset['sheet_name'],
            $dataset['headers'],
            $dataset['rows']
        );

        $this->recordAuditLog($actor, $type, $filters, count($dataset['rows']), $dataset['filename']);

        return [
            'path' => $filePath,
            'filename' => $dataset['filename'],
            'row_count' => count($dataset['rows']),
        ];
    }

    /**
     * Menyusun header kolom dan baris data sesuai jenis data & filter.
     *
     * @param  array<string, mixed>  $filters
     * @return array{sheet_name: string, filename: string, headers: array<int, string>, rows: array<int, array<int, mixed>>}
     */
    public function buildExportDataset(string $type, array $filters): array
    {
        $timestamp = Carbon::now()->format('Ymd_His');

        return match ($type) {
            self::TYPE_HAZARD_REPORTS => $this->buildHazardDataset($filters, $timestamp),
            self::TYPE_DAILY_INSPECTIONS => $this->buildInspectionDataset($filters, $timestamp),
            self::TYPE_SAFETY_TALKS => $this->buildSafetyTalkDataset($filters, $timestamp),
            self::TYPE_EMPLOYEES => $this->buildEmployeeDataset($filters, $timestamp),
            self::TYPE_SAP_SUMMARIES => $this->buildSapDataset($filters, $timestamp),
            default => throw new \InvalidArgumentException("Jenis data ekspor tidak valid: {$type}"),
        };
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function buildBaseQuery(string $type, array $filters): Builder
    {
        $startDate = ! empty($filters['start_date']) ? Carbon::parse($filters['start_date'])->startOfDay() : null;
        $endDate = ! empty($filters['end_date']) ? Carbon::parse($filters['end_date'])->endOfDay() : null;
        $departmentId = ! empty($filters['department_id']) ? (int) $filters['department_id'] : null;
        $status = isset($filters['status']) && $filters['status'] !== '' ? (string) $filters['status'] : null;

        return match ($type) {
            self::TYPE_HAZARD_REPORTS => HazardReport::query()
                ->when($startDate, fn (Builder $q) => $q->where('reported_at', '>=', $startDate))
                ->when($endDate, fn (Builder $q) => $q->where('reported_at', '<=', $endDate))
                ->when($departmentId, fn (Builder $q) => $q->where('reporter_department_id', $departmentId))
                ->when($status, fn (Builder $q) => $q->where('status', $status)),

            self::TYPE_DAILY_INSPECTIONS => DailyInspection::query()
                ->when($startDate, fn (Builder $q) => $q->whereDate('inspection_date', '>=', $startDate->toDateString()))
                ->when($endDate, fn (Builder $q) => $q->whereDate('inspection_date', '<=', $endDate->toDateString()))
                ->when($departmentId, fn (Builder $q) => $q->where('department_id', $departmentId))
                ->when($status, fn (Builder $q) => $q->where('status', $status)),

            self::TYPE_SAFETY_TALKS => SafetyTalk::query()
                ->when($startDate, fn (Builder $q) => $q->where(DB::raw('COALESCE(held_at, published_at, created_at)'), '>=', $startDate))
                ->when($endDate, fn (Builder $q) => $q->where(DB::raw('COALESCE(held_at, published_at, created_at)'), '<=', $endDate))
                ->when($departmentId, fn (Builder $q) => $q->where('department_id', $departmentId))
                ->when($status, fn (Builder $q) => $q->where('status', $status)),

            self::TYPE_EMPLOYEES => User::query()
                ->when($startDate, fn (Builder $q) => $q->where('created_at', '>=', $startDate))
                ->when($endDate, fn (Builder $q) => $q->where('created_at', '<=', $endDate))
                ->when($departmentId, fn (Builder $q) => $q->where('department_id', $departmentId))
                ->when($status === 'active', fn (Builder $q) => $q->where('is_active', true))
                ->when($status === 'inactive', fn (Builder $q) => $q->where('is_active', false)),

            self::TYPE_SAP_SUMMARIES => SapMonthlySummary::query()
                ->when($startDate, fn (Builder $q) => $q->whereDate('period', '>=', $startDate->copy()->startOfMonth()->toDateString()))
                ->when($endDate, fn (Builder $q) => $q->whereDate('period', '<=', $endDate->copy()->startOfMonth()->toDateString()))
                ->when($departmentId, fn (Builder $q) => $q->where('department_id', $departmentId))
                ->when($status === 'target_met', fn (Builder $q) => $q->where('target_met', true))
                ->when($status === 'target_not_met', fn (Builder $q) => $q->where('target_met', false))
                ->when($status === 'reward_eligible', fn (Builder $q) => $q->where('reward_eligible', true)),

            default => throw new \InvalidArgumentException("Jenis data ekspor tidak valid: {$type}"),
        };
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{sheet_name: string, filename: string, headers: array<int, string>, rows: array<int, array<int, mixed>>}
     */
    private function buildHazardDataset(array $filters, string $timestamp): array
    {
        $records = $this->buildBaseQuery(self::TYPE_HAZARD_REPORTS, $filters)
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
            $rows[] = [
                $index + 1,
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

        return [
            'sheet_name' => 'Hazard Report',
            'filename' => "safetrack_hazard_reports_{$timestamp}.xlsx",
            'headers' => [
                'No',
                'Kode Laporan',
                'Tanggal Lapor',
                'Judul Temuan',
                'Pelapor',
                'Departemen Pelapor',
                'Departemen Perbaikan',
                'Kategori',
                'Area Kerja',
                'Lokasi Detail',
                'Tingkat Risiko',
                'Status',
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{sheet_name: string, filename: string, headers: array<int, string>, rows: array<int, array<int, mixed>>}
     */
    private function buildInspectionDataset(array $filters, string $timestamp): array
    {
        $records = $this->buildBaseQuery(self::TYPE_DAILY_INSPECTIONS, $filters)
            ->with(['inspector:id,name', 'department:id,name', 'workArea:id,name', 'shift:id,name'])
            ->latest('inspection_date')
            ->latest('id')
            ->get();

        $rows = [];
        foreach ($records as $index => $inspection) {
            $statusLabel = match ((string) $inspection->status) {
                'submitted' => 'Terkirim',
                'reviewed' => 'Ditinjau',
                'closed' => 'Selesai',
                default => ucfirst((string) $inspection->status),
            };

            $rows[] = [
                $index + 1,
                $inspection->inspection_date ? Carbon::parse($inspection->inspection_date)->format('Y-m-d') : '-',
                $inspection->inspector?->name ?? '-',
                $inspection->department?->name ?? '-',
                $inspection->workArea?->name ?? '-',
                $inspection->shift?->name ?? '-',
                $statusLabel,
                $inspection->notes ?? '-',
            ];
        }

        return [
            'sheet_name' => 'Daily Inspection',
            'filename' => "safetrack_daily_inspections_{$timestamp}.xlsx",
            'headers' => [
                'No',
                'Tanggal Inspeksi',
                'Inspektor',
                'Departemen',
                'Area Kerja',
                'Shift',
                'Status',
                'Catatan',
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{sheet_name: string, filename: string, headers: array<int, string>, rows: array<int, array<int, mixed>>}
     */
    private function buildSafetyTalkDataset(array $filters, string $timestamp): array
    {
        $records = $this->buildBaseQuery(self::TYPE_SAFETY_TALKS, $filters)
            ->orderByDesc(DB::raw('COALESCE(held_at, published_at, created_at)'))
            ->orderByDesc('id')
            ->get();

        $departmentNames = DB::table('departments')->pluck('name', 'id');
        $userNames = DB::table('users')->pluck('name', 'id');
        $attendeeCounts = DB::table('safety_talk_attendees')
            ->selectRaw('safety_talk_id, COUNT(*) as total')
            ->groupBy('safety_talk_id')
            ->pluck('total', 'safety_talk_id');

        $rows = [];
        foreach ($records as $index => $talk) {
            $heldDate = $talk->held_at ?? $talk->published_at ?? $talk->created_at;
            $statusLabel = match ((string) $talk->status) {
                'draft' => 'Draft',
                'published' => 'Dipublikasikan',
                'archived' => 'Diarsipkan',
                default => ucfirst((string) $talk->status),
            };

            $rows[] = [
                $index + 1,
                $heldDate ? Carbon::parse($heldDate)->format('Y-m-d H:i') : '-',
                $talk->topic ?? '-',
                $departmentNames[$talk->department_id] ?? '-',
                $userNames[$talk->created_by] ?? '-',
                (int) ($attendeeCounts[$talk->id] ?? 0),
                $statusLabel,
            ];
        }

        return [
            'sheet_name' => 'Safety Talk',
            'filename' => "safetrack_safety_talks_{$timestamp}.xlsx",
            'headers' => [
                'No',
                'Tanggal Pelaksanaan',
                'Topik Safety Talk',
                'Departemen',
                'Dibuat Oleh',
                'Jumlah Peserta',
                'Status',
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{sheet_name: string, filename: string, headers: array<int, string>, rows: array<int, array<int, mixed>>}
     */
    private function buildEmployeeDataset(array $filters, string $timestamp): array
    {
        $records = $this->buildBaseQuery(self::TYPE_EMPLOYEES, $filters)
            ->with(['department:id,name,is_hse', 'employeeRegistry:id,nik'])
            ->orderBy('name')
            ->get();

        $rows = [];
        foreach ($records as $index => $employee) {
            $rows[] = [
                $index + 1,
                $employee->employeeRegistry?->nik ?? '-',
                $employee->name ?? '-',
                $employee->username ?? '-',
                $employee->email ?? '-',
                $employee->department?->name ?? '-',
                $employee->role_label,
                $employee->is_active ? 'Aktif' : 'Nonaktif',
                optional($employee->created_at)->format('Y-m-d H:i') ?? '-',
            ];
        }

        return [
            'sheet_name' => 'Data Karyawan',
            'filename' => "safetrack_employees_{$timestamp}.xlsx",
            'headers' => [
                'No',
                'NIK',
                'Nama Lengkap',
                'Username',
                'Email',
                'Departemen',
                'Role',
                'Status Akun',
                'Tanggal Terdaftar',
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{sheet_name: string, filename: string, headers: array<int, string>, rows: array<int, array<int, mixed>>}
     */
    private function buildSapDataset(array $filters, string $timestamp): array
    {
        $records = $this->buildBaseQuery(self::TYPE_SAP_SUMMARIES, $filters)
            ->with(['user:id,name', 'department:id,name', 'eligibleReward:id,name'])
            ->orderByDesc('period')
            ->orderByDesc('total_points')
            ->get();

        $rows = [];
        foreach ($records as $index => $summary) {
            $targetStatus = match ($summary->target_met) {
                true => 'Tercapai',
                false => 'Belum Tercapai',
                default => '-',
            };

            $rows[] = [
                $index + 1,
                optional($summary->period)->format('Y-m') ?? '-',
                $summary->user?->name ?? '-',
                $summary->department?->name ?? '-',
                $summary->is_hse_snapshot ? 'HSE' : 'Non-HSE',
                (int) $summary->hazard_count,
                (int) $summary->inspection_count,
                (int) $summary->safety_talk_count,
                (int) $summary->resolution_count,
                (int) $summary->total_points,
                $targetStatus,
                $summary->reward_eligible ? ($summary->eligibleReward?->name ?? 'Layak Reward') : 'Belum Layak',
            ];
        }

        return [
            'sheet_name' => 'Data SAP',
            'filename' => "safetrack_sap_summaries_{$timestamp}.xlsx",
            'headers' => [
                'No',
                'Periode',
                'Nama Karyawan',
                'Departemen',
                'Kategori Unit',
                'Laporan Bahaya',
                'Inspeksi Harian',
                'Safety Talk',
                'Resolusi Temuan',
                'Total Poin SAP',
                'Status Target HSE',
                'Status Reward',
            ],
            'rows' => $rows,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function recordAuditLog(User $actor, string $type, array $filters, int $rowCount, string $filename): void
    {
        DB::table('audit_logs')->insert([
            'actor_id' => $actor->id,
            'action' => 'export_excel',
            'entity_type' => 'data_export',
            'entity_id' => $actor->id,
            'before_values' => null,
            'after_values' => json_encode([
                'data_type' => $type,
                'filters' => [
                    'start_date' => $filters['start_date'] ?? null,
                    'end_date' => $filters['end_date'] ?? null,
                    'department_id' => $filters['department_id'] ?? null,
                    'status' => $filters['status'] ?? null,
                ],
                'row_count' => $rowCount,
                'filename' => $filename,
            ], JSON_UNESCAPED_UNICODE),
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
