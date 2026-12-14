<?php

namespace App\Http\Controllers;

use App\Models\Department;
use App\Services\DataExportService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
        $allowedTypes = array_keys($types);

        $selectedType = (string) $request->query('data_type', DataExportService::TYPE_HAZARD_REPORTS);
        if (! in_array($selectedType, $allowedTypes, true)) {
            $selectedType = DataExportService::TYPE_HAZARD_REPORTS;
        }

        $filters = [
            'start_date' => $request->query('start_date', ''),
            'end_date' => $request->query('end_date', ''),
            'department_id' => $request->query('department_id', ''),
            'status' => $request->query('status', ''),
        ];

        // Pastikan status yang dipilih sesuai dengan jenis data aktif
        $validStatuses = array_keys($types[$selectedType]['statuses']);
        if ($filters['status'] !== '' && ! in_array($filters['status'], $validStatuses, true)) {
            $filters['status'] = '';
        }

        $dateError = null;
        $matchingCount = 0;
        $previewHeaders = [];
        $previewRows = [];

        if (
            $filters['start_date'] !== ''
            && $filters['end_date'] !== ''
            && $filters['end_date'] < $filters['start_date']
        ) {
            $dateError = 'Tanggal akhir harus sama dengan atau setelah tanggal mulai.';
        } else {
            try {
                $dataset = $this->exportService->buildExportDataset($selectedType, $filters);
                $matchingCount = count($dataset['rows']);
                $previewHeaders = $dataset['headers'];
                $previewRows = array_slice($dataset['rows'], 0, 5);
            } catch (Throwable $exception) {
                Log::error('Gagal menghitung pratinjau ekspor data', [
                    'type' => $selectedType,
                    'error' => $exception->getMessage(),
                ]);
                $matchingCount = 0;
            }
        }

        $departments = Department::query()
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'is_active']);

        $recentExports = DB::table('audit_logs')
            ->leftJoin('users', 'audit_logs.actor_id', '=', 'users.id')
            ->where('audit_logs.action', 'export_excel')
            ->orderByDesc('audit_logs.created_at')
            ->limit(5)
            ->get([
                'audit_logs.id',
                'audit_logs.after_values',
                'audit_logs.created_at',
                'users.name as actor_name',
            ])
            ->map(function ($row) use ($types) {
                $payload = json_decode((string) $row->after_values, true) ?: [];
                $typeKey = (string) ($payload['data_type'] ?? '');

                return [
                    'actor_name' => $row->actor_name ?? 'Admin',
                    'type_label' => $types[$typeKey]['short_label'] ?? $typeKey,
                    'row_count' => (int) ($payload['row_count'] ?? 0),
                    'filename' => (string) ($payload['filename'] ?? '-'),
                    'created_at' => $row->created_at,
                ];
            });

        return view('admin.exports.index', [
            'types' => $types,
            'selectedType' => $selectedType,
            'filters' => $filters,
            'departments' => $departments,
            'matchingCount' => $matchingCount,
            'previewHeaders' => $previewHeaders,
            'previewRows' => $previewRows,
            'dateError' => $dateError,
            'recentExports' => $recentExports,
        ]);
    }

    public function download(Request $request): BinaryFileResponse|RedirectResponse
    {
        $types = $this->exportService->getTypesMetadata();
        $allowedTypes = array_keys($types);

        $validated = $request->validate(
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

        $type = $validated['data_type'];
        $validStatuses = array_keys($types[$type]['statuses']);
        if (! empty($validated['status']) && ! in_array($validated['status'], $validStatuses, true)) {
            return redirect()
                ->route('admin.exports.index', $this->buildQueryParams($validated))
                ->withErrors(['status' => 'Status yang dipilih tidak valid untuk jenis data ini.'])
                ->withInput();
        }

        try {
            $result = $this->exportService->generateXlsx($type, $validated, $request->user());
        } catch (Throwable $exception) {
            Log::error('Gagal membuat file ekspor Excel (.xlsx)', [
                'user_id' => $request->user()?->id,
                'data_type' => $type,
                'filters' => $validated,
                'message' => $exception->getMessage(),
            ]);

            return redirect()
                ->route('admin.exports.index', $this->buildQueryParams($validated))
                ->with('export_error', 'Gagal membuat file Excel (.xlsx) karena gangguan sistem. Silakan ulangi proses ekspor.');
        }

        // Alur Alternatif (4'): Tidak ada data yang sesuai filter -> file tidak dibuat
        if ($result === null) {
            return redirect()
                ->route('admin.exports.index', $this->buildQueryParams($validated))
                ->with('export_empty', 'Tidak ada data yang sesuai dengan filter yang dipilih. File Excel (.xlsx) tidak dibuat.');
        }

        return response()
            ->download(
                $result['path'],
                $result['filename'],
                [
                    'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                ]
            )
            ->deleteFileAfterSend(true);
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function buildQueryParams(array $validated): array
    {
        return array_filter([
            'data_type' => $validated['data_type'] ?? null,
            'start_date' => $validated['start_date'] ?? null,
            'end_date' => $validated['end_date'] ?? null,
            'department_id' => $validated['department_id'] ?? null,
            'status' => $validated['status'] ?? null,
        ], fn ($value) => $value !== null && $value !== '');
    }
}
