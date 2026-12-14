<?php

namespace App\Services;

use App\Models\AturanKonversiPoin;
use App\Models\DailyInspection;
use App\Models\Department;
use App\Models\HazardReport;
use App\Models\Reward;
use App\Models\SafetyTalk;
use App\Models\SapMonthlySummary;
use App\Models\SapTarget;
use App\Models\User;
use App\Models\WorkArea;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class DashboardService
{
    public const ROLE_ADMIN = 'admin';

    public const ROLE_HSE_EMPLOYEE = 'hse_employee';

    public const ROLE_EMPLOYEE = 'employee';

    private const ACTIVITY_LABELS = [
        SapCalculationService::ACTIVITY_HAZARD => 'Laporan Bahaya',
        SapCalculationService::ACTIVITY_INSPECTION => 'Inspeksi Harian',
        SapCalculationService::ACTIVITY_SAFETY_TALK => 'Safety Talk',
        SapCalculationService::ACTIVITY_RESOLUTION => 'Penyelesaian Temuan',
    ];

    /**
     * Mengambil seluruh data aktual dashboard (UC-05) sesuai role pengguna:
     * - Admin / Super Admin: agregasi keseluruhan data seluruh pengguna
     * - Karyawan Departemen HSE: data pribadi + progres target bulanan HSE
     * - Karyawan Non-HSE: data pribadi + progres poin & reward SAP
     *
     * @return array<string, mixed>
     */
    public function getDashboardData(User $user, ?Carbon $now = null): array
    {
        $user->loadMissing('department');

        $now = ($now ?? Carbon::now())->copy();
        $roleType = $this->resolveRoleType($user);
        $isAdmin = $roleType === self::ROLE_ADMIN;
        $isHseEmployee = $roleType === self::ROLE_HSE_EMPLOYEE;

        $startOfMonth = $now->copy()->startOfMonth();
        $endOfMonth = $now->copy()->endOfMonth();
        $periodDate = $startOfMonth->format('Y-m-01');

        // 1. Kartu Ringkasan Bulan Berjalan
        $hazardStats = $this->getMonthlyHazardStats($user, $isAdmin, $startOfMonth, $endOfMonth);
        $inspectionCount = $this->getMonthlyInspectionCount($user, $isAdmin, $startOfMonth, $endOfMonth);
        $safetyTalkCount = $this->getMonthlySafetyTalkCount($user, $isAdmin, $startOfMonth, $endOfMonth);

        // 2. Grafik Aktivitas Keselamatan 7 Hari Terakhir
        $activityChart = $this->getLast7DaysActivityChart($user, $isAdmin, $now);

        // 3. Daftar Laporan Bahaya Terbaru (5 terbaru)
        $latestHazards = HazardReport::query()
            ->with(['reporter:id,name', 'reporterDepartment:id,name', 'workArea:id,name', 'category:id,name'])
            ->when(! $isAdmin, fn ($query) => $query->where('reporter_id', $user->id))
            ->latest('reported_at')
            ->latest('id')
            ->limit(5)
            ->get();

        // 4. Daftar Inspeksi Harian Terbaru (5 terbaru)
        $latestInspections = DailyInspection::query()
            ->with(['inspector:id,name', 'workArea:id,name', 'shift:id,name'])
            ->when(! $isAdmin, fn ($query) => $query->where('inspector_id', $user->id))
            ->latest('inspection_date')
            ->latest('id')
            ->limit(5)
            ->get();

        // 5. Pencapaian SAP & Target Bulanan (disesuaikan per role)
        $sapData = $this->getSapDashboardSection(
            $user,
            $roleType,
            $periodDate,
            $hazardStats['total'],
            $inspectionCount,
            $safetyTalkCount
        );

        // 6. Statistik Operasional Tambahan Khusus Admin
        $adminOverview = null;
        if ($isAdmin) {
            $adminOverview = [
                'active_employees' => User::where('role', 'employee')->where('is_active', true)->count(),
                'total_departments' => Department::where('is_active', true)->count(),
                'active_work_areas' => WorkArea::where('is_active', true)->count(),
                'pending_verifications' => HazardReport::where('status', HazardReport::STATUS_PENDING)->count(),
            ];
        }

        return [
            'role_type' => $roleType,
            'is_admin' => $isAdmin,
            'is_hse_employee' => $isHseEmployee,
            'period_label' => $now->copy()->locale('id')->translatedFormat('F Y'),
            'period_date' => $periodDate,
            'summary' => [
                'hazards' => $hazardStats['total'],
                'hazards_pending' => $hazardStats['pending'],
                'hazards_open' => $hazardStats['open'],
                'hazards_in_progress' => $hazardStats['in_progress'],
                'hazards_closed' => $hazardStats['closed'],
                'inspections' => $inspectionCount,
                'safety_talks' => $safetyTalkCount,
            ],
            'activity_chart' => $activityChart,
            'latest_hazards' => $latestHazards,
            'latest_inspections' => $latestInspections,
            'sap' => $sapData,
            'admin_overview' => $adminOverview,
        ];
    }

    public function resolveRoleType(User $user): string
    {
        if ($user->isAdmin()) {
            return self::ROLE_ADMIN;
        }

        if ((bool) ($user->department?->is_hse ?? false)) {
            return self::ROLE_HSE_EMPLOYEE;
        }

        return self::ROLE_EMPLOYEE;
    }

    /**
     * @return array{total: int, pending: int, open: int, in_progress: int, closed: int}
     */
    private function getMonthlyHazardStats(User $user, bool $isAdmin, Carbon $startOfMonth, Carbon $endOfMonth): array
    {
        $rows = HazardReport::query()
            ->selectRaw('status, COUNT(*) as aggregate')
            ->when(! $isAdmin, fn ($q) => $q->where('reporter_id', $user->id))
            ->whereBetween('reported_at', [$startOfMonth, $endOfMonth])
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $pending = (int) ($rows[HazardReport::STATUS_PENDING] ?? 0);
        $open = (int) ($rows[HazardReport::STATUS_OPEN] ?? 0);
        $inProgress = (int) ($rows[HazardReport::STATUS_IN_PROGRESS] ?? 0);
        $closed = (int) ($rows[HazardReport::STATUS_CLOSED] ?? 0);
        $total = (int) $rows->sum();

        return [
            'total' => $total,
            'pending' => $pending,
            'open' => $open,
            'in_progress' => $inProgress,
            'closed' => $closed,
        ];
    }

    private function getMonthlyInspectionCount(User $user, bool $isAdmin, Carbon $startOfMonth, Carbon $endOfMonth): int
    {
        return DailyInspection::query()
            ->when(! $isAdmin, fn ($q) => $q->where('inspector_id', $user->id))
            ->whereBetween('inspection_date', [$startOfMonth->toDateString(), $endOfMonth->toDateString()])
            ->count();
    }

    private function getMonthlySafetyTalkCount(User $user, bool $isAdmin, Carbon $startOfMonth, Carbon $endOfMonth): int
    {
        if ($isAdmin) {
            return SafetyTalk::query()
                ->whereBetween(
                    DB::raw('COALESCE(held_at, published_at, created_at)'),
                    [$startOfMonth, $endOfMonth]
                )
                ->count();
        }

        $createdIds = SafetyTalk::query()
            ->where('created_by', $user->id)
            ->whereBetween(
                DB::raw('COALESCE(held_at, published_at, created_at)'),
                [$startOfMonth, $endOfMonth]
            )
            ->pluck('id')
            ->all();

        $attendedIds = DB::table('safety_talk_attendees')
            ->join('safety_talk', 'safety_talk_attendees.safety_talk_id', '=', 'safety_talk.id')
            ->where('safety_talk_attendees.user_id', $user->id)
            ->whereBetween(
                DB::raw('COALESCE(safety_talk.held_at, safety_talk.published_at, safety_talk.created_at)'),
                [$startOfMonth, $endOfMonth]
            )
            ->pluck('safety_talk.id')
            ->all();

        $readIds = DB::table('safety_talk_reads')
            ->where('user_id', $user->id)
            ->whereBetween('read_at', [$startOfMonth, $endOfMonth])
            ->pluck('safety_talk_id')
            ->all();

        return count(array_unique(array_merge($createdIds, $attendedIds, $readIds)));
    }

    /**
     * Menghitung tren aktivitas keselamatan 7 hari terakhir (Laporan Bahaya, Inspeksi Harian, Safety Talk).
     *
     * @return array{days: array<int, array<string, mixed>>, max_total: int, total_7_days: int}
     */
    private function getLast7DaysActivityChart(User $user, bool $isAdmin, Carbon $now): array
    {
        $startDay = $now->copy()->subDays(6)->startOfDay();
        $endDay = $now->copy()->endOfDay();

        // 1. Hazard Reports per tanggal
        $hazardByDate = HazardReport::query()
            ->selectRaw('DATE(reported_at) as activity_date, COUNT(*) as total')
            ->when(! $isAdmin, fn ($q) => $q->where('reporter_id', $user->id))
            ->whereBetween('reported_at', [$startDay, $endDay])
            ->groupBy('activity_date')
            ->pluck('total', 'activity_date');

        // 2. Daily Inspections per tanggal
        $inspectionByDate = DailyInspection::query()
            ->selectRaw('DATE(inspection_date) as activity_date, COUNT(*) as total')
            ->when(! $isAdmin, fn ($q) => $q->where('inspector_id', $user->id))
            ->whereBetween('inspection_date', [$startDay->toDateString(), $endDay->toDateString()])
            ->groupBy('activity_date')
            ->pluck('total', 'activity_date');

        // 3. Safety Talks per tanggal
        $safetyTalkByDate = $this->getSafetyTalkCountsByDate($user, $isAdmin, $startDay, $endDay);

        $days = [];
        $maxTotal = 1;
        $total7Days = 0;

        for ($i = 6; $i >= 0; $i--) {
            $date = $now->copy()->subDays($i);
            $dateKey = $date->toDateString();

            $hazards = (int) ($hazardByDate[$dateKey] ?? 0);
            $inspections = (int) ($inspectionByDate[$dateKey] ?? 0);
            $safetyTalks = (int) ($safetyTalkByDate[$dateKey] ?? 0);
            $dayTotal = $hazards + $inspections + $safetyTalks;

            $total7Days += $dayTotal;
            if ($dayTotal > $maxTotal) {
                $maxTotal = $dayTotal;
            }

            $days[] = [
                'date' => $dateKey,
                'day_label' => $date->copy()->locale('id')->translatedFormat('D'),
                'short_date' => $date->format('d/m'),
                'full_label' => $date->copy()->locale('id')->translatedFormat('d M Y'),
                'hazards' => $hazards,
                'inspections' => $inspections,
                'safety_talks' => $safetyTalks,
                'total' => $dayTotal,
            ];
        }

        return [
            'days' => $days,
            'max_total' => $maxTotal,
            'total_7_days' => $total7Days,
        ];
    }

    /**
     * @return Collection<string, int>
     */
    private function getSafetyTalkCountsByDate(User $user, bool $isAdmin, Carbon $startDay, Carbon $endDay): Collection
    {
        if ($isAdmin) {
            return SafetyTalk::query()
                ->selectRaw('DATE(COALESCE(held_at, published_at, created_at)) as activity_date, COUNT(*) as total')
                ->whereBetween(DB::raw('COALESCE(held_at, published_at, created_at)'), [$startDay, $endDay])
                ->groupBy('activity_date')
                ->pluck('total', 'activity_date');
        }

        // Gabungkan aktivitas Safety Talk unik milik pengguna (dibuat, dihadiri, atau dibaca) per tanggal
        $dateMap = [];

        $created = SafetyTalk::query()
            ->selectRaw('id, DATE(COALESCE(held_at, published_at, created_at)) as activity_date')
            ->where('created_by', $user->id)
            ->whereBetween(DB::raw('COALESCE(held_at, published_at, created_at)'), [$startDay, $endDay])
            ->get();

        foreach ($created as $row) {
            $dateMap[$row->activity_date][$row->id] = true;
        }

        $attended = DB::table('safety_talk_attendees')
            ->join('safety_talk', 'safety_talk_attendees.safety_talk_id', '=', 'safety_talk.id')
            ->selectRaw('safety_talk.id, DATE(COALESCE(safety_talk.held_at, safety_talk.published_at, safety_talk.created_at)) as activity_date')
            ->where('safety_talk_attendees.user_id', $user->id)
            ->whereBetween(DB::raw('COALESCE(safety_talk.held_at, safety_talk.published_at, safety_talk.created_at)'), [$startDay, $endDay])
            ->get();

        foreach ($attended as $row) {
            $dateMap[$row->activity_date][$row->id] = true;
        }

        $reads = DB::table('safety_talk_reads')
            ->selectRaw('safety_talk_id as id, DATE(read_at) as activity_date')
            ->where('user_id', $user->id)
            ->whereBetween('read_at', [$startDay, $endDay])
            ->get();

        foreach ($reads as $row) {
            $dateMap[$row->activity_date][$row->id] = true;
        }

        $counts = [];
        foreach ($dateMap as $date => $ids) {
            $counts[$date] = count($ids);
        }

        return collect($counts);
    }

    /**
     * @return array<string, mixed>
     */
    private function getSapDashboardSection(
        User $user,
        string $roleType,
        string $periodDate,
        int $liveHazards,
        int $liveInspections,
        int $liveSafetyTalks
    ): array {
        if ($roleType === self::ROLE_ADMIN) {
            $base = SapMonthlySummary::query()->where('period', $periodDate);
            $totalPoints = (int) (clone $base)->sum('total_points');
            $totalRecapped = (int) (clone $base)->count();
            $participating = (int) (clone $base)->where('total_points', '>', 0)->count();
            $targetMetCount = (int) (clone $base)->hseTargetMet()->count();
            $rewardEligibleCount = (int) (clone $base)->rewardEligible()->count();

            $leaderboard = SapMonthlySummary::query()
                ->with(['user:id,name', 'department:id,name'])
                ->where('period', $periodDate)
                ->orderByDesc('total_points')
                ->limit(5)
                ->get();

            return [
                'summary' => null,
                'total_points' => $totalPoints,
                'average_points' => $totalRecapped > 0 ? round($totalPoints / $totalRecapped, 1) : 0,
                'participating_employees' => $participating,
                'total_recapped' => $totalRecapped,
                'target_met_count' => $targetMetCount,
                'reward_eligible_count' => $rewardEligibleCount,
                'leaderboard' => $leaderboard,
                'targets' => [],
                'conversions' => collect(),
                'next_reward' => null,
            ];
        }

        $summary = SapMonthlySummary::with(['eligibleReward', 'conversions.aturanKonversi'])
            ->where('user_id', $user->id)
            ->where('period', $periodDate)
            ->first();

        $conversions = $summary?->conversions ?? collect();
        $totalPoints = (int) ($summary?->total_points ?? 0);
        $actualByActivity = [
            SapCalculationService::ACTIVITY_HAZARD => (int) ($summary?->hazard_count ?? $liveHazards),
            SapCalculationService::ACTIVITY_INSPECTION => (int) ($summary?->inspection_count ?? $liveInspections),
            SapCalculationService::ACTIVITY_SAFETY_TALK => (int) ($summary?->safety_talk_count ?? $liveSafetyTalks),
            SapCalculationService::ACTIVITY_RESOLUTION => (int) ($summary?->resolution_count ?? 0),
        ];

        // Progres target bulanan khusus Karyawan Departemen HSE
        $targetItems = [];
        $targetMet = $summary?->target_met;
        if ($roleType === self::ROLE_HSE_EMPLOYEE) {
            $targets = SapTarget::query()
                ->where('user_id', $user->id)
                ->where('period', $periodDate)
                ->orderBy('activity')
                ->get();

            if ($targets->isNotEmpty()) {
                $allMet = true;
                foreach ($targets as $target) {
                    $actual = $actualByActivity[$target->activity] ?? 0;
                    $required = max(0, (int) $target->target_count);
                    $percent = $required > 0 ? min(100, (int) round(($actual / $required) * 100)) : 100;
                    $met = $actual >= $required;
                    if (! $met) {
                        $allMet = false;
                    }

                    $targetItems[] = [
                        'activity' => $target->activity,
                        'label' => self::ACTIVITY_LABELS[$target->activity] ?? ucfirst(str_replace('_', ' ', $target->activity)),
                        'actual' => $actual,
                        'target' => $required,
                        'percent' => $percent,
                        'met' => $met,
                    ];
                }

                if ($targetMet === null) {
                    $targetMet = $allMet;
                }
            }

            if ($conversions->isNotEmpty()) {
                $targetMet = true;
            }
        }

        // Progres reward berikutnya khusus Karyawan Non-HSE (utamakan aturan_konversi_poin PBI-24, fallback ke rewards)
        $nextReward = $roleType === self::ROLE_EMPLOYEE
            ? $this->resolveNextRewardProgress($totalPoints)
            : null;

        return [
            'summary' => $summary,
            'total_points' => $totalPoints,
            'hazard_count' => $actualByActivity[SapCalculationService::ACTIVITY_HAZARD],
            'inspection_count' => $actualByActivity[SapCalculationService::ACTIVITY_INSPECTION],
            'safety_talk_count' => $actualByActivity[SapCalculationService::ACTIVITY_SAFETY_TALK],
            'resolution_count' => $actualByActivity[SapCalculationService::ACTIVITY_RESOLUTION],
            'target_met' => $targetMet,
            'targets' => $targetItems,
            'conversions' => $conversions,
            'reward_eligible' => (bool) ($summary?->reward_eligible ?? false) || ($roleType === self::ROLE_EMPLOYEE && $conversions->isNotEmpty()),
            'eligible_reward' => $summary?->eligibleReward,
            'next_reward' => $nextReward,
            'leaderboard' => collect(),
        ];
    }

    /**
     * Menghitung progres reward berikutnya untuk karyawan non-HSE.
     *
     * @return array{name: string, required_points: int, remaining_points: int, percent: int}|null
     */
    private function resolveNextRewardProgress(int $totalPoints): ?array
    {
        $nextRule = AturanKonversiPoin::query()
            ->where('kategori', AturanKonversiPoin::KATEGORI_NON_HSE)
            ->where('aktif', true)
            ->where('ambang_poin', '>', $totalPoints)
            ->orderBy('ambang_poin')
            ->orderBy('id')
            ->first();

        if ($nextRule) {
            return $this->formatNextRewardProgress(
                $nextRule->nama_reward ?: 'Reward',
                (int) $nextRule->ambang_poin,
                $totalPoints
            );
        }

        $nextRewardModel = Reward::query()
            ->where('is_active', true)
            ->where('required_points', '>', $totalPoints)
            ->orderBy('required_points')
            ->first();

        if ($nextRewardModel) {
            return $this->formatNextRewardProgress(
                $nextRewardModel->name,
                (int) $nextRewardModel->required_points,
                $totalPoints
            );
        }

        return null;
    }

    /**
     * @return array{name: string, required_points: int, remaining_points: int, percent: int}
     */
    private function formatNextRewardProgress(string $name, int $requiredPoints, int $totalPoints): array
    {
        $required = max(1, $requiredPoints);

        return [
            'name' => $name,
            'required_points' => $required,
            'remaining_points' => max(0, $required - $totalPoints),
            'percent' => min(100, (int) round(($totalPoints / $required) * 100)),
        ];
    }
}
