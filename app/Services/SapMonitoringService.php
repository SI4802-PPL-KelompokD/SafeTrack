<?php

namespace App\Services;

use App\Models\KonversiPoinSap;
use App\Models\SapMonthlySummary;
use App\Models\SapTarget;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class SapMonitoringService
{
    /**
     * @var array<string, array{activity: string, column: string}>
     */
    private const HSE_ACTIVITIES = [
        'hazard' => ['activity' => SapCalculationService::ACTIVITY_HAZARD, 'column' => 'hazard_count'],
        'inspection' => ['activity' => SapCalculationService::ACTIVITY_INSPECTION, 'column' => 'inspection_count'],
        'safety_talk' => ['activity' => SapCalculationService::ACTIVITY_SAFETY_TALK, 'column' => 'safety_talk_count'],
    ];

    /**
     * Memuat seluruh dataset monitoring SAP bulanan untuk halaman Admin (/sap).
     *
     * @return array<string, mixed>
     */
    public function getMonthlyMonitoringData(string $periodDate, string $search = ''): array
    {
        $hse = $this->fetchHseAchievements($periodDate, $search);

        return array_merge(
            [
                'summaries' => $this->fetchTopNonHseSummaries($periodDate, $search),
                'hseRows' => $hse['rows'],
                'hasTargetData' => $hse['hasTargetData'],
                'conversionRecords' => $this->fetchConversionRecords($periodDate, $search),
                'dataError' => false,
            ],
            $this->calculateMonthlyStats($periodDate)
        );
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
    private function fetchTopNonHseSummaries(string $periodDate, string $search): Collection
    {
        return SapMonthlySummary::query()
            ->with([
                'user.employeeRegistry',
                'department',
                'eligibleReward',
                'conversions.aturanKonversi',
            ])
            ->where('period', $periodDate)
            ->where('is_hse_snapshot', false)
            ->whereHas('user', function (Builder $query) use ($search): void {
                $this->constrainEmployeeByDepartment($query, false, $search);
            })
            ->orderByDesc('total_points')
            ->orderBy('user_id')
            ->limit(3)
            ->get();
    }

    /**
     * @return array{rows: LengthAwarePaginator, hasTargetData: bool}
     */
    private function fetchHseAchievements(string $periodDate, string $search): array
    {
        $targetRecords = SapTarget::query()
            ->where('period', $periodDate)
            ->get()
            ->groupBy('user_id')
            ->map(static fn (Collection $targets): Collection => $targets->keyBy('activity'));

        $hseSummaries = SapMonthlySummary::query()
            ->with([
                'user.employeeRegistry',
                'department',
                'conversions.aturanKonversi',
            ])
            ->where('period', $periodDate)
            ->where('is_hse_snapshot', true)
            ->whereHas('user', function (Builder $query) use ($search): void {
                $this->constrainEmployeeByDepartment($query, true, $search);
            })
            ->orderBy('user_id')
            ->paginate(15)
            ->withQueryString();

        return [
            'rows' => $hseSummaries->through(fn (SapMonthlySummary $summary): array => $this->formatHseRow($summary, $targetRecords)),
            'hasTargetData' => $targetRecords->isNotEmpty(),
        ];
    }

    /**
     * @param  Collection<int, Collection<string, SapTarget>>  $targetRecords
     * @return array<string, mixed>
     */
    private function formatHseRow(SapMonthlySummary $summary, Collection $targetRecords): array
    {
        $userTargets = $targetRecords->get($summary->user_id, collect());
        $activities = [];

        foreach (self::HSE_ACTIVITIES as $key => $meta) {
            $target = $userTargets->get($meta['activity'])?->target_count;
            $actual = (int) $summary->{$meta['column']};
            $activities[$key] = [
                'actual' => $actual,
                'target' => $target,
                'percentage' => $target !== null && $target > 0
                    ? round(($actual / $target) * 100, 1)
                    : null,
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
        $baseStatsQuery = SapMonthlySummary::query()->where('period', $periodDate);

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

    private function constrainEmployeeByDepartment(Builder $query, bool $isHse, string $search): void
    {
        $query->where('role', 'employee')
            ->whereHas('department', fn (Builder $departmentQuery) => $departmentQuery->where('is_hse', $isHse));

        $this->applyUserSearchFilter($query, $search);
    }

    private function applyUserSearchFilter(Builder $query, string $search): void
    {
        if ($search === '') {
            return;
        }

        $query->where(function (Builder $userQuery) use ($search): void {
            $userQuery->where('name', 'like', "%{$search}%")
                ->orWhere('username', 'like', "%{$search}%")
                ->orWhereHas('employeeRegistry', function (Builder $registryQuery) use ($search): void {
                    $registryQuery->where('nik', 'like', "%{$search}%")
                        ->orWhere('full_name', 'like', "%{$search}%");
                });
        });
    }
}
