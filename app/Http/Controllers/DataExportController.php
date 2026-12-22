<?php

namespace App\Http\Controllers;

use App\Data\ExportFilter;
use App\Models\Department;
use App\Services\DataExportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

class DataExportController extends Controller
{
    public function __construct(
        private readonly DataExportService $exportService
    ) {}

    public function index(Request $request): View
    {
        $types = $this->exportService->getTypesMetadata();
        [$filter, $queryFormatError] = $this->resolveQueryFilter($request, $types);
        $preview = $this->buildPreview($filter, $queryFormatError);

        return view('admin.exports.index', [
            'types' => $types,
            'selectedType' => $filter->type,
            'filters' => $filter->toViewArray(),
            'departments' => Department::query()->orderBy('name')->get(['id', 'code', 'name', 'is_active']),
            'matchingCount' => $preview['count'],
            'previewHeaders' => $preview['headers'],
            'previewRows' => $preview['rows'],
            'dateError' => $preview['date_error'],
        ]);
    }

    public function download(Request $request): BinaryFileResponse|RedirectResponse
    {
        $types = $this->exportService->getTypesMetadata();
        $validated = $this->validateDownloadRequest($request, array_keys($types));
        $filter = ExportFilter::fromArray($validated['data_type'], $validated);

        if (! $this->isValidStatusForType($filter, $types)) {
            return redirect()
                ->route('admin.exports.index', $filter->toQueryParams())
                ->withErrors(['status' => 'Status yang dipilih tidak valid untuk jenis data ini.'])
                ->withInput();
        }

        try {
            $result = $this->exportService->generateXlsx($filter->type, $filter, $request->user());
        } catch (Throwable $exception) {
            Log::error('Gagal membuat file ekspor Excel (.xlsx)', [
                'user_id' => $request->user()?->id,
                'data_type' => $filter->type,
                'message' => $exception->getMessage(),
            ]);

            return redirect()
                ->route('admin.exports.index', $filter->toQueryParams())
                ->with('export_error', 'Gagal membuat file Excel (.xlsx) karena gangguan sistem. Silakan ulangi proses ekspor.');
        }

        if ($result === null) {
            return redirect()
                ->route('admin.exports.index', $filter->toQueryParams())
                ->with('export_empty', 'Tidak ada data yang sesuai dengan filter yang dipilih. File Excel (.xlsx) tidak dibuat.');
        }

        return response()
            ->download($result['path'], $result['filename'], [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])
            ->deleteFileAfterSend(true);
    }

    /**
     * @param  array<string, array<string, mixed>>  $types
     * @return array{0: ExportFilter, 1: ?string}
     */
    private function resolveQueryFilter(Request $request, array $types): array
    {
        $formatError = null;
        $rawType = (string) $request->query('data_type', DataExportService::TYPE_HAZARD_REPORTS);
        $selectedType = isset($types[$rawType]) ? $rawType : DataExportService::TYPE_HAZARD_REPORTS;

        if ($request->has('data_type') && ! isset($types[$rawType])) {
            $formatError = 'Format filter salah: jenis data ekspor tidak valid.';
        }

        $startDate = (string) $request->query('start_date', '');
        $endDate = (string) $request->query('end_date', '');
        if ($formatError === null && $startDate !== '' && ! $this->isValidIsoDate($startDate)) {
            $formatError = 'Format filter salah: format tanggal mulai tidak valid (gunakan YYYY-MM-DD).';
        }
        if ($formatError === null && $endDate !== '' && ! $this->isValidIsoDate($endDate)) {
            $formatError = 'Format filter salah: format tanggal akhir tidak valid (gunakan YYYY-MM-DD).';
        }

        $departmentId = (string) $request->query('department_id', '');
        if ($formatError === null && $departmentId !== '' && (! ctype_digit($departmentId) || ! Department::whereKey((int) $departmentId)->exists())) {
            $formatError = 'Format filter salah: departemen yang dipilih tidak ditemukan.';
            $departmentId = '';
        }

        $status = (string) $request->query('status', '');
        $validStatuses = array_keys($types[$selectedType]['statuses']);
        if ($status !== '' && ! in_array($status, $validStatuses, true)) {
            $formatError ??= 'Format filter salah: status tidak valid untuk jenis data yang dipilih.';
            $status = '';
        }

        $filter = ExportFilter::fromArray($selectedType, [
            'start_date' => $this->isValidIsoDate($startDate) ? $startDate : '',
            'end_date' => $this->isValidIsoDate($endDate) ? $endDate : '',
            'department_id' => $departmentId,
            'status' => $status,
        ]);

        return [$filter, $formatError];
    }

    private function isValidIsoDate(string $value): bool
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return false;
        }
        [$year, $month, $day] = array_map('intval', explode('-', $value));

        return checkdate($month, $day, $year);
    }

    /**
     * @return array{count: int, headers: array<int, string>, rows: array<int, array<int, mixed>>, date_error: ?string}
     */
    private function buildPreview(ExportFilter $filter, ?string $queryFormatError = null): array
    {
        if ($queryFormatError !== null) {
            return [
                'count' => 0,
                'headers' => [],
                'rows' => [],
                'date_error' => $queryFormatError,
            ];
        }

        if ($filter->hasInvertedDateRange()) {
            return [
                'count' => 0,
                'headers' => [],
                'rows' => [],
                'date_error' => 'Tanggal akhir harus sama dengan atau setelah tanggal mulai.',
            ];
        }

        try {
            $dataset = $this->exportService->buildExportDataset($filter->type, $filter);

            return [
                'count' => count($dataset['rows']),
                'headers' => $dataset['headers'],
                'rows' => array_slice($dataset['rows'], 0, 5),
                'date_error' => null,
            ];
        } catch (Throwable $exception) {
            Log::error('Gagal menghitung pratinjau ekspor data', [
                'type' => $filter->type,
                'error' => $exception->getMessage(),
            ]);

            return ['count' => 0, 'headers' => [], 'rows' => [], 'date_error' => null];
        }
    }

    /**
     * @param  list<string>  $allowedTypes
     * @return array<string, mixed>
     */
    private function validateDownloadRequest(Request $request, array $allowedTypes): array
    {
        return $request->validate(
            [
                'data_type' => ['required', 'string', Rule::in($allowedTypes)],
                'start_date' => ['nullable', 'date'],
                'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
                'department_id' => ['nullable', 'integer', 'exists:departments,id'],
                'status' => ['nullable', 'string', 'max:40'],
            ],
            [
                'data_type.required' => 'Jenis data yang akan diekspor wajib dipilih.',
                'data_type.in' => 'Jenis data ekspor tidak valid.',
                'start_date.date' => 'Format tanggal mulai tidak valid.',
                'end_date.date' => 'Format tanggal akhir tidak valid.',
                'end_date.after_or_equal' => 'Tanggal akhir harus sama dengan atau setelah tanggal mulai.',
                'department_id.exists' => 'Departemen yang dipilih tidak ditemukan.',
            ]
        );
    }

    /**
     * @param  array<string, array<string, mixed>>  $types
     */
    private function isValidStatusForType(ExportFilter $filter, array $types): bool
    {
        if ($filter->status === null) {
            return true;
        }

        return in_array($filter->status, array_keys($types[$filter->type]['statuses']), true);
    }
}
