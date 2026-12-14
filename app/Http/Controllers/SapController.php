<?php

namespace App\Http\Controllers;

use App\Models\KonversiPoinSap;
use App\Models\SapCalculationLog;
use App\Models\SapMonthlySummary;
use App\Models\SapTarget;
use App\Models\User;
use App\Services\SapCalculationService;
use App\Support\IdFormat;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Throwable;

class SapController extends Controller
{
    public const TARGET_HAZARD = 4;

    public const TARGET_INSPECTION = 3;

    protected SapCalculationService $sapService;

    public function __construct(SapCalculationService $sapService)
    {
        $this->sapService = $sapService;
    }

    /**
     * Tampilkan halaman Monitoring Pencapaian SAP Bulanan.
     * Khusus Admin (UC-24 langkah 3 & UC-28).
     */
    public function index(Request $request): View
    {
        $validated = $request->validate([
            'month' => ['sometimes', 'required', 'integer', 'between:1,12'],
            'year' => ['sometimes', 'required', 'integer', 'between:2000,2050'],
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $selectedYear = (int) ($validated['year'] ?? Carbon::now(IdFormat::TZ)->year);
        $selectedMonth = (int) ($validated['month'] ?? Carbon::now(IdFormat::TZ)->month);

        $periodCarbon = Carbon::createFromDate(
            $selectedYear,
            $selectedMonth,
            1
        )->startOfMonth();

        $periodDate = $periodCarbon->format('Y-m-01');
        $search = trim($validated['search'] ?? '');

        $summaries = collect();
        $hseRows = collect();
        $conversionRecords = collect();
        $hasTargetData = false;
        $dataError = false;
        $lastUpdatedAt = null;

        $totalPoints = 0;
        $participatingEmployees = 0;
        $totalEmployeesRecapped = 0;
        $targetMetCount = 0;
        $rewardEligibleCount = 0;
        $averagePoints = 0;

        try {
            /*
             * Filter pencarian karyawan berdasarkan:
             * - Nama
             * - Username
             * - NIK
             * - Nama lengkap pada employee registry
             */
            $searchUsers = static function ($query) use ($search): void {
                if ($search === '') {
                    return;
                }

                $query->where(function ($userQuery) use ($search): void {
                    $userQuery->where('name', 'like', "%{$search}%")
                        ->orWhere('username', 'like', "%{$search}%")
                        ->orWhereHas('employeeRegistry', function ($registryQuery) use ($search): void {
                            $registryQuery->where('nik', 'like', "%{$search}%")
                                ->orWhere('full_name', 'like', "%{$search}%");
                        });
                });
            };

            /*
             * TOP 3 KARYAWAN NON-HSE
             * Hanya menampilkan tiga karyawan aktif berkontribusi dengan poin tertinggi.
             */
            $summaries = SapMonthlySummary::query()
                ->with([
                    'user.employeeRegistry',
                    'department',
                    'eligibleReward',
                    'conversions.aturanKonversi',
                ])
                ->where('period', $periodDate)
                ->where('is_hse_snapshot', false)
                ->whereRaw('(hazard_count + inspection_count + safety_talk_count) > 0')
                ->whereHas('user', function ($query) use ($searchUsers): void {
                    $query->where('role', 'employee')
                        ->whereHas('department', fn ($departmentQuery) => $departmentQuery->where('is_hse', false)
                        );

                    $searchUsers($query);
                })
                ->orderByRaw('(hazard_count + inspection_count + safety_talk_count) DESC')
                ->orderBy('user_id')
                ->limit(3)
                ->get();

            /*
             * TARGET AKTIVITAS HSE
             */
            $targetRecords = SapTarget::query()
                ->where('period', $periodDate)
                ->whereHas('user', fn ($query) => $query
                    ->where('role', 'employee')
                    ->where('is_active', true)
                    ->whereHas('department', fn ($department) => $department->where('is_hse', true)))
                ->get()
                ->groupBy('user_id')
                ->map(
                    fn (Collection $targets): Collection => $targets->keyBy('activity')
                );

            $hseUsers = User::query()
                ->with(['department', 'sapMonthlySummaries' => fn ($query) => $query
                    ->where('period', $periodDate)->with(['department', 'conversions.aturanKonversi'])])
                ->where('role', 'employee')
                ->where('is_active', true)
                ->whereHas('department', fn ($query) => $query->where('is_hse', true));
            $searchUsers($hseUsers);

            $hasTargetData = $targetRecords->isNotEmpty();
            $hseRows = $hseUsers->orderBy('name')->orderBy('id')->paginate(15)->withQueryString()
                ->through(function (User $employee) use ($targetRecords): array {
                    $summary = $employee->sapMonthlySummaries->first();
                    $targets = $targetRecords->get($employee->id, collect());

                    return [
                        ...$this->hseProgress($summary, $targets),
                        'name' => $employee->name,
                        'department' => $summary?->department?->name ?? $employee->department?->name ?? '-',
                        'total_points' => $summary?->total_points,
                        'target_met' => $summary?->target_met,
                        'conversions' => $summary?->conversions ?? collect(),
                    ];
                });

            /*
             * DAFTAR HASIL KONVERSI POIN SAP (UC-26)
             */
            $conversionRecords = KonversiPoinSap::query()
                ->with([
                    'rekapSap.user.employeeRegistry',
                    'rekapSap.department',
                    'aturanKonversi',
                ])
                ->whereHas('rekapSap', function ($rekapQuery) use ($periodDate, $searchUsers): void {
                    $rekapQuery->where('period', $periodDate)
                        ->whereHas('user', function ($userQuery) use ($searchUsers): void {
                            $searchUsers($userQuery);
                        });
                })
                ->orderByDesc('dikonversi_at')
                ->orderByDesc('id')
                ->get();

            /*
             * STATISTIK REKAP SAP BULANAN
             */
            $baseStatsQuery = SapMonthlySummary::query()
                ->where('period', $periodDate);

            $totalPoints = (int) (clone $baseStatsQuery)
                ->sum('total_points');

            $participatingEmployees = (int) (clone $baseStatsQuery)
                ->where('total_points', '>', 0)
                ->count();

            $totalEmployeesRecapped = (int) (clone $baseStatsQuery)
                ->count();

            $targetMetCount = (int) (clone $baseStatsQuery)
                ->where(function ($query): void {
                    $query->where('target_met', true)
                        ->orWhere(function ($subQuery): void {
                            $subQuery->where('is_hse_snapshot', true)
                                ->whereHas('conversions');
                        });
                })
                ->count();

            $rewardEligibleCount = (int) (clone $baseStatsQuery)
                ->where(function ($query): void {
                    $query->where('reward_eligible', true)
                        ->orWhere(function ($subQuery): void {
                            $subQuery->where('is_hse_snapshot', false)
                                ->whereHas('conversions');
                        });
                })
                ->count();

            $averagePoints = $totalEmployeesRecapped > 0
                ? round($totalPoints / $totalEmployeesRecapped, 1)
                : 0;

            // UC-28 langkah 2: Waktu terakhir diperbarui (global)
            $lastUpdatedAt = (clone $baseStatsQuery)
                ->whereNotNull('calculated_at')
                ->max('calculated_at');

        } catch (Throwable $exception) {
            Log::error('Gagal memuat monitoring pencapaian SAP.', [
                'period' => $periodDate,
                'exception' => $exception,
            ]);

            $summaries = collect();
            $hseRows = collect();
            $conversionRecords = collect();
            $hasTargetData = false;
            $dataError = true;
            $lastUpdatedAt = null;

            $totalPoints = 0;
            $participatingEmployees = 0;
            $totalEmployeesRecapped = 0;
            $targetMetCount = 0;
            $rewardEligibleCount = 0;
            $averagePoints = 0;
        }

        return view('sap.index', [
            'summaries' => $summaries,
            'selectedYear' => $selectedYear,
            'selectedMonth' => $selectedMonth,
            'periodCarbon' => $periodCarbon,
            'periodDate' => $periodDate,
            'totalPoints' => $totalPoints,
            'participatingEmployees' => $participatingEmployees,
            'totalEmployeesRecapped' => $totalEmployeesRecapped,
            'targetMetCount' => $targetMetCount,
            'rewardEligibleCount' => $rewardEligibleCount,
            'averagePoints' => $averagePoints,
            'hseRows' => $hseRows,
            'conversionRecords' => $conversionRecords,
            'hasTargetData' => $hasTargetData,
            'dataError' => $dataError,
            'search' => $search,
            'lastUpdatedAt' => $lastUpdatedAt ? Carbon::parse($lastUpdatedAt) : null,
        ]);
    }

    /**
     * Eksekusi hitung ulang SAP bulanan oleh Admin.
     */
    public function recalculate(Request $request)
    {
        $validated = $request->validate([
            'month' => ['sometimes', 'required', 'integer', 'between:1,12'],
            'year' => ['sometimes', 'required', 'integer', 'between:2000,2050'],
        ]);

        $selectedYear = (int) ($validated['year'] ?? Carbon::now()->year);
        $selectedMonth = (int) ($validated['month'] ?? Carbon::now()->month);

        $periodCarbon = Carbon::createFromDate(
            $selectedYear,
            $selectedMonth,
            1
        )->startOfMonth();

        try {
            $processedCount = $this->sapService->recalculateAll($periodCarbon);

            // K2: Catat keberhasilan refresh ke log perhitungan
            SapCalculationLog::create([
                'trigger_type' => 'manual_refresh',
                'triggered_by' => Auth::id(),
                'period' => $periodCarbon->format('Y-m-01'),
                'status' => 'success',
                'processed_count' => $processedCount,
            ]);

            return redirect()
                ->route('sap.index', [
                    'year' => $selectedYear,
                    'month' => $selectedMonth,
                ])
                ->with(
                    'success',
                    "Rekap pencapaian SAP berhasil diperbarui. ({$processedCount} karyawan diproses)."
                );

        } catch (Throwable $e) {
            Log::error('Kesalahan saat menjalankan hitung ulang SAP: '.$e->getMessage(), [
                'exception' => $e,
                'year' => $selectedYear,
                'month' => $selectedMonth,
            ]);

            // K2: Catat kegagalan refresh ke log perhitungan
            SapCalculationLog::create([
                'trigger_type' => 'manual_refresh',
                'triggered_by' => Auth::id(),
                'period' => $periodCarbon->format('Y-m-01'),
                'status' => 'failed',
                'error_message' => mb_substr($e->getMessage(), 0, 1000),
            ]);

            return redirect()
                ->route('sap.index', [
                    'year' => $selectedYear,
                    'month' => $selectedMonth,
                ])
                ->with(
                    'error',
                    'Rekap pencapaian SAP gagal diperbarui. Data tidak berubah, silakan coba lagi.'
                );
        }
    }

    /**
     * Tampilkan pencapaian SAP pribadi karyawan (UC-24 langkah 4-5 & UC-29).
     * - Karyawan HSE: realisasi terhadap target bulanan, persentase, sisa target, status target, riwayat.
     * - Karyawan Non-HSE: akumulasi poin/kontribusi dan reward (tanpa target wajib), riwayat.
     */
    public function mine(Request $request): View|RedirectResponse
    {
        $user = $request->user();

        if ($user->isAdmin()) {
            return redirect()->route('sap.index', $request->only(['month', 'year']));
        }

        abort_unless($user->role === 'employee', 403);

        $validated = $request->validate([
            'month' => ['sometimes', 'required', 'integer', 'between:1,12'],
            'year' => ['sometimes', 'required', 'integer', 'between:2000,2050'],
        ]);

        $now = Carbon::now(IdFormat::TZ);
        $selectedYear = (int) ($validated['year'] ?? $now->year);
        $selectedMonth = (int) ($validated['month'] ?? $now->month);
        $periodCarbon = Carbon::createFromDate($selectedYear, $selectedMonth, 1, IdFormat::TZ)->startOfMonth();
        $periodDate = $periodCarbon->format('Y-m-01');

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
                $summary = SapMonthlySummary::query()
                    ->when($isHse, fn ($query) => $query->with('conversions.aturanKonversi'))
                    ->where('user_id', $user->id)
                    ->where('period', $periodDate)
                    ->first();

                $employeeSap = ['total_points' => (int) ($summary?->total_points ?? 0)];

                if ($isHse) {
                    $targets = $user->sapTargets()->where('period', $periodDate)->get()->keyBy('activity');
                    $employeeSap += $this->hseProgress($summary, $targets) + ['target_met' => $summary?->target_met];
                    $conversions = $summary?->conversions ?? collect();
                }
            } catch (Throwable $exception) {
                Log::error('Gagal memuat pencapaian SAP pribadi karyawan.', [
                    'user_id' => $user->id,
                    'period' => $periodDate,
                    'exception' => $exception,
                ]);
                $dataError = true;
                $employeeSap = [];
                $conversions = collect();
            }
        }

        return view('sap.mine', [
            'user' => $user,
            'userIsHse' => $isHse,
            'selectedYear' => $selectedYear,
            'selectedMonth' => $selectedMonth,
            'periodCarbon' => $periodCarbon,
            'employeeSap' => $employeeSap,
            'conversions' => $conversions,
            'dataError' => $dataError,
        ]);
    }

    /**
     * @param  Collection<string, SapTarget>  $targets
     * @return array<string, mixed>
     */
    private function hseProgress(?SapMonthlySummary $summary, Collection $targets): array
    {
        $activities = [
            'hazard' => $this->progress($summary?->hazard_count, $targets->get(SapCalculationService::ACTIVITY_HAZARD)?->target_count ?? self::TARGET_HAZARD),
            'inspection' => $this->progress($summary?->inspection_count, $targets->get(SapCalculationService::ACTIVITY_INSPECTION)?->target_count ?? self::TARGET_INSPECTION),
            'safety_talk' => $this->progress($summary?->safety_talk_count, $targets->get(SapCalculationService::ACTIVITY_SAFETY_TALK)?->target_count),
        ];

        $average = collect($activities)->avg('ratio');

        return $activities + [
            'percentage' => $average === null ? null : min(100.0, $average),
            'has_data' => $summary !== null,
            'has_target' => $targets->isNotEmpty(),
        ];
    }

    /** @return array{actual: int|null, target: int|null, ratio: float|null, percentage: float|null, remaining: int|null} */
    private function progress(?int $actual, ?int $target): array
    {
        $ratio = $actual !== null && $target > 0 ? ($actual / $target) * 100 : null;

        return [
            'actual' => $actual,
            'target' => $target,
            'ratio' => $ratio,
            'percentage' => $ratio === null ? null : min(100.0, $ratio),
            'remaining' => $actual !== null && $target !== null ? max($target - $actual, 0) : null,
        ];
    }
}
