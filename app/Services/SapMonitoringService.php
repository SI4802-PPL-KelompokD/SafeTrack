<?php

namespace App\Services;

use App\Http\Controllers\SapController;
use App\Models\KonversiPoinSap;
use App\Models\SapMonthlySummary;
use App\Models\SapTarget;
use App\Models\User;
use App\Services\Dashboard\DashboardSapService;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class SapMonitoringService
{
    private const CONVERSION_RELATION = 'conversions.aturanKonversi';

    public function __construct(
        private readonly DashboardSapService $dashboardSapService,
    ) {}

    /**
     * Memuat seluruh dataset monitoring SAP bulanan untuk halaman Admin (/sap).
     *
     * @return array<string, mixed>
     */
    public function getMonthlyMonitoringData(string $periodDate, string $search = ''): array
    {
        $hse = $this->fetchHseMonitoring($periodDate, $search);

        return array_merge(
            [
                'summaries' => $this->fetchTopNonHseEmployees($periodDate, $search),
                'hseRows' => $hse['hseRows'],
                'hasTargetData' => $hse['hasTargetData'],
                'conversionRecords' => $this->fetchConversionRecords($periodDate, $search),
                'dataError' => false,
            ],
            $this->calculateMonthlyStats($periodDate)
        );
    }

    /**
     * Memuat data pencapaian SAP pribadi karyawan (/pencapaian-sap).
     *
     * @return array{employeeSap: array<string, mixed>, conversions: Collection<int, KonversiPoinSap>}
     */
    public function getEmployeePersonalData(User $user, string $periodDate, bool $isHse): array
    {
        $summary = SapMonthlySummary::query()
            ->with(['eligibleReward', self::CONVERSION_RELATION])
            ->where('user_id', $user->id)
            ->where('period', $periodDate)
            ->first();

        $totalPoints = (int) ($summary?->total_points ?? 0);
        $employeeSap = ['total_points' => $totalPoints];
        $conversions = $summary?->conversionsForCategory($isHse) ?? collect();

        if ($isHse) {
            $targets = $user->sapTargets()->where('period', $periodDate)->get()->keyBy('activity');
            $employeeSap += $this->buildHseProgress($summary, $targets) + ['target_met' => $summary?->target_met];
        } else {
            $employeeSap += [
                'hazard_count' => (int) ($summary?->hazard_count ?? 0),
                'inspection_count' => (int) ($summary?->inspection_count ?? 0),
                'safety_talk_count' => (int) ($summary?->safety_talk_count ?? 0),
                'resolution_count' => (int) ($summary?->resolution_count ?? 0),
                'reward_eligible' => (bool) ($summary?->reward_eligible || $conversions->isNotEmpty()),
                'eligible_reward' => $summary?->eligibleReward,
                'next_reward' => $this->dashboardSapService->findNextReward($totalPoints),
            ];
        }

        return [
            'employeeSap' => $employeeSap,
            'conversions' => $conversions,
        ];
    }

    /**
     * Nilai default aman saat terjadi kegagalan query database pada monitoring SAP.
     *
     * @return array<string, mixed>
     */
    public function emptyMonitoringFallback(): array
    {
        return [
            'summaries' => collect(),
            'hseRows' => collect(),
            'conversionRecords' => collect(),
            'hasTargetData' => false,
            'dataError' => true,
            'lastUpdatedAt' => null,
            'totalPoints' => 0,
            'participatingEmployees' => 0,
            'totalEmployeesRecapped' => 0,
            'targetMetCount' => 0,
            'rewardEligibleCount' => 0,
            'averagePoints' => 0,
        ];
    }

    /**
     * @return Collection<int, SapMonthlySummary>
     */
    private function fetchTopNonHseEmployees(string $periodDate, string $search): Collection
    {
        return SapMonthlySummary::query()
            ->with([
                'user.employeeRegistry',
                'department',
                'eligibleReward',
                self::CONVERSION_RELATION,
            ])
            ->where('period', $periodDate)
            ->where('is_hse_snapshot', false)
            ->whereRaw('(hazard_count + inspection_count + safety_talk_count + resolution_count) > 0')
            ->whereHas('user', function (Builder $query) use ($search): void {
                $this->constrainActiveDepartmentEmployee($query, false, $search);
            })
            ->orderByDesc('total_points')
            ->orderBy('user_id')
            ->limit(3)
            ->get();
    }

    /**
     * @return array{hseRows: LengthAwarePaginator<int, array<string, mixed>>, hasTargetData: bool}
     */
    private function fetchHseMonitoring(string $periodDate, string $search): array
    {
        $targetRecords = SapTarget::query()
            ->where('period', $periodDate)
            ->whereHas('user', fn (Builder $query) => $this->constrainActiveDepartmentEmployee($query, true))
            ->get()
            ->groupBy('user_id')
            ->map(static fn (Collection $targets): Collection => $targets->keyBy('activity'));

        $hseUsers = User::query()
            ->with(['department', 'sapMonthlySummaries' => fn ($query) => $query
                ->where('period', $periodDate)
                ->with(['department', self::CONVERSION_RELATION])])
            ->tap(fn (Builder $query) => $this->constrainActiveDepartmentEmployee($query, true, $search));

        $hseRows = $hseUsers->orderBy('name')
            ->orderBy('id')
            ->paginate(15)
            ->withQueryString()
            ->through(function (User $employee) use ($targetRecords): array {
                $summary = $employee->sapMonthlySummaries->first();
                $targets = $targetRecords->get($employee->id, collect());

                return [
                    ...$this->buildHseProgress($summary, $targets),
                    'name' => $employee->name,
                    'department' => $summary?->department?->name ?? $employee->department?->name ?? '-',
                    'total_points' => $summary?->total_points,
                    'target_met' => $summary?->target_met,
                    'conversions' => $summary?->conversionsForCategory(true) ?? collect(),
                ];
            });

        return [
            'hseRows' => $hseRows,
            'hasTargetData' => $targetRecords->isNotEmpty(),
        ];
    }

    /**
     * @return Collection<int, KonversiPoinSap>
     */
    private function fetchConversionRecords(string $periodDate, string $search): Collection
    {
        return KonversiPoinSap::query()
            ->with([
                'rekapSap.user.employeeRegistry',
                'rekapSap.department',
                'aturanKonversi',
            ])
            ->whereHas('rekapSap', function (Builder $rekapQuery) use ($periodDate, $search): void {
                $rekapQuery->where('period', $periodDate)
                    ->whereHas('user', fn (Builder $userQuery) => $this->applyUserSearchFilter($userQuery, $search));
            })
            ->orderByDesc('dikonversi_at')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * @return array<string, mixed>
     */
    private function calculateMonthlyStats(string $periodDate): array
    {
        $baseStatsQuery = SapMonthlySummary::query()->where('period', $periodDate)
            ->whereHas('user', fn (Builder $query) => $query
                ->where('role', 'employee')->where('is_active', true)->whereNotNull('department_id'));

        $totalPoints = (int) (clone $baseStatsQuery)->sum('total_points');
        $totalEmployeesRecapped = (int) (clone $baseStatsQuery)->count();
        $lastUpdatedAt = (clone $baseStatsQuery)->whereNotNull('calculated_at')->max('calculated_at');

        return [
            'totalPoints' => $totalPoints,
            'participatingEmployees' => (int) (clone $baseStatsQuery)->where('total_points', '>', 0)->count(),
            'totalEmployeesRecapped' => $totalEmployeesRecapped,
            'targetMetCount' => (int) (clone $baseStatsQuery)->hseTargetMet()->count(),
            'rewardEligibleCount' => (int) (clone $baseStatsQuery)->rewardEligible()->count(),
            'averagePoints' => $totalEmployeesRecapped > 0 ? round($totalPoints / $totalEmployeesRecapped, 1) : 0,
            'lastUpdatedAt' => $lastUpdatedAt ? Carbon::parse($lastUpdatedAt) : null,
        ];
    }

    /**
     * @param  Collection<string, SapTarget>  $targets
     * @return array<string, mixed>
     */
    private function buildHseProgress(?SapMonthlySummary $summary, Collection $targets): array
    {
        $activities = [
            'hazard' => $this->calculateIndicatorProgress(
                $summary?->hazard_count,
                $targets->get(SapCalculationService::ACTIVITY_HAZARD)?->target_count ?? SapController::TARGET_HAZARD
            ),
            'inspection' => $this->calculateIndicatorProgress(
                $summary?->inspection_count,
                $targets->get(SapCalculationService::ACTIVITY_INSPECTION)?->target_count ?? SapController::TARGET_INSPECTION
            ),
            'safety_talk' => $this->calculateIndicatorProgress(
                $summary?->safety_talk_count,
                $targets->get(SapCalculationService::ACTIVITY_SAFETY_TALK)?->target_count
            ),
        ];

        $average = collect($activities)->avg('ratio');

        return $activities + [
            'percentage' => $average === null ? null : min(100.0, $average),
            'has_data' => $summary !== null,
            'has_target' => $targets->isNotEmpty(),
        ];
    }

    /**
     * @return array{actual: int|null, target: int|null, ratio: float|null, percentage: float|null, remaining: int|null}
     */
    private function calculateIndicatorProgress(?int $actual, ?int $target): array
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

    private function constrainActiveDepartmentEmployee(
        Builder $query,
        bool $isHse,
        string $search = '',
    ): void {
        $query->where('role', 'employee')
            ->where('is_active', true)
            ->whereHas('department', fn (Builder $departmentQuery) => $departmentQuery->where('is_hse', $isHse));

        $this->applyUserSearchFilter($query, $search);
    }

    private function applyUserSearchFilter(Builder $query, string $search): void
    {
        if ($search === '') {
            return;
        }

        $like = "%{$search}%";

        $query->where(function (Builder $userQuery) use ($like): void {
            $userQuery->where('name', 'like', $like)
                ->orWhere('username', 'like', $like)
                ->orWhereHas('employeeRegistry', fn (Builder $registryQuery) => $registryQuery
                    ->where('nik', 'like', $like)
                    ->orWhere('full_name', 'like', $like));
        });
    }
}
