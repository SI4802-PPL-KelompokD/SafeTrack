<?php

namespace App\Http\Controllers;

use App\Models\SapCalculationLog;
use App\Services\SapCalculationService;
use App\Services\SapConversionService;
use App\Services\SapMonitoringService;
use App\Support\IdFormat;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Throwable;

class SapController extends Controller
{
    private const INDEX_ROUTE = 'sap.index';

    private const REFRESH_LOCK_SECONDS = 600;

    public const TARGET_HAZARD = 4;

    public const TARGET_INSPECTION = 3;

    public function __construct(
        protected SapCalculationService $sapService
    ) {}

    /**
     * Tampilkan halaman Monitoring Pencapaian SAP Bulanan.
     * Khusus Admin (UC-24 langkah 3 & UC-28).
     */
    public function index(Request $request, SapMonitoringService $monitoringService, SapConversionService $conversionService): View
    {
        $filter = $this->resolvePeriodRequest($request, true);
        $periodDate = $filter['period']->format('Y-m-01');

        try {
            $monitoringData = $monitoringService->getMonthlyMonitoringData($periodDate, $filter['search']);
            $monitoringData['nonHseStatuses'] = $conversionService->nonHseStatuses($monitoringData['summaries']);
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
     * Tampilkan pencapaian SAP pribadi karyawan (UC-24 langkah 4-5 & UC-29).
     */
    public function mine(Request $request, SapMonitoringService $monitoringService): View|RedirectResponse
    {
        $user = $request->user();

        if ($user->isAdmin()) {
            return redirect()->route(self::INDEX_ROUTE, $request->only(['month', 'year']));
        }

        abort_unless($user->role === 'employee', 403);

        $filter = $this->resolvePeriodRequest($request);
        $periodDate = $filter['period']->format('Y-m-01');

        $dataError = false;
        $isHse = false;
        $employeeSap = [];
        $conversions = collect();

        try {
            $user->loadMissing('department');
        } catch (Throwable $exception) {
            report($exception);
            $dataError = true;
        }

        if (! $dataError) {
            abort_unless($user->department !== null, 403);
            $isHse = (bool) $user->department->is_hse;

            try {
                $personal = $monitoringService->getEmployeePersonalData($user, $periodDate, $isHse);
                $employeeSap = $personal['employeeSap'];
                $conversions = $personal['conversions'];
            } catch (Throwable $exception) {
                Log::error('Gagal memuat pencapaian SAP pribadi karyawan.', [
                    'user_id' => $user->id,
                    'period' => $periodDate,
                    'exception' => $exception,
                ]);
                $dataError = true;
            }
        }

        return view('sap.mine', [
            'user' => $user,
            'userIsHse' => $isHse,
            'selectedYear' => $filter['year'],
            'selectedMonth' => $filter['month'],
            'periodCarbon' => $filter['period'],
            'employeeSap' => $employeeSap,
            'conversions' => $conversions,
            'dataError' => $dataError,
        ]);
    }

    /**
     * Eksekusi hitung ulang SAP bulanan oleh Admin (UC-28).
     */
    public function recalculate(Request $request): RedirectResponse
    {
        $period = $this->resolvePeriodRequest($request)['period'];
        $adminId = $request->user()->id;

        try {
            $lock = Cache::lock('sap:refresh:'.$period->toDateString(), self::REFRESH_LOCK_SECONDS);
            if (! $lock->get()) {
                return $this->redirectToSapPeriod($period, 'error', 'Rekap SAP untuk periode ini sedang diperbarui.');
            }

            try {
                $count = $this->sapService->recalculateAll($period, $adminId);
            } finally {
                rescue(static fn (): bool => $lock->release());
            }
        } catch (Throwable $exception) {
            SapCalculationLog::recordFailure([
                'trigger_type' => SapCalculationLog::MANUAL_REFRESH,
                'triggered_by' => $adminId,
                'period' => $period->toDateString(),
            ], $exception);

            return $this->redirectToSapPeriod(
                $period,
                'error',
                'Rekap pencapaian SAP gagal diperbarui. Data tidak berubah, silakan coba lagi.'
            );
        }

        return $this->redirectToSapPeriod(
            $period,
            'success',
            "Rekap pencapaian SAP berhasil diperbarui. ({$count} karyawan diproses)."
        );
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
        $now = Carbon::now(IdFormat::TZ);
        $year = (int) ($validated['year'] ?? $now->year);
        $month = (int) ($validated['month'] ?? $now->month);

        return [
            'year' => $year,
            'month' => $month,
            'period' => Carbon::createFromDate($year, $month, 1, IdFormat::TZ)->startOfMonth(),
            'search' => $includeSearch ? trim((string) ($validated['search'] ?? '')) : '',
        ];
    }

    private function redirectToSapPeriod(Carbon $periodCarbon, string $flashType, string $message): RedirectResponse
    {
        return redirect()
            ->route(self::INDEX_ROUTE, [
                'year' => $periodCarbon->year,
                'month' => $periodCarbon->month,
            ])
            ->with($flashType, $message);
    }
}
