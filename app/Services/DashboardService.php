<?php

namespace App\Services;

use App\Data\DashboardContext;
use App\Models\DailyInspection;
use App\Models\Department;
use App\Models\HazardReport;
use App\Models\User;
use App\Models\WorkArea;
use App\Services\Dashboard\DashboardActivityService;
use App\Services\Dashboard\DashboardSapService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;

class DashboardService
{
    public const ROLE_ADMIN = 'admin';
    public const ROLE_HSE_EMPLOYEE = 'hse_employee';
    public const ROLE_EMPLOYEE = 'employee';

    public function __construct(
        private readonly DashboardActivityService $activityService,
        private readonly DashboardSapService $sapService,
    ) {}

    /**
     * Mengambil seluruh data aktual dashboard (UC-05) sesuai role pengguna.
     *
     * @return array<string, mixed>
     */
    public function getDashboardData(User $user, ?Carbon $now = null): array
    {
        $user->loadMissing('department');
        $ctx = DashboardContext::create($user, $this->resolveRoleType($user), $now);

        $hazardStats = $this->activityService->getMonthlyHazardStats($ctx);
        $inspectionCount = $this->activityService->getMonthlyInspectionCount($ctx);
        $safetyTalkCount = $this->activityService->getMonthlySafetyTalkCount($ctx);

        return [
            'role_type' => $ctx->roleType,
            'is_admin' => $ctx->isAdmin,
            'is_hse_employee' => $ctx->isHseEmployee,
            'period_label' => $ctx->periodLabel,
            'period_date' => $ctx->periodDate,
            'summary' => [
                'hazards' => $hazardStats['total'],
                'hazards_pending' => $hazardStats['pending'],
                'hazards_open' => $hazardStats['open'],
                'hazards_in_progress' => $hazardStats['in_progress'],
                'hazards_closed' => $hazardStats['closed'],
                'inspections' => $inspectionCount,
                'safety_talks' => $safetyTalkCount,
            ],
            'activity_chart' => $this->activityService->getLast7DaysChart($ctx),
            'latest_hazards' => $this->getLatestHazards($ctx),
            'latest_inspections' => $this->getLatestInspections($ctx),
            'sap' => $this->sapService->buildSection($ctx, [
                'hazards' => $hazardStats['total'],
                'inspections' => $inspectionCount,
                'safety_talks' => $safetyTalkCount,
            ]),
            'admin_overview' => $ctx->isAdmin ? $this->getAdminOverview() : null,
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
     * @return Collection<int, HazardReport>
     */
    private function getLatestHazards(DashboardContext $ctx): Collection
    {
        $query = HazardReport::query()
            ->with(['reporter:id,name', 'reporterDepartment:id,name', 'workArea:id,name', 'category:id,name'])
            ->latest('reported_at')
            ->latest('id')
            ->limit(5);

        if (! $ctx->isAdmin) {
            $query->where('reporter_id', $ctx->user->id);
        }

        return $query->get();
    }

    /**
     * @return Collection<int, DailyInspection>
     */
    private function getLatestInspections(DashboardContext $ctx): Collection
    {
        $query = DailyInspection::query()
            ->with(['inspector:id,name', 'workArea:id,name', 'shift:id,name'])
            ->latest('inspection_date')
            ->latest('id')
            ->limit(5);

        if (! $ctx->isAdmin) {
            $query->where('inspector_id', $ctx->user->id);
        }

        return $query->get();
    }

    /**
     * @return array<string, int>
     */
    private function getAdminOverview(): array
    {
        return [
            'active_employees' => User::where('role', 'employee')->where('is_active', true)->count(),
            'total_departments' => Department::where('is_active', true)->count(),
            'active_work_areas' => WorkArea::where('is_active', true)->count(),
            'pending_verifications' => HazardReport::where('status', HazardReport::STATUS_PENDING)->count(),
        ];
    }
}
