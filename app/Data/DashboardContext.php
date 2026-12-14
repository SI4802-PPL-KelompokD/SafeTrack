<?php

namespace App\Data;

use App\Models\User;
use App\Services\DashboardService;
use Carbon\Carbon;

final readonly class DashboardContext
{
    public function __construct(
        public User $user,
        public string $roleType,
        public bool $isAdmin,
        public bool $isHseEmployee,
        public Carbon $now,
        public Carbon $startOfMonth,
        public Carbon $endOfMonth,
        public string $periodDate,
        public string $periodLabel,
    ) {}

    public static function create(User $user, string $roleType, ?Carbon $now = null): self
    {
        $current = ($now ?? Carbon::now())->copy();
        $startOfMonth = $current->copy()->startOfMonth();
        $endOfMonth = $current->copy()->endOfMonth();

        return new self(
            user: $user,
            roleType: $roleType,
            isAdmin: $roleType === DashboardService::ROLE_ADMIN,
            isHseEmployee: $roleType === DashboardService::ROLE_HSE_EMPLOYEE,
            now: $current,
            startOfMonth: $startOfMonth,
            endOfMonth: $endOfMonth,
            periodDate: $startOfMonth->format('Y-m-01'),
            periodLabel: self::formatIndonesian($current, 'F Y'),
        );
    }

    public static function formatIndonesian(Carbon $date, string $format): string
    {
        $localized = $date->copy();
        $localized->locale('id');

        return $localized->translatedFormat($format);
    }
}
