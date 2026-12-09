<?php

namespace App\Http\Controllers;

use App\Models\KonversiPoinSap;
use App\Models\SapCalculationLog;
use App\Models\SapMonthlySummary;
use App\Models\SapTarget;
use App\Services\SapCalculationService;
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

        $selectedYear = (int) ($validated['year'] ?? Carbon::now()->year);
        $selectedMonth = (int) ($validated['month'] ?? Carbon::now()->month);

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
                ->where(function ($query): void {
                    $query->where('total_points', '>', 0)
                        ->orWhereRaw('(hazard_count + inspection_count + safety_talk_count) > 0');
                })
                ->whereHas('user', function ($query) use ($searchUsers): void {
                    $query->where('role', 'employee')
                        ->whereHas('department', fn ($departmentQuery) => $departmentQuery->where('is_hse', false)
                        );

                    $searchUsers($query);
                })
                ->orderByDesc('total_points')
                ->orderByRaw('(hazard_count + inspection_count + safety_talk_count) desc')
                ->orderBy('user_id')
                ->limit(3)
                ->get();

            /*
             * TARGET AKTIVITAS HSE
             */
            $targetRecords = SapTarget::query()
                ->where('period', $periodDate)
                ->get()
                ->groupBy('user_id')
                ->map(
                    fn (Collection $targets): Collection => $targets->keyBy('activity')
                );

            $activityTargets = [
                'hazard' => SapCalculationService::ACTIVITY_HAZARD,
                'inspection' => SapCalculationService::ACTIVITY_INSPECTION,
                'safety_talk' => SapCalculationService::ACTIVITY_SAFETY_TALK,
            ];

            $defaultTargets = [
                'hazard' => self::TARGET_HAZARD,
                'inspection' => self::TARGET_INSPECTION,
                'safety_talk' => null,
            ];

            /*
             * DATA PENCAPAIAN KARYAWAN HSE (termasuk Admin HSE sesuai Tabel 1 laporan)
             */
            $hseSummaries = SapMonthlySummary::query()
                ->with([
                    'user.employeeRegistry',
                    'department',
                    'conversions.aturanKonversi',
                ])
                ->where('period', $periodDate)
                ->where('is_hse_snapshot', true)
                ->whereHas('user', function ($query) use ($searchUsers): void {
                    $query->whereHas('department', fn ($departmentQuery) => $departmentQuery->where('is_hse', true));

                    $searchUsers($query);
                })
                ->orderBy('user_id')
                ->paginate(15)
                ->withQueryString();

            $hasTargetData = $targetRecords->isNotEmpty() || $hseSummaries->isNotEmpty();

            /*
             * Ubah setiap data HSE menjadi format yang dibutuhkan Blade.
             */
            $hseRows = $hseSummaries->through(
                function (SapMonthlySummary $summary) use (
                    $activityTargets,
                    $defaultTargets,
                    $targetRecords
                ): array {
                    $userTargets = $targetRecords->get(
                        $summary->user_id,
                        collect()
                    );

                    $activities = [];

                    foreach ($activityTargets as $key => $activity) {
                        $configuredTarget = $userTargets->get($activity)?->target_count;
                        $target = $configuredTarget ?? $defaultTargets[$key];

                        $actual = (int) $summary->{match ($key) {
                            'hazard' => 'hazard_count',
                            'inspection' => 'inspection_count',
                            'safety_talk' => 'safety_talk_count',
                        }};

                        $activities[$key] = [
                            'actual' => $actual,
                            'target' => $target,
                            'percentage' => $target !== null && $target > 0
                                ? min(100.0, round(($actual / $target) * 100, 1))
                                : null,
                            'remaining' => $target !== null ? max($target - $actual, 0) : null,
                        ];
                    }

                    return [
                        'name' => $summary->user?->name ?? 'Karyawan',
                        'department' => $summary->department?->name ?? '-',
                        'hazard' => $activities['hazard'],
                        'inspection' => $activities['inspection'],
                        'safety_talk' => $activities['safety_talk'],
                        'total_points' => (int) $summary->total_points,
                        'target_met' => $summary->target_met,
                        'conversions' => $summary->conversions,
                    ];
                }
            );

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
        $user->loadMissing('department');

        if ($user->isAdmin()) {
            return redirect()->route('sap.index', $request->only(['month', 'year']));
        }

        abort_unless($user->role === 'employee' && $user->department !== null, 403);

        $validated = $request->validate([
            'month' => ['sometimes', 'required', 'integer', 'between:1,12'],
            'year' => ['sometimes', 'required', 'integer', 'between:2000,2050'],
        ]);

        $selectedYear = (int) ($validated['year'] ?? Carbon::now()->year);
        $selectedMonth = (int) ($validated['month'] ?? Carbon::now()->month);

        $periodCarbon = Carbon::createFromDate($selectedYear, $selectedMonth, 1)->startOfMonth();
        $periodDate = $periodCarbon->format('Y-m-01');
        $isHse = (bool) $user->department->is_hse;

        $dataError = false;
        $historySummaries = collect();
        $conversions = collect();

        $employeeSap = [
            'hazard' => $this->progress(0, $isHse ? self::TARGET_HAZARD : null),
            'inspection' => $this->progress(0, $isHse ? self::TARGET_INSPECTION : null),
            'safety_talk' => 0,
            'resolution' => 0,
            'total_contribution' => 0,
            'total_points' => 0,
            'target_met' => null,
            'reward_eligible' => false,
            'has_data' => false,
            'has_target' => $isHse,
        ];

        try {
            $summary = SapMonthlySummary::query()
                ->with(['eligibleReward', 'conversions.aturanKonversi'])
                ->where('user_id', $user->id)
                ->where('period', $periodDate)
                ->first();

            $targetRecords = $isHse
                ? SapTarget::query()
                    ->where('user_id', $user->id)
                    ->where('period', $periodDate)
                    ->get()
                    ->keyBy('activity')
                : collect();

            $hazardTarget = $isHse
                ? ($targetRecords->get(SapCalculationService::ACTIVITY_HAZARD)?->target_count ?? self::TARGET_HAZARD)
                : null;
            $inspectionTarget = $isHse
                ? ($targetRecords->get(SapCalculationService::ACTIVITY_INSPECTION)?->target_count ?? self::TARGET_INSPECTION)
                : null;

            if ($summary) {
                $hazard = (int) $summary->hazard_count;
                $inspection = (int) $summary->inspection_count;
                $safetyTalk = (int) $summary->safety_talk_count;
                $resolution = (int) $summary->resolution_count;
                $contribution = $hazard + $inspection + $safetyTalk;

                $employeeSap['hazard'] = $this->progress($hazard, $hazardTarget);
                $employeeSap['inspection'] = $this->progress($inspection, $inspectionTarget);
                $employeeSap['safety_talk'] = $safetyTalk;
                $employeeSap['resolution'] = $resolution;
                $employeeSap['total_contribution'] = $contribution;
                $employeeSap['total_points'] = (int) $summary->total_points;
                $employeeSap['target_met'] = $summary->target_met;
                $employeeSap['reward_eligible'] = (bool) $summary->reward_eligible;
                $employeeSap['has_data'] = $contribution > 0 || (int) $summary->total_points > 0;

                $conversions = $summary->conversions ?? collect();
            } elseif ($isHse) {
                $employeeSap['hazard'] = $this->progress(0, $hazardTarget);
                $employeeSap['inspection'] = $this->progress(0, $inspectionTarget);
            }

            $historySummaries = SapMonthlySummary::query()
                ->with(['conversions.aturanKonversi', 'eligibleReward'])
                ->where('user_id', $user->id)
                ->where('period', '<', $periodDate)
                ->orderByDesc('period')
                ->limit(12)
                ->get();
        } catch (Throwable $e) {
            Log::error('Gagal memuat pencapaian SAP pribadi karyawan.', [
                'user_id' => $user->id,
                'period' => $periodDate,
                'exception' => $e,
            ]);
            $dataError = true;
        }

        return view('sap.mine', [
            'user' => $user,
            'userIsHse' => $isHse,
            'selectedYear' => $selectedYear,
            'selectedMonth' => $selectedMonth,
            'periodCarbon' => $periodCarbon,
            'periodDate' => $periodDate,
            'employeeSap' => $employeeSap,
            'conversions' => $conversions,
            'historySummaries' => $historySummaries,
            'dataError' => $dataError,
        ]);
    }

    /**
     * Hitung realisasi, persentase, dan sisa target untuk tampilan karyawan.
     *
     * @return array{actual: int, target: int|null, percentage: float|null, remaining: int|null}
     */
    protected function progress(int $actual, ?int $target): array
    {
        return [
            'actual' => $actual,
            'target' => $target,
            'percentage' => $target !== null && $target > 0
                ? min(100.0, round(($actual / $target) * 100, 1))
                : null,
            'remaining' => $target !== null ? max($target - $actual, 0) : null,
        ];
    }
}
