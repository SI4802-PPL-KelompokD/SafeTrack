<?php

namespace App\Http\Controllers;

use App\Models\SapCalculationLog;
use App\Services\SapCalculationService;
use App\Services\SapMonitoringService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Throwable;

class SapController extends Controller
{
    public function __construct(
        protected SapCalculationService $sapService
    ) {}

    /**
     * Tampilkan halaman Monitoring Pencapaian SAP Bulanan (Khusus Admin).
     */
    public function index(Request $request, SapMonitoringService $monitoringService): View
    {
        $filter = $this->resolvePeriodRequest($request, true);
        $periodDate = $filter['period']->format('Y-m-01');

        try {
            $monitoringData = $monitoringService->getMonthlyMonitoringData($periodDate, $filter['search']);
        } catch (Throwable $exception) {
            Log::error('Gagal memuat monitoring pencapaian SAP.', [
                'period' => $periodDate,
                'exception' => $exception,
            ]);

            $monitoringData = $monitoringService->emptyMonitoringFallback();
        }

        return view('sap.index', array_merge($monitoringData, [
            'selectedYear' => $filter['year'],
            'selectedMonth' => $filter['month'],
            'periodCarbon' => $filter['period'],
            'periodDate' => $periodDate,
            'search' => $filter['search'],
        ]));
    }

    /**
     * Eksekusi hitung ulang SAP bulanan oleh Admin (UC-28).
     */
    public function recalculate(Request $request): RedirectResponse
    {
        $filter = $this->resolvePeriodRequest($request);
        $periodCarbon = $filter['period'];

        try {
            $processedCount = $this->sapService->recalculateAll($periodCarbon);

            $this->recordRecalculationLog($periodCarbon, 'success', ['processed_count' => $processedCount]);

            return $this->redirectToSapPeriod(
                $periodCarbon,
                'success',
                "Rekap pencapaian SAP berhasil diperbarui. ({$processedCount} karyawan diproses)."
            );
        } catch (Throwable $exception) {
            Log::error('Kesalahan saat menjalankan hitung ulang SAP: '.$exception->getMessage(), [
                'exception' => $exception,
                'year' => $filter['year'],
                'month' => $filter['month'],
            ]);

            $this->recordRecalculationLog($periodCarbon, 'failed', [
                'error_message' => mb_substr($exception->getMessage(), 0, 1000),
            ]);

            return $this->redirectToSapPeriod(
                $periodCarbon,
                'error',
                'Rekap pencapaian SAP gagal diperbarui. Data tidak berubah, silakan coba lagi.'
            );
        }
    }

    /**
     * Validasi dan normalisasi filter periode (serta kata kunci pencarian opsional).
     *
     * @return array{year: int, month: int, period: Carbon, search: string}
     */
    private function resolvePeriodRequest(Request $request, bool $includeSearch = false): array
    {
        $rules = [
            'month' => ['sometimes', 'required', 'integer', 'between:1,12'],
            'year' => ['sometimes', 'required', 'integer', 'between:2000,2050'],
        ];

        if ($includeSearch) {
            $rules['search'] = ['nullable', 'string', 'max:100'];
            $rules['page'] = ['nullable', 'integer', 'min:1'];
        }

        $validated = $request->validate($rules);
        $year = (int) ($validated['year'] ?? Carbon::now()->year);
        $month = (int) ($validated['month'] ?? Carbon::now()->month);

        return [
            'year' => $year,
            'month' => $month,
            'period' => Carbon::createFromDate($year, $month, 1)->startOfMonth(),
            'search' => $includeSearch ? trim((string) ($validated['search'] ?? '')) : '',
        ];
    }

    /**
     * @param  array{processed_count?: int, error_message?: string}  $context
     */
    private function recordRecalculationLog(Carbon $periodCarbon, string $status, array $context = []): void
    {
        SapCalculationLog::create(array_merge([
            'trigger_type' => 'manual_refresh',
            'triggered_by' => Auth::id(),
            'period' => $periodCarbon->format('Y-m-01'),
            'status' => $status,
        ], $context));
    }

    private function redirectToSapPeriod(Carbon $periodCarbon, string $flashType, string $message): RedirectResponse
    {
        return redirect()
            ->route('sap.index', [
                'year' => $periodCarbon->year,
                'month' => $periodCarbon->month,
            ])
            ->with($flashType, $message);
    }
}
